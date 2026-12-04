<?php

declare(strict_types=1);

namespace McpStat;

use DateTimeImmutable;
use DateTimeZone;
use McpStat\Transport\CurlTransport;
use McpStat\Transport\TransportInterface;
use Throwable;

final class Client
{
    public const VERSION = '0.5.0';

    private array $events = [];
    private array $event_ids = [];
    private int $bytes = 0;
    private bool $flushing = false;
    private int $accepted = 0;
    private array $dropped = [];
    private string $prefix;
    private TransportInterface $transport;

    public function __construct(private readonly Config $config, ?TransportInterface $transport = null)
    {
        $this->transport = $transport ?? new CurlTransport();
        $header = json_encode([
            'schema_version' => 2,
            'sender_name' => 'mcpstat-php',
            'sender_version' => self::VERSION,
        ], JSON_THROW_ON_ERROR);
        $this->prefix = substr($header, 0, -1) . ',"events":[';
    }

    public function startToolCall(string $tool_name, array $metadata = []): CallObservation
    {
        return $this->startObservation([
            'mcp_method' => 'tools/call',
            'tool_name' => $tool_name,
        ], $metadata);
    }

    /** Наблюдает initialize/tools/list; вызовы инструментов остаются в startToolCall(). */
    public function startMcpRequest(string $mcp_method, array $metadata = []): CallObservation
    {
        if ($mcp_method === 'initialize') {
            // Версия известна из ответа сервера, а не из HTTP-заголовка или статической настройки.
            unset($metadata['mcp_protocol_version']);
        }

        return $this->startObservation([
            'event_type' => 'mcp_request',
            'mcp_method' => $mcp_method,
        ], $metadata);
    }

    public function startHttpRequest(string $http_method, array $metadata = []): CallObservation
    {
        return $this->startObservation([
            'event_type' => 'http_request',
            'http_method' => $http_method,
        ], $metadata);
    }

    /** Принимает только завершённые метаданные; ошибки не выходят в вызывающий инструмент. */
    public function record(array $event): bool
    {
        try {
            if (!EventValidator::validate($event)) {
                $this->noteDrop('invalid_event');
                return false;
            }
            $event['event_id'] = strtolower($event['event_id']);
            if (isset($this->event_ids[$event['event_id']])) {
                $this->noteDrop('duplicate_event');
                return false;
            }
            $json = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $size = strlen($json) + ($this->events ? 1 : 0);
            if (count($this->events) >= $this->config->max_events
                || strlen($this->prefix) + $this->bytes + $size + 2 > $this->config->max_buffer_bytes) {
                $this->noteDrop('buffer_full');
                return false;
            }
            $this->events[] = $json;
            $this->event_ids[$event['event_id']] = true;
            $this->bytes += $size;
            return true;
        } catch (Throwable) {
            $this->noteDrop('invalid_event');
            return false;
        }
    }

    /** Отправляет текущий буфер один раз; новые события во время отправки остаются до следующего flush(). */
    public function flush(): FlushResult
    {
        if ($this->flushing) {
            return new FlushResult(0, 0, 'reentrant_flush');
        }
        if (!$this->events) {
            return new FlushResult(0, 0, 'empty');
        }
        $events = $this->events;
        $this->events = [];
        $this->event_ids = [];
        $this->bytes = 0;
        $this->flushing = true;
        $count = count($events);
        try {
            $result = $this->transport->send($this->config, $this->prefix . implode(',', $events) . ']}', $count);
            if ($result->accepted < 0 || $result->dropped < 0 || $result->accepted + $result->dropped !== $count) {
                $result = new FlushResult(0, $count, 'invalid_transport_result');
            }
            $this->accepted += $result->accepted;
            $this->noteDrop($result->reason, $result->dropped);
            return $result;
        } catch (Throwable) {
            $this->noteDrop('transport_error', $count);
            return new FlushResult(0, $count, 'transport_error');
        } finally {
            $this->flushing = false;
        }
    }

    public function discard(string $reason): FlushResult
    {
        $count = count($this->events);
        $this->events = [];
        $this->event_ids = [];
        $this->bytes = 0;
        $this->noteDrop($reason, $count);
        return new FlushResult(0, $count, $reason);
    }

    public function getStats(): array
    {
        return [
            'queued' => count($this->events),
            'queued_bytes' => $this->events ? strlen($this->prefix) + $this->bytes + 2 : 0,
            'accepted' => $this->accepted,
            'dropped' => $this->dropped,
        ];
    }

    /** Счётчики содержат только фиксированные причины; пользовательские значения не сохраняются. */
    public function noteDrop(string $reason, int $count = 1): void
    {
        if ($count < 1) {
            return;
        }
        $allowed = [
            'invalid_metadata', 'invalid_event', 'duplicate_event', 'observation_error', 'buffer_full',
            'transport_error',
            'invalid_transport_result', 'response_too_large', 'network_error', 'unauthorized', 'forbidden',
            'rate_limited', 'unavailable', 'redirect_rejected', 'rejected', 'invalid_acknowledgement',
            'after_response_unavailable', 'after_response_error',
        ];
        if (!in_array($reason, $allowed, true)) {
            $reason = 'observation_error';
        }
        $this->dropped[$reason] = ($this->dropped[$reason] ?? 0) + $count;
    }

    private function startObservation(array $fields, array $metadata): CallObservation
    {
        try {
            $allowed = array_diff(EventValidator::OPTIONAL_FIELDS, [
                'duration_ms', 'error_category', 'outcome_reason', 'jsonrpc_error_code',
                'event_type', 'http_method', 'http_status_code', 'result_count', 'content_count',
            ]);
            if (array_diff(array_keys($metadata), $allowed)) {
                $this->noteDrop('invalid_metadata');
                return new CallObservation($this, null, 0);
            }
            if ($this->config->environment !== null) {
                $metadata['environment'] = $this->config->environment;
            }
            if ($this->config->server_version !== null) {
                $metadata['server_version'] = $this->config->server_version;
            }
            $uuid = random_bytes(16);
            $uuid[6] = chr((ord($uuid[6]) & 0x0f) | 0x40);
            $uuid[8] = chr((ord($uuid[8]) & 0x3f) | 0x80);
            $hex = bin2hex($uuid);
            $event = $fields + $metadata + [
                'event_id' => substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
                    . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20),
                'started_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                    ->format('Y-m-d\TH:i:s.v\Z'),
            ];

            return new CallObservation($this, $event, hrtime(true));
        } catch (Throwable) {
            $this->noteDrop('observation_error');
            return new CallObservation($this, null, 0);
        }
    }
}
