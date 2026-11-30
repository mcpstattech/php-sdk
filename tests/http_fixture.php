<?php

declare(strict_types=1);

use McpStat\Client;
use McpStat\Config;

if (getenv('MCPSTAT_SDK_HTTP_TEST') !== '1' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/bootstrap.php';
$mode = $_GET['mode'] ?? 'accepted';
$endpoint = getenv('MCPSTAT_SDK_TEST_ENDPOINT') . '/' . rawurlencode($mode);
if ($mode === 'tls') {
    $endpoint = getenv('MCPSTAT_SDK_TEST_TLS_ENDPOINT') . '/accepted';
}
$config = [
    'api_key' => str_repeat('k', 32),
    'endpoint' => $endpoint,
    'connect_timeout_ms' => 100,
    'allow_http' => $mode !== 'tls',
];
if ($mode !== 'delayed_ack') {
    $config['timeout_ms'] = $mode === 'slow' ? 1000 : 300;
}
$client = new Client(new Config(...$config));
$client->startToolCall('search')->success();
$client->startToolCall("invalid\nname")->success();
header('Content-Type: application/json');
echo '{"ok":true}';
ignore_user_abort(true);
if (!fastcgi_finish_request()) {
    throw new RuntimeException('FastCGI response could not be finished.');
}
$result = $client->flush();
file_put_contents(getenv('MCPSTAT_SDK_TEST_REPORT'), json_encode([
    'accepted' => $result->accepted,
    'dropped' => $result->dropped,
    'reason' => $result->reason,
    'stats' => $client->getStats(),
], JSON_THROW_ON_ERROR));
