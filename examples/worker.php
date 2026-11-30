<?php

declare(strict_types=1);

use McpStat\Client;
use McpStat\Config;
use McpStat\ErrorCategory;

require dirname(__DIR__) . '/vendor/autoload.php';

$client = new Client(new Config(
    api_key: (string) getenv('MCPSTAT_COUNTER_KEY'),
));

// В приложении задания поступают из его собственной очереди.
$jobs = [
    static fn (): array => [],
    static fn (): array => [
        [
            'id' => 1,
        ],
    ],
];
foreach ($jobs as $job) {
    $call = $client->startToolCall('search', [
        'transport' => 'stdio',
    ]);
    try {
        $items = $job();
        $call->success(result_count: count($items));
    } catch (Throwable $error) {
        $call->error(ErrorCategory::EXECUTION_ERROR);
        // Приложение сохраняет собственную обработку ошибки задания.
        throw $error;
    } finally {
        // Отправка между заданиями не даёт буферу накапливаться весь срок жизни worker.
        $result = $client->flush();
        if ($result->dropped > 0) {
            file_put_contents('php://stderr', 'MCPStat delivery: ' . $result->reason . PHP_EOL);
        }
    }
}
