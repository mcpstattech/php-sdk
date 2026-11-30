<?php

declare(strict_types=1);

namespace McpStat\Tests;

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Event\RequestEvent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Transport\StdioTransport;
use McpStat\Client;
use McpStat\Config;
use McpStat\FlushResult;
use McpStat\Integration\McpSdk\McpStatEventDispatcher;
use McpStat\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;

final class McpFlowTest extends TestCase
{
    public function testRealSdkKeepsCustomHandlerAndObservesPreHandlerErrors(): void
    {
        if (!class_exists(RequestEvent::class)) {
            self::markTestSkipped('Set MCPSTAT_SDK_TEST_AUTOLOAD to an installed mcp/sdk autoloader.');
        }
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
                return CallToolResult::error([new TextContent('Synthetic RBAC denial')]);
            }
        };
        $builder = Server::builder();
        $builder->setServerInfo('test', '1.0.0');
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
        $builder->setEventDispatcher(new McpStatEventDispatcher($client));
        $input = fopen('php://memory', 'r+');
        $output = fopen('php://memory', 'r+');
        $messages = [
            [
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-03-26',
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
        self::assertSame(1, $handler->calls);
        self::assertTrue($responses[1]['result']['isError']);
        self::assertSame(-32602, $responses[2]['error']['code']);
        self::assertSame(-32601, $responses[3]['error']['code']);
        self::assertSame(3, $client->flush()->accepted);
        self::assertSame('test', $sender->batch['events'][0]['client_name']);
        self::assertSame(
            ['tool_error', 'jsonrpc_error', 'jsonrpc_error'],
            array_column($sender->batch['events'], 'error_category')
        );
        self::assertStringNotContainsString('Synthetic RBAC denial', json_encode($sender->batch));
    }
}
