<?php

declare(strict_types=1);

namespace McpStat\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use McpStat\Client;
use McpStat\Config;
use McpStat\ErrorCategory;
use McpStat\EventValidator;
use McpStat\FlushResult;
use McpStat\OutcomeReason;
use McpStat\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClientTest extends TestCase
{
    public function testMetadataOnlyEventsValidateAndCompleteOnce(): void
    {
        $transport = new class () implements TransportInterface {
            public array $batch = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32), environment: 'test'), $transport);
        $call = $client->startToolCall('search');
        $call->success();
        $call->error(ErrorCategory::TOOL_ERROR);
        $client->startToolCall('error')->error(ErrorCategory::JSONRPC_ERROR, -32602);
        $client->startToolCall('unknown')->unknown(OutcomeReason::CANCELLED);
        self::assertSame(3, $client->getStats()['queued']);
        self::assertSame(3, $client->flush()->accepted);
        self::assertSame('empty', $client->flush()->reason);
        self::assertArrayNotHasKey('server_id', $transport->batch);
        self::assertSame(2, $transport->batch['schema_version']);
        self::assertSame(Client::VERSION, $transport->batch['sender_version']);
        $events = $transport->batch['events'];
        self::assertCount(3, array_unique(array_column($events, 'event_id')));
        foreach ($events as $event) {
            self::assertTrue(EventValidator::validate($event));
            self::assertSame('test', $event['environment']);
        }
        self::assertSame('success', $events[0]['outcome']);
        self::assertIsInt($events[0]['duration_ms']);
        self::assertSame(-32602, $events[1]['jsonrpc_error_code']);
        self::assertArrayNotHasKey('duration_ms', $events[2]);
        self::assertArrayNotHasKey('api_key', $transport->batch);
    }

    public function testManualObservationsKeepCountsAndHttpOutcomes(): void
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
        $client->startToolCall('search', [
            'transport' => 'stdio',
            'input_arguments' => '{"query":"public"}',
        ])->success(result_count: 0, content_count: 1);
        $client->startHttpRequest('GET')->httpResponse(200);
        $client->startHttpRequest('DELETE')->httpResponse(403);
        $client->startHttpRequest('GET')->unknown(OutcomeReason::CONNECTION_LOST);
        $client->startHttpRequest('POST')->httpResponse(200);
        $client->startMcpRequest('initialize', [
            'mcp_protocol_version' => '2025-03-26',
        ])->initialized('2025-11-25');

        self::assertSame(5, $client->flush()->accepted);
        self::assertSame(1, $client->getStats()['dropped']['invalid_event']);
        $events = $transport->batch['events'];
        foreach ($events as $event) {
            self::assertTrue(EventValidator::validate($event));
        }
        self::assertSame(0, $events[0]['result_count']);
        self::assertSame(1, $events[0]['content_count']);
        self::assertSame('{"query":"public"}', $events[0]['input_arguments']);
        self::assertSame('stdio', $events[0]['transport']);
        self::assertSame('http_request', $events[1]['event_type']);
        self::assertSame('success', $events[1]['outcome']);
        self::assertSame(200, $events[1]['http_status_code']);
        self::assertSame('error', $events[2]['outcome']);
        self::assertSame('http_error', $events[2]['error_category']);
        self::assertSame(403, $events[2]['http_status_code']);
        self::assertSame('unknown', $events[3]['outcome']);
        self::assertArrayNotHasKey('duration_ms', $events[3]);
        self::assertArrayNotHasKey('http_status_code', $events[3]);
        self::assertSame('2025-11-25', $events[4]['mcp_protocol_version']);
    }

    public function testMcpRequestMetadataIsStrict(): void
    {
        $event = [
            'event_id' => '550e8400-e29b-41d4-a716-446655440000',
            'started_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'event_type' => 'mcp_request',
            'outcome' => 'success',
        ];
        foreach (['initialize', 'tools/list'] as $method) {
            $event['mcp_method'] = $method;
            self::assertTrue(EventValidator::validate($event));
            foreach ([
                ['outcome' => 'error', 'error_category' => 'jsonrpc_error', 'jsonrpc_error_code' => -32602],
                ['outcome' => 'unknown', 'outcome_reason' => 'connection_lost'],
            ] as $fields) {
                self::assertTrue(EventValidator::validate(array_replace($event, $fields)));
            }
            foreach ([
                ['mcp_method' => 'tools/call'],
                ['mcp_method' => 'ping'],
                ['mcp_method' => null],
                ['tool_name' => 'search'],
                ['http_method' => 'GET'],
                ['http_status_code' => 200],
                ['input_arguments' => '{}'],
                ['result_count' => 0],
                ['content_count' => 1],
                ['cursor' => 'private-cursor'],
            ] as $fields) {
                self::assertFalse(EventValidator::validate(array_replace($event, $fields)));
            }
        }
    }

    public function testToolArgumentsAndCountsAreValidated(): void
    {
        $event = [
            'event_id' => '550e8400-e29b-41d4-a716-446655440000',
            'started_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'mcp_method' => 'tools/call',
            'tool_name' => 'search',
            'outcome' => 'success',
        ];
        $cases = [
            [true, ['input_arguments' => '{}', 'result_count' => 0, 'content_count' => 1]],
            [true, ['input_arguments' => '{"query":"search"}', 'result_count' => 12]],
            [true, ['input_arguments' => '{"query":"' . str_repeat('x', 16372) . '"}']],
            [false, ['input_arguments' => '{"query":"' . str_repeat('x', 16373) . '"}']],
            [false, ['input_arguments' => null]],
            [false, ['input_arguments' => []]],
            [false, ['input_arguments' => '[]']],
            [false, ['input_arguments' => '{bad}']],
            [false, ['result_count' => -1]],
            [false, ['result_count' => null]],
            [false, ['result_count' => '0']],
            [false, ['content_count' => 1.5]],
            [false, ['result_count' => 0, 'outcome' => 'error', 'error_category' => 'tool_error']],
            [false, ['content_count' => 0, 'outcome' => 'unknown', 'outcome_reason' => 'other']],
        ];
        foreach ($cases as [$valid, $changes]) {
            $copy = array_replace($event, $changes);
            self::assertSame($valid, EventValidator::validate($copy), json_encode($changes));
        }
    }

    public function testBadMetadataDoesNotPoisonOtherEvents(): void
    {
        $client = new Client(new Config(str_repeat('k', 32)));
        $client->startToolCall('search')->success();
        $client->startToolCall("bad\nname")->error(ErrorCategory::JSONRPC_ERROR, -32601);
        $client->startToolCall(str_repeat('x', 257))->success();
        $client->startToolCall('search', [
            'arguments' => 'secret',
        ])->success();
        $client->startToolCall('search', [
            'client_name' => "bad\x7f",
        ])->success();
        self::assertSame(1, $client->getStats()['queued']);
        self::assertSame(3, $client->getStats()['dropped']['invalid_event']);
        self::assertSame(1, $client->getStats()['dropped']['invalid_metadata']);
    }

    public function testCountAndEncodedByteCapsDropNewEvents(): void
    {
        $client = new Client(new Config(str_repeat('k', 32), max_events: 1));
        $client->startToolCall('first')->success();
        $client->startToolCall('second')->success();
        self::assertSame(1, $client->getStats()['queued']);
        self::assertSame(1, $client->getStats()['dropped']['buffer_full']);
        $small = new Client(new Config(str_repeat('k', 32), max_buffer_bytes: 1024));
        $small->startToolCall(str_repeat('😀', 256))->success();
        self::assertSame(0, $small->getStats()['queued']);
        self::assertSame(1, $small->getStats()['dropped']['buffer_full']);
    }

    public function testFlushClearsBeforeSendingAndSwallowsTransportExceptions(): void
    {
        $transport = new class () implements TransportInterface {
            public Client $client;
            public int $calls = 0;

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->calls++;
                TestCase::assertSame(0, $this->client->getStats()['queued']);
                TestCase::assertSame('reentrant_flush', $this->client->flush()->reason);
                throw new RuntimeException('Secret transport error');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $transport);
        $transport->client = $client;
        $client->startToolCall('search')->success();
        $result = $client->flush();
        self::assertSame('transport_error', $result->reason);
        self::assertSame(1, $result->dropped);
        self::assertSame('empty', $client->flush()->reason);
        self::assertSame(1, $transport->calls);
        self::assertSame([
            'transport_error' => 1,
        ], $client->getStats()['dropped']);
    }

    public function testInvalidTransportCountsAreDroppedWithoutResending(): void
    {
        foreach ([
            new FlushResult(-1, 2, 'accepted'),
            new FlushResult(2, -1, 'accepted'),
            new FlushResult(0, 0, 'accepted'),
            new FlushResult(2, 0, 'accepted'),
        ] as $invalid) {
            $transport = new class ($invalid) implements TransportInterface {
                public int $calls = 0;

                public function __construct(private readonly FlushResult $result)
                {
                }

                public function send(Config $config, string $payload, int $event_count): FlushResult
                {
                    $this->calls++;
                    return $this->result;
                }
            };
            $client = new Client(new Config(str_repeat('k', 32)), $transport);
            $client->startToolCall('search')->success();
            self::assertSame(0, $transport->calls);

            $result = $client->flush();
            self::assertSame('invalid_transport_result', $result->reason);
            self::assertSame(0, $result->accepted);
            self::assertSame(1, $result->dropped);
            self::assertSame(0, $client->getStats()['queued_bytes']);
            self::assertSame(1, $client->getStats()['dropped']['invalid_transport_result']);
            self::assertSame('empty', $client->flush()->reason);
            self::assertSame(1, $transport->calls);
        }
    }

    public function testEventsRecordedDuringDeliveryWaitForTheNextFlush(): void
    {
        $transport = new class () implements TransportInterface {
            public Client $client;
            public array $batches = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->batches[] = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                if (count($this->batches) === 1) {
                    $this->client->startToolCall('next')->success();
                }
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32)), $transport);
        $transport->client = $client;
        $client->startToolCall('first')->success();

        self::assertSame(1, $client->flush()->accepted);
        self::assertSame(1, $client->getStats()['queued']);
        self::assertSame('first', $transport->batches[0]['events'][0]['tool_name']);
        self::assertSame(1, $client->flush()->accepted);
        self::assertSame('next', $transport->batches[1]['events'][0]['tool_name']);
        self::assertSame(2, $client->getStats()['accepted']);
        self::assertSame('empty', $client->flush()->reason);
    }

    public function testSerializedByteLimitAndDiscardAllowFurtherObservations(): void
    {
        $transport = new class () implements TransportInterface {
            public array $payloads = [];

            public function send(Config $config, string $payload, int $event_count): FlushResult
            {
                $this->payloads[] = $payload;
                return new FlushResult($event_count, 0, 'accepted');
            }
        };
        $client = new Client(new Config(str_repeat('k', 32), max_buffer_bytes: 1024), $transport);
        $client->startToolCall(str_repeat('я', 256))->success();
        $client->startToolCall(str_repeat('ю', 256))->success();
        $client->startToolCall('unfinished');
        $bytes = $client->getStats()['queued_bytes'];

        self::assertSame(1, $client->getStats()['queued']);
        self::assertSame(1, $client->getStats()['dropped']['buffer_full']);
        self::assertSame(1, $client->flush()->accepted);
        self::assertSame($bytes, strlen($transport->payloads[0]));
        self::assertLessThanOrEqual(1024, $bytes);

        $client->startToolCall('discarded')->success();
        self::assertSame(1, $client->discard('after_response_unavailable')->dropped);
        self::assertSame(0, $client->getStats()['queued']);
        self::assertSame(0, $client->getStats()['queued_bytes']);
        self::assertSame('empty', $client->flush()->reason);
        self::assertCount(1, $transport->payloads);

        $client->startToolCall('after-discard')->success();
        self::assertSame(1, $client->flush()->accepted);
        self::assertCount(2, $transport->payloads);
    }

    public function testInvalidEventCombinationsAreRejected(): void
    {
        $event = [
            'event_id' => '550e8400-e29b-41d4-a716-446655440000',
            'started_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'mcp_method' => 'tools/call',
            'tool_name' => 'search',
            'outcome' => 'success',
        ];
        foreach ([
            [
                'event_type' => null,
            ],
            [
                'error_category' => 'tool_error',
            ],
            [
                'outcome' => 'error',
            ],
            [
                'outcome' => 'unknown',
                'outcome_reason' => 'shutdown',
                'duration_ms' => 0,
            ],
            [
                'duration_ms' => -1,
            ],
            [
                'transport' => 'http',
            ],
            [
                'output' => 'secret',
            ],
            [
                'started_at' => "bad\0time",
            ],
        ] as $changes) {
            self::assertFalse(EventValidator::validate(array_replace($event, $changes)));
        }
    }

    public function testConfigurationRejectsUnsafeEndpointAndRedactsKey(): void
    {
        $config = new Config(str_repeat('k', 32));
        ob_start();
        var_dump($config);
        $debug = ob_get_clean();
        self::assertStringNotContainsString($config->api_key, $debug);
        $this->expectException(InvalidArgumentException::class);
        new Config(str_repeat('k', 32), 'http://127.0.0.1/v1/events');
    }

    public function testDuplicateManualUuidCannotPoisonTheBatch(): void
    {
        $client = new Client(new Config(str_repeat('k', 32)));
        $event = [
            'event_id' => '550e8400-e29b-41d4-a716-446655440000',
            'started_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'mcp_method' => 'tools/call',
            'tool_name' => 'search',
            'outcome' => 'success',
        ];
        self::assertTrue($client->record($event));
        $event['event_id'] = strtoupper($event['event_id']);
        self::assertFalse($client->record($event));
        self::assertSame(1, $client->getStats()['queued']);
        self::assertSame(1, $client->getStats()['dropped']['duplicate_event']);
    }
}
