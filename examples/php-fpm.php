<?php

declare(strict_types=1);

use McpStat\Client;
use McpStat\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

$client = new Client(new Config(
    api_key: (string) getenv('MCPSTAT_COUNTER_KEY'),
    environment: getenv('MCPSTAT_ENVIRONMENT') ?: null,
    server_version: getenv('MCPSTAT_SERVER_VERSION') ?: null,
));
$call = $client->startToolCall('search', [
    'transport' => 'streamable_http',
]);

// Здесь приложение выполняет инструмент и отправляет подготовленный им ответ.
$call->success(result_count: 0, content_count: 1);
header('Content-Type: application/json');
echo '{"ok":true}';

ignore_user_abort(true);
if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request') && fastcgi_finish_request()) {
    $result = $client->flush();
} else {
    $result = $client->discard('after_response_unavailable');
}
if ($result->dropped > 0) {
    error_log('MCPStat delivery: ' . $result->reason);
}
