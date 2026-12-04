<?php

declare(strict_types=1);

namespace McpStat\Tests;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\RequestMeta;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\InputRequiredResult;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Transport\StdioTransport;
use Mcp\Server\Transport\StreamableHttpTransport;
use McpStat\Client;
use McpStat\Config;
use McpStat\EventValidator;
use McpStat\FlushResult;
use McpStat\Integration\McpSdk\StreamableHttpIntegration;
use McpStat\McpStat;
use McpStat\Transport\TransportInterface;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ModernProtocolTest extends TestCase
{
    private Client $client;
    private array $batch = [];

    protected function setUp(): void
    {
        if (ProtocolVersion::tryFrom('2026-07-28') === null) {
            self::markTestSkipped('MCP 2026-07-28 requires mcp/sdk 0.10.0.');
        }
        $sender = $this->createMock(TransportInterface::class);
        $sender->method('send')->willReturnCallback(function (
            Config $config,
            string $payload,
            int $count,
        ): FlushResult {
            $this->batch = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            return new FlushResult($count, 0, 'accepted');
        });
        $this->client = new Client(new Config(str_repeat('k', 32)), $sender);
    }

    public function testModernHttpUsesRequestMetadataWithoutSessionAndKeepsNativeValidation(): void
    {
        $integration = new StreamableHttpIntegration($this->client, metadata: [
            'client_name' => 'stale-client',
            'client_version' => 'stale-version',
            'session_id' => 'stale-session',
        ], capture_arguments: true, result_path: 'items');
        $builder = Server::builder()->setServerInfo('test-modern', '1.0');
        $builder->addTool(static fn (): CallToolResult => new CallToolResult([], structuredContent: [
            'items' => [1, 2],
        ]), 'search');
        $builder->addTool(
            static fn (): CallToolResult => CallToolResult::error([new TextContent('private error')]),
            'deny',
        );
        $integration->track($builder);
        $server = $builder->build();
        $requests = [
            ['tools/list', [], 'first-client'],
            ['tools/call', ['name' => 'search', 'arguments' => ['apiKey' => 'private-secret']], 'second-client'],
            ['tools/call', ['name' => 'deny'], null],
            ['tools/call', ['name' => 'missing'], null],
        ];
        foreach ($requests as $id => [$method, $params, $client_name]) {
            $params['_meta'] = [
                RequestMeta::PROTOCOL_VERSION => '2026-07-28',
                RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
            ];
            if ($client_name !== null) {
                $params['_meta'][RequestMeta::CLIENT_INFO] = [
                    'name' => $client_name,
                    'version' => '2.0',
                ];
            }
            $request = new ServerRequest('POST', 'http://localhost/mcp', [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json, text/event-stream',
                'MCP-Protocol-Version' => '2026-07-28',
                'Mcp-Method' => $method,
                'Mcp-Name' => $params['name'] ?? '',
                'Mcp-Session-Id' => 'untrusted-session',
            ], json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => $method,
                'params' => $params,
            ], JSON_THROW_ON_ERROR), serverParams: [
                'REMOTE_ADDR' => '2001:db8::2',
            ]);
            $response = $server->run(new StreamableHttpTransport($request, middleware: [
                $integration,
                ...StreamableHttpTransport::defaultMiddleware(),
            ]));
            self::assertFalse($response->hasHeader('Mcp-Session-Id'));
            self::assertSame($method === 'tools/list' || ($params['name'] ?? '') !== 'missing'
                ? 200 : 400, $response->getStatusCode());
        }
        self::assertSame(4, $integration->flush()->accepted);
        self::assertSame(['success', 'success', 'error', 'error'], array_column($this->batch['events'], 'outcome'));
        self::assertSame(2, $this->batch['events'][1]['result_count']);
        self::assertSame('[REDACTED]', json_decode($this->batch['events'][1]['input_arguments'], true)['apiKey']);
        foreach ($this->batch['events'] as $id => $event) {
            self::assertTrue(EventValidator::validate($event));
            self::assertSame('2026-07-28', $event['mcp_protocol_version']);
            self::assertSame('2001:db8::2', $event['client_ip']);
            self::assertArrayNotHasKey('session_id', $event);
            if ($id < 2) {
                self::assertSame($requests[$id][2], $event['client_name']);
                self::assertSame('2.0', $event['client_version']);
            } else {
                self::assertArrayNotHasKey('client_name', $event);
                self::assertArrayNotHasKey('client_version', $event);
            }
        }
        self::assertStringNotContainsString('private-', json_encode($this->batch));
        foreach ([
            ['Mcp-Name', 'wrong-name', 400],
            ['MCP-Protocol-Version', '1900-01-01', 400],
            ['Origin', 'https://untrusted.example', 403],
        ] as [$header, $value, $status]) {
            $response = $server->run(new StreamableHttpTransport($request->withHeader($header, $value), middleware: [
                $integration,
                ...StreamableHttpTransport::defaultMiddleware(),
            ]));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('empty', $integration->flush()->reason);
        }
    }

    public function testModernStdioObservesDiscoverThenDirectCallsAndInputRequiredRetry(): void
    {
        $builder = Server::builder()->setServerInfo('test-modern', '1.0');
        $builder->addTool(static function (RequestContext $context): CallToolResult|InputRequiredResult {
            if ($context->getInputContext() === null) {
                return new InputRequiredResult([
                    'confirm' => ElicitRequest::forUrl('Confirm', 'https://example.test/confirm'),
                ]);
            }
            return new CallToolResult([], structuredContent: [1, 2]);
        }, 'confirm');
        McpStat::track($builder, $this->client, metadata: [
            'transport' => 'stdio',
        ]);
        $input = tmpfile();
        $output = tmpfile();
        foreach ([
            ['server/discover', []],
            ['tools/call', ['name' => 'confirm']],
            ['tools/call', [
                'name' => 'confirm',
                'inputResponses' => [
                    'confirm' => [
                        'result' => [
                            'action' => 'accept',
                        ],
                    ],
                ],
            ]],
        ] as $id => [$method, $params]) {
            $params['_meta'] = [
                RequestMeta::PROTOCOL_VERSION => '2026-07-28',
                RequestMeta::CLIENT_CAPABILITIES => [
                    'elicitation' => [
                        'url' => new \stdClass(),
                    ],
                ],
                RequestMeta::CLIENT_INFO => [
                    'name' => 'stdio-client',
                    'version' => '1.0',
                ],
            ];
            fwrite($input, json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => $method,
                'params' => $params,
            ], JSON_THROW_ON_ERROR) . "\n");
        }
        rewind($input);
        try {
            $transport = new class ($input, $output) extends StdioTransport {
                public function close(): void
                {
                    // Ответы проверяются до закрытия потоков.
                }
            };
            $builder->build()->run($transport);
            rewind($output);
            $responses = array_map(
                static fn (string $line): array => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
                array_filter(explode("\n", stream_get_contents($output))),
            );
        } finally {
            fclose($input);
            fclose($output);
        }
        self::assertContains('2026-07-28', $responses[0]['result']['supportedVersions']);
        self::assertSame('input_required', $responses[1]['result']['resultType']);
        self::assertSame('complete', $responses[2]['result']['resultType']);
        self::assertSame(2, $this->client->flush()->accepted);
        self::assertSame(['unknown', 'success'], array_column($this->batch['events'], 'outcome'));
        self::assertArrayNotHasKey('result_count', $this->batch['events'][0]);
        self::assertSame(2, $this->batch['events'][1]['result_count']);
        foreach ($this->batch['events'] as $event) {
            self::assertTrue(EventValidator::validate($event));
            self::assertSame('stdio-client', $event['client_name']);
            self::assertSame('2026-07-28', $event['mcp_protocol_version']);
            self::assertArrayNotHasKey('session_id', $event);
        }
    }

    public function testExplicitStructuredNullDoesNotFallBackToTextOrCountAsEmpty(): void
    {
        $builder = Server::builder();
        $builder->addTool(static fn (): CallToolResult => new CallToolResult(
            [new TextContent('[1,2,3]')],
            structuredContent: null,
        ), 'null-result');
        $builder->addTool(
            static fn (): CallToolResult => new CallToolResult([], structuredContent: null),
            'empty-null',
        );
        McpStat::track($builder, $this->client);
        $protocol = $builder->buildStateless();
        foreach (['null-result', 'empty-null'] as $id => $tool) {
            $response = $protocol->handleInline(json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => 'tools/call',
                'params' => [
                    'name' => $tool,
                    '_meta' => [
                        RequestMeta::PROTOCOL_VERSION => '2026-07-28',
                        RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
                    ],
                ],
            ], JSON_THROW_ON_ERROR));
            self::assertSame(200, $response->httpStatus);
        }
        self::assertSame(2, $this->client->flush()->accepted);
        foreach ($this->batch['events'] as $event) {
            self::assertSame('success', $event['outcome']);
            self::assertArrayNotHasKey('result_count', $event);
        }
    }
}
