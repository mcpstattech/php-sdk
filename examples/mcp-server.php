<?php

declare(strict_types=1);

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Transport\StdioTransport;
use McpStat\Client;
use McpStat\Config;
use McpStat\McpStat;

require dirname(__DIR__) . '/vendor/autoload.php';

$client = new Client(new Config(
    api_key: (string) getenv('MCPSTAT_COUNTER_KEY'),
));
$server_class = class_exists(\Mcp\Server\Server::class) ? \Mcp\Server\Server::class : Server::class;
$builder = $server_class::builder();
$builder->setServerInfo('example', '1.0.0');
$builder->addTool(
    static fn (): CallToolResult => new CallToolResult([new TextContent('[]')]),
    'search',
);
McpStat::track($builder, $client, metadata: [
    'transport' => 'stdio',
]);
$server = $builder->build();
try {
    // Пример завершается по EOF; длительно работающий сервер также отправляет события между заданиями.
    $server->run(new StdioTransport());
} finally {
    $result = $client->flush();
    if ($result->dropped > 0) {
        file_put_contents('php://stderr', 'MCPStat delivery: ' . $result->reason . PHP_EOL);
    }
}
