<?php

declare(strict_types=1);

namespace McpStat\Tests;

use Closure;
use Fiber;
use InvalidArgumentException;
use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Implementation;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response as McpResponse;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\InitializeRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Transport\StreamableHttpTransport;
use McpStat\Client;
use McpStat\Config;
use McpStat\EventValidator;
use McpStat\FlushResult;
use McpStat\Integration\McpSdk\StreamableHttpIntegration;
use McpStat\McpStat;
use McpStat\Transport\TransportInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class StreamableHttpIntegrationTest extends TestCase
{
    private Client $client;
    private SessionInterface $session;
    private array $batch = [];

    #[DataProvider('resultPathCases')]
    public function testResultPathCountsOnlyExplicitLists(
        string $path,
        CallToolResult $result,
        ?int $expected,
    ): void {
        $builder = Server::builder();
        McpStat::track($builder, $this->client, result_path: $path);
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $this->observe($dispatcher, 'search', $result);

        self::assertSame(1, $this->client->flush()->accepted);
        $event = $this->batch['events'][0];
        self::assertTrue(EventValidator::validate($event));
        if ($expected === null) {
            self::assertArrayNotHasKey('result_count', $event);
        } else {
            self::assertSame($expected, $event['result_count']);
        }
    }

    public function testInvalidResultConfigurationDoesNotReplaceDispatcher(): void
    {
        foreach (['', '.items', 'items.', 'data..items', "items\n"] as $path) {
            $builder = Server::builder();
            try {
                McpStat::track($builder, $this->client, result_path: $path);
                self::fail('Invalid result path must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertNull((new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder));
            }
        }
        $this->expectException(InvalidArgumentException::class);
        McpStat::track(
            Server::builder(),
            $this->client,
            result_counter: static fn (): int => 1,
            result_path: 'items',
        );
    }

    public function testOneIntegrationSharesMetadataAndDoesNotDuplicatePost(): void
    {
        $integration = new StreamableHttpIntegration($this->client, metadata: [
            'mcp_user_id' => 'opaque-user',
        ], result_path: 'items');
        $builder = Server::builder();
        self::assertSame($builder, $integration->track($builder));
        self::assertSame($builder, $integration->track($builder));
        self::assertSame($integration, $integration->middleware());
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $response = new Response(200);
        $handler->method('handle')->willReturnCallback(function () use ($dispatcher, $response): Response {
            $this->observe($dispatcher, 'search', new CallToolResult([], structuredContent: [
                'items' => [],
            ]));
            return $response;
        });
        $request = new ServerRequest('POST', 'https://example.test/mcp', [
            'Mcp-Protocol-Version' => '2025-06-18',
            'Mcp-Session-Id' => (string) $this->session->getId(),
        ]);
        self::assertSame($response, $integration->middleware()->process($request, $handler));
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);
        self::assertSame($response, $integration->middleware()->process($request->withMethod('GET'), $handler));
        self::assertSame(2, $integration->flush()->accepted);
        self::assertSame('empty', $integration->flush()->reason);

        [$tool, $http] = $this->batch['events'];
        self::assertSame('tools/call', $tool['mcp_method']);
        self::assertSame(0, $tool['result_count']);
        self::assertSame('http_request', $http['event_type']);
        foreach ([$tool, $http] as $event) {
            self::assertSame('opaque-user', $event['mcp_user_id']);
            self::assertSame('streamable_http', $event['transport']);
            self::assertSame('2025-06-18', $event['mcp_protocol_version']);
            self::assertSame(hash('sha256', (string) $this->session->getId()), $event['session_id']);
            self::assertTrue(EventValidator::validate($event));
        }
    }

    public function testIntegrationRejectsAmbiguousResultConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new StreamableHttpIntegration(
            $this->client,
            result_counter: static fn (): int => 1,
            result_path: 'items',
        );
    }

    public function testRealHttpTransportSharesProtocolAndPreservesSecurityMiddleware(): void
    {
        $integration = new StreamableHttpIntegration($this->client, result_path: 'items');
        $builder = Server::builder()->setServerInfo('test-http', '1.0.0');
        // Сценарий проверяет legacy-подключение с сохраняемой сессией в обеих версиях SDK.
        $builder->setSession();
        $builder->addTool(static fn (): CallToolResult => new CallToolResult([], structuredContent: [
            'items' => [1, 2],
        ]), 'search');
        $integration->track($builder);
        $server = $builder->build();
        $messages = [
            [
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => new \stdClass(),
                    'clientInfo' => [
                        'name' => 'test-http',
                        'version' => '1.0.0',
                    ],
                ],
            ],
            [
                'method' => 'notifications/initialized',
            ],
            [
                'id' => 2,
                'method' => 'tools/list',
            ],
            [
                'id' => 3,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'search',
                ],
            ],
        ];
        $headers = [
            'Mcp-Protocol-Version' => '2025-06-18',
            'Content-Type' => 'application/json',
        ];
        foreach ($messages as $index => $message) {
            $request = new ServerRequest('POST', 'http://localhost/mcp', $headers, json_encode([
                'jsonrpc' => '2.0',
            ] + $message, JSON_THROW_ON_ERROR), serverParams: ['REMOTE_ADDR' => '2001:db8::1']);
            $response = $server->run(new StreamableHttpTransport($request, middleware: [
                $integration->middleware(),
                ...StreamableHttpTransport::defaultMiddleware(),
            ]));
            self::assertLessThan(300, $response->getStatusCode());
            self::assertSame([1, 1, 2, 3][$index], $this->client->getStats()['queued']);
            if ($response->hasHeader('Mcp-Session-Id')) {
                $headers['Mcp-Session-Id'] = $response->getHeaderLine('Mcp-Session-Id');
            }
        }
        $result = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame([1, 2], $result['result']['structuredContent']['items']);
        self::assertSame(3, $integration->flush()->accepted);
        self::assertSame(
            ['initialize', 'tools/list', 'tools/call'],
            array_column($this->batch['events'], 'mcp_method'),
        );
        foreach ($this->batch['events'] as $event) {
            self::assertSame('test-http', $event['client_name']);
            self::assertSame('2001:db8::1', $event['client_ip']);
            self::assertTrue(EventValidator::validate($event));
        }
        self::assertSame('mcp_request', $this->batch['events'][0]['event_type']);
        self::assertSame('mcp_request', $this->batch['events'][1]['event_type']);
        self::assertSame('2025-06-18', $this->batch['events'][2]['mcp_protocol_version']);
        self::assertSame(2, $this->batch['events'][2]['result_count']);

        $request = $request->withHeader('Mcp-Protocol-Version', 'unsupported');
        $response = $server->run(new StreamableHttpTransport($request, middleware: [
            $integration->middleware(),
            ...StreamableHttpTransport::defaultMiddleware(),
        ]));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('empty', $integration->flush()->reason);
    }

    public function testRequestContextIsClearedAfterExceptionAndSequentialRequests(): void
    {
        $integration = new StreamableHttpIntegration($this->client);
        $builder = $integration->track(Server::builder());
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $failure = new RuntimeException('original application exception');
        $handler->method('handle')->willReturnCallback(function () use ($dispatcher, $failure): never {
            $this->observe($dispatcher, 'before-failure');
            throw $failure;
        });
        $request = new ServerRequest('POST', 'https://example.test/mcp', [
            'Mcp-Protocol-Version' => '2025-06-18',
        ], serverParams: ['REMOTE_ADDR' => '192.0.2.1']);
        try {
            $integration->process($request, $handler);
            self::fail('Application exceptions must be preserved.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        $this->observe($dispatcher, 'outside-request');
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(function () use ($dispatcher): Response {
            $this->observe($dispatcher, 'next-request');
            return new Response(200);
        });
        $integration->process(new ServerRequest('POST', '/'), $handler);
        self::assertSame(3, $integration->flush()->accepted);
        self::assertSame(
            ['192.0.2.1', null, null],
            array_map(static fn ($event) => $event['client_ip'] ?? null, $this->batch['events']),
        );
        self::assertSame(
            ['2025-06-18', '2025-03-26', '2025-03-26'],
            array_column($this->batch['events'], 'mcp_protocol_version'),
        );
    }

    public function testParallelFibersDoNotShareRequestContext(): void
    {
        $integration = new StreamableHttpIntegration($this->client);
        $builder = $integration->track(Server::builder());
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(function () use ($dispatcher): Response {
            Fiber::suspend();
            $this->observe($dispatcher, 'fiber-tool');
            return new Response(200);
        });
        $first = new Fiber(static fn () => $integration->process(new ServerRequest('POST', '/', [
            'Mcp-Protocol-Version' => '2025-06-18',
        ], serverParams: ['REMOTE_ADDR' => '192.0.2.1']), $handler));
        $second = new Fiber(static fn () => $integration->process(new ServerRequest('POST', '/', [
            'Mcp-Protocol-Version' => '2025-03-26',
        ], serverParams: ['REMOTE_ADDR' => '2001:db8::2']), $handler));
        $first->start();
        $second->start();
        $first->resume();
        $second->resume();
        self::assertSame(2, $integration->flush()->accepted);
        self::assertSame(['192.0.2.1', '2001:db8::2'], array_column($this->batch['events'], 'client_ip'));
        self::assertSame(
            ['2025-06-18', '2025-03-26'],
            array_column($this->batch['events'], 'mcp_protocol_version'),
        );
    }

    public function testNestedRequestsRestoreTheOuterContext(): void
    {
        $integration = new StreamableHttpIntegration($this->client);
        $builder = $integration->track(Server::builder());
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $inner = $this->createMock(RequestHandlerInterface::class);
        $inner->method('handle')->willReturnCallback(function () use ($dispatcher): Response {
            $this->observe($dispatcher, 'inner');
            return new Response(200);
        });
        $outer = $this->createMock(RequestHandlerInterface::class);
        $outer->method('handle')->willReturnCallback(function () use ($integration, $dispatcher, $inner): Response {
            $this->observe($dispatcher, 'outer-before');
            $integration->process(new ServerRequest('POST', '/', [
                'Mcp-Protocol-Version' => '2025-03-26',
            ]), $inner);
            $this->observe($dispatcher, 'outer-after');
            return new Response(200);
        });
        $integration->process(new ServerRequest('POST', '/', [
            'Mcp-Protocol-Version' => '2025-06-18',
        ]), $outer);
        self::assertSame(3, $integration->flush()->accepted);
        self::assertSame(
            ['2025-06-18', '2025-03-26', '2025-06-18'],
            array_column($this->batch['events'], 'mcp_protocol_version'),
        );
    }

    public function testInvalidAndRepeatedProtocolHeadersAreOmittedFromHttpEvents(): void
    {
        $integration = new StreamableHttpIntegration($this->client, metadata: [
            'mcp_protocol_version' => 'stale-protocol',
        ]);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(400));
        foreach (['', 'unsupported', ['2025-06-18', '2025-03-26']] as $version) {
            $integration->process(new ServerRequest('GET', '/', [
                'Mcp-Protocol-Version' => $version,
            ]), $handler);
        }
        self::assertSame(3, $integration->flush()->accepted);
        foreach ($this->batch['events'] as $event) {
            self::assertArrayNotHasKey('mcp_protocol_version', $event);
        }
    }

    public function testMcpRequestFailuresDoNotLeakPayloadsOrCallToolCounters(): void
    {
        $counts = 0;
        $integration = new StreamableHttpIntegration(
            $this->client,
            metadata: ['input_arguments' => '{"private":"not-a-tool"}'],
            result_counter: static function () use (&$counts): int {
                return ++$counts;
            },
            capture_arguments: true,
        );
        $builder = $integration->track(Server::builder());
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $requests = [
            new InitializeRequest('2025-06-18', new ClientCapabilities(), new Implementation('test-init', '1.2')),
            new ListToolsRequest('private-cursor'),
        ];
        foreach ($requests as $request) {
            $start = new RequestEvent($request, $this->session);
            $dispatcher->dispatch($start);
            $dispatcher->dispatch($start);
            $error = new ErrorEvent(Error::forInvalidParams('private-error', 1), $request, $this->session, null);
            $dispatcher->dispatch($error);
            $dispatcher->dispatch($error);
            $dispatcher->dispatch(new RequestEvent($request, $this->session));
            $dispatcher->dispatch(new ResponseEvent(
                new McpResponse(1, new CallToolResult([])),
                $request,
                $this->session,
            ));
        }
        self::assertSame(4, $integration->flush()->accepted);
        self::assertSame(0, $counts);
        self::assertSame(['error', 'unknown', 'error', 'unknown'], array_column($this->batch['events'], 'outcome'));
        foreach ($this->batch['events'] as $event) {
            self::assertSame('mcp_request', $event['event_type']);
            self::assertArrayNotHasKey('input_arguments', $event);
            self::assertArrayNotHasKey('result_count', $event);
            self::assertTrue(EventValidator::validate($event));
        }
        self::assertSame('test-init', $this->batch['events'][0]['client_name']);
        self::assertArrayNotHasKey('mcp_protocol_version', $this->batch['events'][0]);
        self::assertStringNotContainsString('private-', json_encode($this->batch));
    }

    #[DataProvider('clientIpCases')]
    public function testClientIpUsesCurrentRequestAndIgnoresUntrustedHeaders(
        mixed $remote,
        ?Closure $resolver,
        ?string $expected,
    ): void {
        $integration = new StreamableHttpIntegration(
            $this->client,
            metadata: ['client_ip' => '192.0.2.99'],
            client_ip_resolver: $resolver,
        );
        $builder = $integration->track(Server::builder());
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(function () use ($dispatcher): Response {
            $this->observe($dispatcher, 'search');
            return new Response(200);
        });
        $request = new ServerRequest('POST', '/', [
            'X-Forwarded-For' => '198.51.100.77',
            'X-Real-IP' => '198.51.100.88',
            'Forwarded' => 'for=198.51.100.99',
        ], serverParams: ['REMOTE_ADDR' => $remote]);
        $integration->process($request, $handler);
        $integration->process($request->withMethod('GET'), $handler);
        $integration->process($request->withMethod('DELETE'), $handler);
        $this->observe($dispatcher, 'outside-request');
        self::assertSame(6, $integration->flush()->accepted);
        foreach (array_slice($this->batch['events'], 0, 5) as $event) {
            self::assertSame($expected, $event['client_ip'] ?? null);
            self::assertTrue(EventValidator::validate($event));
        }
        self::assertArrayNotHasKey('client_ip', $this->batch['events'][5]);
    }

    public function testClientIpValidatorRejectsMalformedMetadata(): void
    {
        foreach ([null, [], 12, '', 'host.test', '192.0.2.1:80', '192.0.2.1, 192.0.2.2'] as $ip) {
            $this->client->startToolCall('search', ['client_ip' => $ip])->success();
        }
        self::assertSame('empty', $this->client->flush()->reason);
    }

    public static function clientIpCases(): iterable
    {
        yield 'direct IPv4' => ['192.0.2.10', null, '192.0.2.10'];
        yield 'direct IPv6' => ['2001:db8::1', null, '2001:db8::1'];
        yield 'missing address' => [null, null, null];
        yield 'malformed address' => ['192.0.2.1:80', null, null];
        yield 'non-string address' => [[], null, null];
        yield 'application resolver' => ['127.0.0.1', static fn () => '198.51.100.1', '198.51.100.1'];
        yield 'disabled capture' => ['192.0.2.10', static fn () => null, null];
        yield 'invalid resolver' => ['192.0.2.10', static fn () => 'invalid', null];
        yield 'failed resolver' => ['192.0.2.10', static function (): never {
            throw new RuntimeException('resolver failed');
        }, null];
    }

    protected function setUp(): void
    {
        $sender = $this->createMock(TransportInterface::class);
        $sender->method('send')->willReturnCallback(function (
            Config $config,
            string $payload,
            int $count,
        ): FlushResult {
            $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            return new FlushResult($count, 0, 'accepted');
        });
        $this->client = new Client(new Config(str_repeat('k', 32)), $sender);
        $this->session = $this->createMock(SessionInterface::class);
        $this->session->method('getId')->willReturn(Uuid::fromString('4af32c60-cf20-4d32-a486-7b67db9cb928'));
        $this->session->method('get')->willReturnMap([
            ['protocol_version', null, '2025-03-26'],
        ]);
    }

    private function observe(
        EventDispatcherInterface $dispatcher,
        string $name,
        ?CallToolResult $result = null,
    ): void {
        $request = new CallToolRequest($name, []);
        $dispatcher->dispatch(new RequestEvent($request, $this->session));
        $response = new McpResponse(1, $result ?? new CallToolResult([]));
        $dispatcher->dispatch(new ResponseEvent($response, $request, $this->session));
    }

    public static function resultPathCases(): iterable
    {
        yield 'structured empty' => ['items', new CallToolResult([], structuredContent: [
            'items' => [],
        ]), 0];
        yield 'structured list' => ['items', new CallToolResult([], structuredContent: [
            'items' => [1, 2],
        ]), 2];
        yield 'text empty' => ['items', new CallToolResult([new TextContent('{"items":[]}')]), 0];
        yield 'nested text' => ['data.items', new CallToolResult([new TextContent('{"data":{"items":[1]}}')]), 1];
        yield 'missing' => ['items', new CallToolResult([], structuredContent: []), null];
        yield 'null' => ['items', new CallToolResult([], structuredContent: [
            'items' => null,
        ]), null];
        yield 'object' => ['items', new CallToolResult([new TextContent('{"items":{}}')]), null];
        yield 'scalar' => ['items', new CallToolResult([new TextContent('{"items":0}')]), null];
        yield 'invalid JSON' => ['items', new CallToolResult([new TextContent('{bad}')]), null];
        yield 'multiple blocks' => ['items', new CallToolResult([
            new TextContent('{"items":[]}'),
            new TextContent('other'),
        ]), null];
        yield 'structured takes precedence' => ['items', new CallToolResult([
            new TextContent('{"items":[]}'),
        ], structuredContent: []), null];
        yield 'error' => ['items', CallToolResult::error([new TextContent('{"items":[]}')]), null];
    }
}
