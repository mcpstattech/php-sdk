<?php

declare(strict_types=1);

namespace McpStat;

use InvalidArgumentException;

final class Config
{
    public function __construct(
        public readonly string $api_key,
        public readonly string $endpoint = 'https://metrix.mcpstat.com/v1/events',
        public readonly ?string $environment = null,
        public readonly ?string $server_version = null,
        public readonly int $max_events = 100,
        public readonly int $max_buffer_bytes = 262144,
        public readonly int $timeout_ms = 5000,
        public readonly int $connect_timeout_ms = 200,
        public readonly bool $allow_http = false,
    ) {
        $url = parse_url($endpoint);
        if ($url === false || empty($url['host']) || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || !in_array($url['scheme'] ?? '', $allow_http ? ['https', 'http'] : ['https'], true)) {
            throw new InvalidArgumentException(
                'Metrix requires an absolute HTTPS endpoint without credentials or query.',
            );
        }
        if (!preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $api_key)) {
            throw new InvalidArgumentException('A valid counter key is required.');
        }
        if ($max_events < 1 || $max_events > 500 || $max_buffer_bytes < 1024 || $max_buffer_bytes > 1048576
            || $timeout_ms < 1 || $timeout_ms > 5000 || $connect_timeout_ms < 1
            || $connect_timeout_ms > $timeout_ms) {
            throw new InvalidArgumentException('Invalid Metrix buffer or timeout limits.');
        }
        if (($environment !== null && !EventValidator::validString($environment, 64))
            || ($server_version !== null && !EventValidator::validString($server_version, 128))) {
            throw new InvalidArgumentException('Invalid server metadata.');
        }
    }

    public function __debugInfo(): array
    {
        return [
            'api_key' => '[redacted]',
            'endpoint' => $this->endpoint,
        ];
    }
}
