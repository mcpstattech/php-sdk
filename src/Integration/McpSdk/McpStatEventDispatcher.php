<?php

declare(strict_types=1);

namespace McpStat\Integration\McpSdk;

use Closure;
use InvalidArgumentException;
use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use McpStat\Client;
use McpStat\ErrorCategory;
use McpStat\EventValidator;
use McpStat\OutcomeReason;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;
use WeakMap;

/** Наблюдение за синхронными tools/call без изменения запросов, ответов и авторизации MCP. */
final class McpStatEventDispatcher implements EventDispatcherInterface
{
    private WeakMap $pending;

    public function __construct(
        private readonly Client $client,
        private readonly ?EventDispatcherInterface $delegate = null,
        private readonly array $metadata = [],
        private readonly ?Closure $result_counter = null,
        private readonly bool $capture_arguments = false,
        private readonly ?string $result_path = null,
        private readonly ?Closure $metadata_provider = null,
    ) {
        if ($result_path !== null && ($result_counter !== null
            || !EventValidator::validString($result_path, 256) || in_array('', explode('.', $result_path), true))) {
            throw new InvalidArgumentException('Use a non-empty dot-separated result_path or a result_counter.');
        }
        $this->pending = new WeakMap();
    }

    public function dispatch(object $event): object
    {
        // Исключения существующего dispatcher сохраняют исходную семантику приложения.
        $event = $this->delegate?->dispatch($event) ?? $event;
        try {
            if (!$event instanceof RequestEvent && !$event instanceof ResponseEvent && !$event instanceof ErrorEvent) {
                return $event;
            }
            $request = $event->getRequest();
            if (!$request instanceof CallToolRequest) {
                return $event;
            }
            if ($event instanceof RequestEvent) {
                if (!isset($this->pending[$request])) {
                    $metadata = [
                        'session_id' => hash('sha256', (string) $event->getSession()->getId()),
                    ];
                    foreach ([
                        'client_name' => 'client_info.name',
                        'client_version' => 'client_info.version',
                        'mcp_protocol_version' => 'protocol_version',
                    ] as $field => $session_key) {
                        $value = $event->getSession()->get($session_key);
                        if (EventValidator::validString($value, EventValidator::STRING_LIMITS[$field])) {
                            $metadata[$field] = $value;
                        }
                    }
                    if ($this->capture_arguments) {
                        try {
                            $arguments = $this->sanitizeArguments($request->arguments);
                            $json = json_encode((object) $arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                            if (strlen($json) <= 16384) {
                                $metadata['input_arguments'] = $json;
                            }
                        } catch (Throwable) {
                            // Ошибка сериализации аргументов не должна терять сам факт вызова.
                        }
                    }
                    $http_metadata = $this->metadata_provider !== null ? ($this->metadata_provider)() : [];
                    // Сессию берём из MCP, а версию текущего HTTP-запроса — из его контекста.
                    unset($http_metadata['session_id']);
                    $this->pending[$request] = $this->client->startToolCall(
                        $request->name,
                        $http_metadata + $metadata + $this->metadata,
                    );
                }
                return $event;
            }
            $call = $this->pending[$request] ?? null;
            unset($this->pending[$request]);
            if ($call === null) {
                return $event;
            }
            if ($event instanceof ErrorEvent) {
                $call->error(ErrorCategory::JSONRPC_ERROR, $event->getError()->code);
            } else {
                $result = $event->getResponse()->result;
                if (!$result instanceof CallToolResult) {
                    $call->unknown(OutcomeReason::OTHER);
                } elseif ($result->isError) {
                    $call->error(ErrorCategory::TOOL_ERROR);
                } else {
                    $result_count = null;
                    try {
                        $result_count = $this->result_counter !== null
                            ? ($this->result_counter)($request->name, $result)
                            : $this->countResults($result);
                    } catch (Throwable) {
                        // Неизвестное число результатов сохраняется как NULL, а не как ноль.
                    }
                    $call->success(
                        is_int($result_count) && $result_count >= 0 ? $result_count : null,
                        count($result->content),
                    );
                }
            }
        } catch (Throwable) {
            $this->client->noteDrop('observation_error');
        }

        return $event;
    }

    /** Маскирует секреты по имени поля, включая вложенные объекты и массивы. */
    private function sanitizeArguments(array $arguments, int $depth = 0): array
    {
        if ($depth >= 30) {
            throw new RuntimeException('Arguments nesting limit exceeded.');
        }

        foreach ($arguments as $key => $value) {
            if (is_string($key) && preg_match(
                '/password|passwd|secret|token|authorization|cookie|api[_-]?key|private[_-]?key|credential/i',
                $key,
            )) {
                $arguments[$key] = '[REDACTED]';
            } elseif (is_array($value) || is_object($value)) {
                $sanitized = $this->sanitizeArguments((array) $value, $depth + 1);
                $arguments[$key] = is_object($value) ? (object) $sanitized : $sanitized;
            }
        }

        return $arguments;
    }

    /** Считает только явный список; произвольный текст не означает одну найденную запись. */
    private function countResults(CallToolResult $result): ?int
    {
        $data = $result->structuredContent;
        if ($data === null && count($result->content) === 1 && $result->content[0] instanceof TextContent) {
            $data = json_decode($result->content[0]->text, false, 32);
        }
        if ($this->result_path !== null) {
            foreach (explode('.', $this->result_path) as $field) {
                if (is_array($data) && array_key_exists($field, $data)) {
                    $data = $data[$field];
                } elseif (is_object($data) && property_exists($data, $field)) {
                    $data = $data->{$field};
                } else {
                    return null;
                }
            }
            return is_array($data) && array_is_list($data) ? count($data) : null;
        }
        if (is_array($data) && array_is_list($data)) {
            return count($data);
        }

        return $result->content === [] && $result->structuredContent === null ? 0 : null;
    }
}
