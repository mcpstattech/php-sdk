<?php

declare(strict_types=1);

namespace McpStat;

use Throwable;

final class CallObservation
{
    private bool $finished = false;

    /** @internal Создаётся через методы Client::startToolCall(), startMcpRequest() или startHttpRequest(). */
    public function __construct(
        private readonly Client $client,
        private ?array $event,
        private readonly int $started_ns,
    ) {
    }

    public function success(?int $result_count = null, ?int $content_count = null): void
    {
        $fields = [];
        if ($result_count !== null) {
            $fields['result_count'] = $result_count;
        }
        if ($content_count !== null) {
            $fields['content_count'] = $content_count;
        }
        $this->finish('success', $fields);
    }

    /** Подтверждает initialize с версией протокола, возвращённой сервером. */
    public function initialized(string $protocol_version): void
    {
        $this->finish('success', [
            'mcp_protocol_version' => $protocol_version,
        ]);
    }

    public function error(ErrorCategory $category, ?int $jsonrpc_error_code = null): void
    {
        $fields = [
            'error_category' => $category->value,
        ];
        if ($jsonrpc_error_code !== null) {
            $fields['jsonrpc_error_code'] = $jsonrpc_error_code;
        }
        $this->finish('error', $fields);
    }

    public function unknown(OutcomeReason $reason): void
    {
        $this->finish('unknown', [
            'outcome_reason' => $reason->value,
        ]);
    }

    public function httpResponse(int $status_code): void
    {
        $fields = [
            'http_status_code' => $status_code,
        ];
        if ($status_code >= 400) {
            $fields['error_category'] = ErrorCategory::HTTP_ERROR->value;
        }
        $this->finish($status_code < 400 ? 'success' : 'error', $fields);
    }

    private function finish(string $outcome, array $fields = []): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $event = $this->event;
        $this->event = null;
        if ($event === null) {
            return;
        }
        try {
            $event['outcome'] = $outcome;
            if ($outcome !== 'unknown') {
                $event['duration_ms'] = max(0, (int) ((hrtime(true) - $this->started_ns) / 1000000));
            }
            $this->client->record(array_replace($event, $fields));
        } catch (Throwable) {
            $this->client->noteDrop('observation_error');
        }
    }
}
