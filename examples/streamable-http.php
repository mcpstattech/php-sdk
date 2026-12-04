<?php

declare(strict_types=1);

use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use McpStat\Client;
use McpStat\Config;
use McpStat\Integration\McpSdk\StreamableHttpIntegration;
use Nyholm\Psr7\ServerRequest;

require dirname(__DIR__) . '/vendor/autoload.php';

$client = new Client(new Config(api_key: (string) getenv('MCPSTAT_COUNTER_KEY')));
$integration = new StreamableHttpIntegration($client, result_path: 'items');
$server_class = class_exists(\Mcp\Server\Server::class) ? \Mcp\Server\Server::class : Server::class;
$builder = $server_class::builder();
$builder->setServerInfo('example-http', '1.0.0');
$builder->addTool(static fn (): CallToolResult => new CallToolResult([], structuredContent: [
    'items' => [],
]), 'search');
$integration->track($builder);
$server = $builder->build();

// Пример для localhost; в приложении используйте его PSR-7 запрос и настройки разрешённых хостов.
$request = new ServerRequest(
    $_SERVER['REQUEST_METHOD'] ?? 'POST',
    'http://localhost' . ($_SERVER['REQUEST_URI'] ?? '/mcp'),
    function_exists('getallheaders') ? getallheaders() : [],
    file_get_contents('php://input'),
);
$response = $server->run(new StreamableHttpTransport($request, middleware: [
    $integration->middleware(),
    ...StreamableHttpTransport::defaultMiddleware(),
]));
http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header($name . ': ' . $value, false);
    }
}
echo $response->getBody();

ignore_user_abort(true);
if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request') && fastcgi_finish_request()) {
    $integration->flush();
} else {
    $client->discard('after_response_unavailable');
}
