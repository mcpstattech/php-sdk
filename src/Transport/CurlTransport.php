<?php

declare(strict_types=1);

namespace McpStat\Transport;

use McpStat\Config;
use McpStat\FlushResult;
use Throwable;

final class CurlTransport implements TransportInterface
{
    private const MAX_RESPONSE_BYTES = 16384;

    public function send(Config $config, string $payload, int $event_count): FlushResult
    {
        $handle = null;
        try {
            $body = '';
            $oversized = false;
            $handle = curl_init($config->endpoint);
            if (!curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $config->api_key,
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => $config->allow_http ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_CONNECTTIMEOUT_MS => $config->connect_timeout_ms,
                CURLOPT_TIMEOUT_MS => $config->timeout_ms,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$oversized): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $oversized = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ])) {
                return new FlushResult(0, $event_count, 'transport_error');
            }
            if (curl_exec($handle) === false) {
                return new FlushResult(0, $event_count, $oversized ? 'response_too_large' : 'network_error');
            }
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if ($status !== 202) {
                $reason = match (true) {
                    $status === 401 => 'unauthorized',
                    $status === 403 => 'forbidden',
                    $status === 429 => 'rate_limited',
                    $status >= 500 => 'unavailable',
                    $status >= 300 && $status < 400 => 'redirect_rejected',
                    default => 'rejected',
                };
                return new FlushResult(0, $event_count, $reason);
            }
            $result = json_decode($body, true, 8);
            if (!is_array($result) || ($result['accepted'] ?? null) !== $event_count
                || !is_string($result['batch_id'] ?? null) || $result['batch_id'] === ''
                || strlen($result['batch_id']) > 128) {
                return new FlushResult(0, $event_count, 'invalid_acknowledgement');
            }

            return new FlushResult($event_count, 0, 'accepted');
        } catch (Throwable) {
            return new FlushResult(0, $event_count, 'transport_error');
        } finally {
            unset($handle);
        }
    }
}
