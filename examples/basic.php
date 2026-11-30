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
    'transport' => 'stdio',
]);

// Здесь приложение выполняет инструмент и определяет число результатов.
$call->success(result_count: 0, content_count: 1);

// Приложение выбирает момент отправки: после ответа или между заданиями worker.
$result = $client->flush();
if ($result->dropped > 0) {
    // В stdio стандартный вывод используется протоколом MCP.
    file_put_contents('php://stderr', 'MCPStat delivery: ' . $result->reason . PHP_EOL);
}
