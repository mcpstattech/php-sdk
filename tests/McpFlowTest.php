<?php

declare(strict_types=1);

namespace McpStat\Tests;

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Transport\StdioTransport;
use McpStat\Client;
use McpStat\Config;
use McpStat\EventValidator;
use McpStat\FlushResult;
use McpStat\McpStat;
use McpStat\Transport\TransportInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpFlowTest extends TestCase
{
    public static function legacyVersions(): array
    {
        return [
            '2024-11-05' => ['2024-11-05'],
            '2025-03-26' => ['2025-03-26'],
            '2025-06-18' => ['2025-06-18'],
            '2025-11-25' => ['2025-11-25'],
        ];
    }

    #[DataProvider('legacyVersions')]
    public function testRealSdkKeepsCustomHandlerAndObservesPreHandlerErrors(string $version): void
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
        $handler = new class () implements ReferenceHandlerInterface {
            public int $calls = 0;

            public function handle(ElementReference $reference, array $arguments): mixed
            {
                $this->calls++;
                if (($arguments['query'] ?? '') === 'success') {
                    return new CallToolResult([], structuredContent: [1, 2]);
                }
                return CallToolResult::error([new TextContent('Synthetic RBAC denial')]);
            }
        };
        $builder = Server::builder();
        $builder->setServerInfo('test', '1.0.0');
        $builder->setProtocolVersion(ProtocolVersion::from($version));
        $builder->setReferenceHandler($handler);
        $builder->addTool(static fn (string $query): string => $query, 'search', inputSchema: [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                ],
            ],
            'required' => ['query'],
        ]);
        McpStat::track($builder, $client, metadata: [
            'transport' => 'stdio',
        ]);
        $builder->addTool(static fn (string $query): string => $query, 'later', inputSchema: [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                ],
            ],
            'required' => ['query'],
        ]);
        $input = fopen('php://memory', 'r+');
        $output = fopen('php://memory', 'r+');
        $messages = [
            [
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => $version,
                    'capabilities' => new \stdClass(),
                    'clientInfo' => [
                        'name' => 'test',
                        'version' => '1.0.0',
                    ],
                ],
            ],
            [
                'method' => 'notifications/initialized',
            ],
            [
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'search',
                    'arguments' => [
                        'query' => 'x',
                    ],
                ],
            ],
            [
                'id' => 3,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'search',
                    'arguments' => [
                        'query' => 1,
                    ],
                ],
            ],
            [
                'id' => 4,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'unknown',
                ],
            ],
            [
                'id' => 5,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'later',
                    'arguments' => [
                        'query' => 'success',
                    ],
                ],
            ],
            [
                'id' => 6,
                'method' => 'tools/list',
            ],
        ];
        foreach ($messages as $message) {
            fwrite($input, json_encode([
                'jsonrpc' => '2.0',
            ] + $message, JSON_THROW_ON_ERROR) . "\n");
        }
        rewind($input);
        try {
            $transport = new class ($input, $output) extends StdioTransport {
                public function close(): void
                {
                    // Потоки теста читаются после завершения Server::run().
                }
            };
            $builder->build()->run($transport);
            rewind($output);
            $responses = array_map(
                fn ($line) => json_decode($line, true, 16, JSON_THROW_ON_ERROR),
                array_filter(explode("\n", stream_get_contents($output))),
            );
        } finally {
            fclose($input);
            fclose($output);
        }
        self::assertSame($version, $responses[0]['result']['protocolVersion']);
        self::assertSame(2, $handler->calls);
        self::assertTrue($responses[1]['result']['isError']);
        self::assertSame(-32602, $responses[2]['error']['code']);
        self::assertSame(
            class_exists(\Mcp\Server\Server::class) ? -32602 : -32601,
            $responses[3]['error']['code'],
        );
        self::assertFalse($responses[4]['result']['isError']);
        foreach ($responses[5]['result']['tools'] as $tool) {
            self::assertSame(['query'], array_keys($tool['inputSchema']['properties']));
        }
        self::assertSame(6, $client->flush()->accepted);
        [$initialize, $first_call, $invalid_call, $missing_call, $last_call, $list] = $sender->batch['events'];
        self::assertSame('initialize', $initialize['mcp_method']);
        self::assertSame('tools/list', $list['mcp_method']);
        foreach ([$initialize, $list] as $event) {
            self::assertSame('mcp_request', $event['event_type']);
            self::assertSame('success', $event['outcome']);
            self::assertArrayNotHasKey('tool_name', $event);
            self::assertArrayNotHasKey('result_count', $event);
            self::assertArrayNotHasKey('input_arguments', $event);
            self::assertTrue(EventValidator::validate($event));
        }
        self::assertSame($responses[0]['result']['protocolVersion'], $initialize['mcp_protocol_version']);
        self::assertSame($initialize['session_id'], $list['session_id']);
        self::assertSame('test', $sender->batch['events'][0]['client_name']);
        self::assertSame('stdio', $sender->batch['events'][0]['transport']);
        self::assertSame('success', $last_call['outcome']);
        self::assertSame(2, $last_call['result_count']);
        self::assertArrayNotHasKey('input_arguments', $last_call);
        self::assertSame(
            ['tool_error', 'jsonrpc_error', 'jsonrpc_error'],
            array_column($sender->batch['events'], 'error_category')
        );
        self::assertStringNotContainsString('Synthetic RBAC denial', json_encode($sender->batch));
    }
}
