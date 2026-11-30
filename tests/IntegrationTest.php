<?php

declare(strict_types=1);

namespace McpStat\Tests;

use LogicException;
use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response as McpResponse;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Session\SessionInterface;
use McpStat\Client;
use McpStat\Config;
use McpStat\EventValidator;
use McpStat\FlushResult;
use McpStat\Integration\McpSdk\McpStatEventDispatcher;
use McpStat\Integration\McpSdk\McpStatHttpMiddleware;
use McpStat\McpStat;
use McpStat\Transport\TransportInterface;
use Nyholm\Psr7\Response as PsrResponse;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class IntegrationTest extends TestCase
{
    public function testTrackPreservesDelegateAndDoesNotRegisterTwice(): void
    {
        $client = new Client(new Config(str_repeat('k', 32)));
        $delegate = $this->createMock(EventDispatcherInterface::class);
        $event = new \stdClass();
        $delegate->expects(self::once())->method('dispatch')->with($event)->willReturn($event);
        $builder = Server::builder()->setEventDispatcher($delegate);

        self::assertSame($builder, McpStat::track($builder, $client));
        $property = new ReflectionProperty($builder, 'eventDispatcher');
        $dispatcher = $property->getValue($builder);
        self::assertSame($builder, McpStat::track($builder, $client));
        self::assertSame($dispatcher, $property->getValue($builder));
        self::assertSame($event, $dispatcher->dispatch($event));

        $this->expectException(LogicException::class);
        McpStat::track($builder, new Client(new Config(str_repeat('k', 32))));
    }

    public function testTrackRejectsReplacingTheDispatcherOrCloningTrackedBuilder(): void
    {
        $client = new Client(new Config(str_repeat('k', 32)));
        $builder = McpStat::track(Server::builder(), $client);
        $builders = [clone $builder, $builder->setEventDispatcher(
            $this->createMock(EventDispatcherInterface::class),
        )];
        foreach ($builders as $changed) {
            $property = new ReflectionProperty($changed, 'eventDispatcher');
            $dispatcher = $property->getValue($changed);
            try {
                McpStat::track($changed, $client);
                self::fail('Changed registration must be rejected.');
            } catch (LogicException) {
                self::assertSame($dispatcher, $property->getValue($changed));
            }
        }
    }

    public function testDelegateExceptionsAreNotSuppressedByTelemetry(): void
    {
        $client = new Client(new Config(str_repeat('k', 32)));
        $error = new RuntimeException('Application dispatcher failure');
        $delegate = $this->createMock(EventDispatcherInterface::class);
        $delegate->method('dispatch')->willThrowException($error);
        $dispatcher = new McpStatEventDispatcher($client, $delegate);

        $this->expectExceptionObject($error);
        $dispatcher->dispatch(new \stdClass());
    }

    public function testArgumentsAreNotCapturedByDefault(): void
    {
        $sender = new class () implements TransportInterface {
            public array $batch = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $sender);
        $builder = McpStat::track(Server::builder(), $client);
        $dispatcher = (new ReflectionProperty($builder, 'eventDispatcher'))->getValue($builder);
        $session = $this->createMock(SessionInterface::class);
        $session->method('getId')->willReturn(Uuid::fromString('4af32c60-cf20-4d32-a486-7b67db9cb928'));
        $request = new CallToolRequest('search', [
            'query' => 'private search contents',
        ]);
        $dispatcher->dispatch(new RequestEvent($request, $session));
        $dispatcher->dispatch(new ResponseEvent(new McpResponse(1, new CallToolResult([])), $request, $session));

        self::assertSame(1, $client->flush()->accepted);
        self::assertArrayNotHasKey('input_arguments', $sender->batch['events'][0]);
        self::assertArrayNotHasKey('transport', $sender->batch['events'][0]);
        self::assertStringNotContainsString('private search contents', json_encode($sender->batch));
    }

    public function testTrackForwardsCaptureMetadataAndResultCounter(): void
    {
        $sender = new class () implements TransportInterface {
            public array $batch = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $sender);
        $builder = Server::builder();
        McpStat::track($builder, $client, metadata: [
            'transport' => 'stdio',
            'mcp_user_id' => 'opaque-user',
        ], result_counter: static function (string $tool, CallToolResult $result): ?int {
            return $tool === 'search' ? count($result->structuredContent['items']) : null;
        }, capture_arguments: true);
        $property = new ReflectionProperty($builder, 'eventDispatcher');
        $dispatcher = $property->getValue($builder);
        $session = $this->createMock(SessionInterface::class);
        $session->method('getId')->willReturn(Uuid::fromString('4af32c60-cf20-4d32-a486-7b67db9cb928'));
        $request = new CallToolRequest('search', [
            'apiKey' => 'private-token',
        ]);
        $dispatcher->dispatch(new RequestEvent($request, $session));
        $result = new CallToolResult([], structuredContent: [
            'items' => [1, 2],
        ]);
        $dispatcher->dispatch(new ResponseEvent(new McpResponse(1, $result), $request, $session));

        self::assertSame(1, $client->flush()->accepted);
        $event = $sender->batch['events'][0];
        self::assertSame('stdio', $event['transport']);
        self::assertSame('opaque-user', $event['mcp_user_id']);
        self::assertSame(2, $event['result_count']);
        self::assertSame('[REDACTED]', json_decode($event['input_arguments'], true)['apiKey']);
        self::assertSame('private-token', $request->arguments['apiKey']);

        $replacement = $this->createMock(EventDispatcherInterface::class);
        $builder->setEventDispatcher($replacement);
        try {
            McpStat::track($builder, $client);
            self::fail('Replaced dispatcher must be detected.');
        } catch (LogicException) {
            self::assertSame($replacement, $property->getValue($builder));
        }
    }

    public function testNativeMcpEventsKeepResponsesAndErrorsUnchanged(): void
    {
        $transport = new class () implements TransportInterface {
            public array $batch = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $transport);
        $delegate = new class () implements EventDispatcherInterface {
            public int $count = 0;

            public function dispatch(object $event): object
            {
                $this->count++;
                return $event;
            }
        };
        $dispatcher = new McpStatEventDispatcher($client, $delegate, [
            'mcp_user_id' => 'opaque-user',
            'mcp_protocol_version' => '2025-06-18',
        ], capture_arguments: true);
        $session = $this->createMock(SessionInterface::class);
        $session->method('getId')->willReturn(Uuid::fromString('4af32c60-cf20-4d32-a486-7b67db9cb928'));
        $session->method('get')->willReturnMap([
            ['client_info.name', null, 'test-client'],
            ['client_info.version', null, '1.2.3'],
            ['protocol_version', null, null],
        ]);
        $request = new CallToolRequest('search', [
            'query' => 'Yii2',
            'secret' => 'do not export',
        ]);
        $start = new RequestEvent($request, $session);
        self::assertSame($start, $dispatcher->dispatch($start));
        $result = new CallToolResult([new TextContent('secret result')]);
        $response = new ResponseEvent(new McpResponse(1, $result), $request, $session);
        self::assertSame($response, $dispatcher->dispatch($response));
        $dispatcher->dispatch($response);
        $tool_error = new CallToolRequest('deny', []);
        $dispatcher->dispatch(new RequestEvent($tool_error, $session));
        $dispatcher->dispatch(new ResponseEvent(
            new McpResponse(2, CallToolResult::error([new TextContent('secret failure')])),
            $tool_error,
            $session,
        ));
        $invalid = new CallToolRequest('unknown', []);
        $dispatcher->dispatch(new RequestEvent($invalid, $session));
        $failure = new ErrorEvent(new Error(3, -32601, 'secret error'), $invalid, $session, null);
        self::assertSame($failure, $dispatcher->dispatch($failure));
        self::assertSame(3, $client->flush()->accepted);
        self::assertSame(7, $delegate->count);
        foreach ($transport->batch['events'] as $event) {
            self::assertSame('opaque-user', $event['mcp_user_id']);
            self::assertSame('test-client', $event['client_name']);
            self::assertSame('1.2.3', $event['client_version']);
            self::assertSame('2025-06-18', $event['mcp_protocol_version']);
            self::assertSame(hash('sha256', '4af32c60-cf20-4d32-a486-7b67db9cb928'), $event['session_id']);
            self::assertIsInt($event['duration_ms']);
        }
        self::assertSame(['success', 'error', 'error'], array_column($transport->batch['events'], 'outcome'));
        self::assertSame(-32601, $transport->batch['events'][2]['jsonrpc_error_code']);
        self::assertSame([
            'query' => 'Yii2',
            'secret' => '[REDACTED]',
        ], json_decode($transport->batch['events'][0]['input_arguments'], true));
        self::assertSame('do not export', $request->arguments['secret']);
        self::assertSame(1, $transport->batch['events'][0]['content_count']);
        self::assertArrayNotHasKey('result_count', $transport->batch['events'][0]);
        self::assertStringNotContainsString('do not export', json_encode($transport->batch));
        self::assertStringNotContainsString('secret result', json_encode($transport->batch));
        self::assertStringNotContainsString('secret failure', json_encode($transport->batch));
        self::assertStringNotContainsString('secret error', json_encode($transport->batch));
    }

    public function testToolResultCountsAndBoundedArguments(): void
    {
        $transport = new class () implements TransportInterface {
            public array $batch = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $transport);
        $session = $this->createMock(SessionInterface::class);
        $session->method('getId')->willReturn(Uuid::fromString('4af32c60-cf20-4d32-a486-7b67db9cb928'));
        $results = [
            [new CallToolResult([new TextContent('[]')]), 0, 1],
            [new CallToolResult([new TextContent('{}')]), null, 1],
            [new CallToolResult([]), 0, 0],
            [new CallToolResult([new TextContent('[{"id":1},{"id":2}]')]), 2, 1],
            [new CallToolResult([], structuredContent: [
                [
                    'id' => 1,
                ],
            ]), 1, 0],
            [new CallToolResult([new TextContent('{"items":[]}')]), null, 1],
            [new CallToolResult([new TextContent('{}')]), null, 1],
            [new CallToolResult([new TextContent('arbitrary text')]), null, 1],
            [new CallToolResult([]), 0, 0],
        ];
        $dispatcher = new McpStatEventDispatcher($client, capture_arguments: true);
        foreach ($results as [$result]) {
            $request = new CallToolRequest('search', [
                'query' => 'Yii2',
                'options' => (object) [
                    'accessToken' => 'private-access',
                    'filters' => [
                        [
                            'api_key' => 'private-key',
                            'city' => 'Moscow',
                        ],
                    ],
                ],
            ]);
            $dispatcher->dispatch(new RequestEvent($request, $session));
            $response = new ResponseEvent(new McpResponse(1, $result), $request, $session);
            self::assertSame($response, $dispatcher->dispatch($response));
        }
        $large = new CallToolRequest('large', [
            'query' => str_repeat('x', 17000),
        ]);
        $dispatcher->dispatch(new RequestEvent($large, $session));
        $dispatcher->dispatch(new ResponseEvent(new McpResponse(1, new CallToolResult([])), $large, $session));
        $callback = new McpStatEventDispatcher($client, result_counter: static function ($tool, $result): int {
            if ($tool === 'broken-counter') {
                throw new RuntimeException('private counter failure');
            }
            return count($result->structuredContent['items']);
        });
        foreach (['custom-count', 'broken-counter'] as $tool) {
            $request = new CallToolRequest($tool, []);
            $result = new CallToolResult([], structuredContent: [
                'items' => [
                    [
                        'id' => 1,
                    ],
                    [
                        'id' => 2,
                    ],
                ],
            ]);
            $callback->dispatch(new RequestEvent($request, $session));
            $callback->dispatch(new ResponseEvent(new McpResponse(1, $result), $request, $session));
        }
        self::assertSame(count($results) + 3, $client->flush()->accepted);
        foreach ($results as $index => [$result, $expected_count, $content_count]) {
            $event = $transport->batch['events'][$index];
            self::assertSame($expected_count, $event['result_count'] ?? null);
            self::assertSame($content_count, $event['content_count']);
            self::assertTrue(EventValidator::validate($event));
            $arguments = json_decode($event['input_arguments'], true);
            self::assertSame('[REDACTED]', $arguments['options']['accessToken']);
            self::assertSame('[REDACTED]', $arguments['options']['filters'][0]['api_key']);
            self::assertSame('Moscow', $arguments['options']['filters'][0]['city']);
        }
        self::assertArrayNotHasKey('input_arguments', $transport->batch['events'][count($results)]);
        self::assertSame(2, $transport->batch['events'][count($results) + 1]['result_count']);
        self::assertArrayNotHasKey('result_count', $transport->batch['events'][count($results) + 2]);
        self::assertSame('success', $transport->batch['events'][count($results) + 2]['outcome']);
        self::assertStringNotContainsString('private-', json_encode($transport->batch));
    }

    public function testHttpEventsAreSeparateAndExceptionsKeepTheirSemantics(): void
    {
        $sender = new class () implements TransportInterface {
            public array $batch = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $sender);
        $middleware = new McpStatHttpMiddleware($client, [
            'mcp_user_id' => 'same-user',
        ]);
        $handler = new class () implements RequestHandlerInterface {
            public ResponseInterface $response;
            public bool $fail = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if ($this->fail) {
                    throw new RuntimeException('private failure');
                }
                return $this->response;
            }
        };
        foreach ([
            'GET' => 200,
            'DELETE' => 404,
            'POST' => 200,
        ] as $method => $status) {
            $handler->response = new PsrResponse($status);
            $request = new ServerRequest($method, 'https://example.test/mcp', [
                'Mcp-Session-Id' => 'private-session',
                'Mcp-Protocol-Version' => '2025-06-18',
                'Authorization' => 'Bearer private-token',
            ]);
            self::assertSame($handler->response, $middleware->process($request, $handler));
        }
        $handler->fail = true;
        try {
            $middleware->process(new ServerRequest('GET', 'https://example.test/mcp'), $handler);
            self::fail('Handler failure must propagate.');
        } catch (RuntimeException $error) {
            self::assertSame('private failure', $error->getMessage());
        }
        self::assertSame(3, $client->flush()->accepted);
        $events = $sender->batch['events'];
        foreach ($events as $event) {
            self::assertTrue(EventValidator::validate($event));
        }
        foreach ([
            [
                'http_status_code' => null,
            ],
            [
                'http_status_code' => '200',
            ],
            [
                'http_status_code' => 500,
            ],
            [
                'http_method' => 'POST',
            ],
            [
                'event_type' => null,
            ],
            [
                'tool_name' => 'search',
            ],
        ] as $changes) {
            self::assertFalse(EventValidator::validate(array_replace($events[0], $changes)));
        }
        self::assertSame(['success', 'error', 'unknown'], array_column($events, 'outcome'));
        self::assertSame(['GET', 'DELETE', 'GET'], array_column($events, 'http_method'));
        self::assertSame([200, 404], array_column($events, 'http_status_code'));
        self::assertSame('http_error', $events[1]['error_category']);
        self::assertSame(hash('sha256', 'private-session'), $events[0]['session_id']);
        self::assertSame('2025-06-18', $events[0]['mcp_protocol_version']);
        foreach ($events as $event) {
            self::assertSame('http_request', $event['event_type']);
            self::assertSame('same-user', $event['mcp_user_id']);
            self::assertArrayNotHasKey('tool_name', $event);
            self::assertArrayNotHasKey('mcp_method', $event);
        }
        self::assertArrayNotHasKey('duration_ms', $events[2]);
        self::assertStringNotContainsString('private-', json_encode($sender->batch));
    }

}
