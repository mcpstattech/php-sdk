<?php

declare(strict_types=1);

namespace McpStat;

use DateTimeImmutable;
use DateTimeZone;

/** Локальная проверка контракта Metrix schema_version=2 до помещения события в буфер. */
final class EventValidator
{
    public const STRING_LIMITS = [
        'tool_name' => 256,
        'client_name' => 128,
        'client_version' => 128,
        'server_version' => 128,
        'server_build' => 128,
        'environment' => 64,
        'mcp_protocol_version' => 32,
        'session_id' => 128,
        'mcp_user_id' => 128,
    ];
    public const OPTIONAL_FIELDS = [
        'duration_ms', 'error_category', 'outcome_reason', 'jsonrpc_error_code', 'transport',
        'client_name', 'client_version', 'server_version', 'server_build', 'environment',
        'mcp_protocol_version', 'input_size_bytes', 'output_size_bytes',
        'session_id', 'mcp_user_id', 'event_type', 'http_method', 'http_status_code',
        'input_arguments', 'result_count', 'content_count', 'client_ip',
    ];

    public static function validate(array $event): bool
    {
        $http = ($event['event_type'] ?? 'tool_call') === 'http_request';
        $tool = ($event['event_type'] ?? 'tool_call') === 'tool_call';
        $required = ['event_id', 'started_at', 'outcome'];
        $required = array_merge($required, $http ? ['http_method'] : ['mcp_method']);
        if ($tool) {
            $required[] = 'tool_name';
        }
        if (array_diff($required, array_keys($event))
            || array_diff(array_keys($event), array_merge($required, self::OPTIONAL_FIELDS))
            || !is_string($event['event_id'])
            || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $event['event_id'])
            || ($tool && ($event['mcp_method'] ?? null) !== 'tools/call')
            || (!$http && !$tool && !in_array($event['mcp_method'] ?? null, ['initialize', 'tools/list'], true))
            || !in_array($event['outcome'], ['success', 'error', 'unknown'], true)) {
            return false;
        }
        if ((array_key_exists('event_type', $event)
            && !in_array($event['event_type'], ['tool_call', 'http_request', 'mcp_request'], true))
            || ($http && (array_key_exists('mcp_method', $event) || array_key_exists('tool_name', $event)
                || !in_array($event['http_method'] ?? null, ['GET', 'DELETE'], true)))
            || (!$http && !$tool && array_key_exists('tool_name', $event))
            || (!$http && (array_key_exists('http_method', $event) || array_key_exists('http_status_code', $event)))) {
            return false;
        }
        if ($http && ($event['outcome'] === 'unknown'
            ? array_key_exists('http_status_code', $event)
            : (!is_int($event['http_status_code'] ?? null) || $event['http_status_code'] < 100
                || $event['http_status_code'] > 599
                || ($event['outcome'] === 'success') !== ($event['http_status_code'] < 400)))) {
            return false;
        }
        if ($http && $event['outcome'] === 'error' && ($event['error_category'] ?? null) !== 'http_error') {
            return false;
        }
        $started = $event['started_at'];
        if (!is_string($started) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $started)) {
            return false;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $started, new DateTimeZone('UTC'));
        if (!$time || $time->format('Y-m-d\TH:i:s.v\Z') !== $started
            || $time->getTimestamp() < time() - 604800 || $time->getTimestamp() > time() + 300) {
            return false;
        }
        foreach (self::STRING_LIMITS as $field => $limit) {
            if ((($tool && $field === 'tool_name') || array_key_exists($field, $event))
                && !self::validString($event[$field] ?? null, $limit)) {
                return false;
            }
        }
        foreach (['duration_ms', 'input_size_bytes', 'output_size_bytes', 'result_count', 'content_count'] as $field) {
            if (array_key_exists($field, $event) && (!is_int($event[$field]) || $event[$field] < 0)) {
                return false;
            }
        }
        if (array_key_exists('transport', $event)
            && !in_array($event['transport'], ['stdio', 'streamable_http', 'sse', 'other'], true)) {
            return false;
        }
        if (array_key_exists('client_ip', $event) && (!is_string($event['client_ip'])
            || filter_var($event['client_ip'], FILTER_VALIDATE_IP) === false)) {
            return false;
        }
        if (array_key_exists('input_arguments', $event)) {
            $arguments = $event['input_arguments'];
            if (!$tool || !is_string($arguments) || strlen($arguments) > 16384
                || !mb_check_encoding($arguments, 'UTF-8')
                || !is_object(json_decode($arguments, false, 32))) {
                return false;
            }
        }
        foreach (['result_count', 'content_count'] as $field) {
            if (array_key_exists($field, $event) && (!$tool || $event['outcome'] !== 'success')) {
                return false;
            }
        }
        if ($event['outcome'] === 'error') {
            if (!is_string($event['error_category'] ?? null)
                || ErrorCategory::tryFrom($event['error_category']) === null) {
                return false;
            }
        } elseif (array_key_exists('error_category', $event)) {
            return false;
        }
        if ($event['outcome'] === 'unknown') {
            if (!is_string($event['outcome_reason'] ?? null)
                || OutcomeReason::tryFrom($event['outcome_reason']) === null
                || array_key_exists('duration_ms', $event)) {
                return false;
            }
        } elseif (array_key_exists('outcome_reason', $event)) {
            return false;
        }
        if (array_key_exists('jsonrpc_error_code', $event)
            && (($event['error_category'] ?? null) !== 'jsonrpc_error' || $event['outcome'] !== 'error'
                || !is_int($event['jsonrpc_error_code']) || $event['jsonrpc_error_code'] < -2147483648
                || $event['jsonrpc_error_code'] > 2147483647)) {
            return false;
        }

        return ($event['error_category'] ?? null) !== 'jsonrpc_error'
            || !array_key_exists('output_size_bytes', $event);
    }

    public static function validString(mixed $value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && mb_check_encoding($value, 'UTF-8')
            && mb_strlen($value, 'UTF-8') <= $limit && !preg_match('/[\x00-\x1f\x7f]/u', $value);
    }
}
