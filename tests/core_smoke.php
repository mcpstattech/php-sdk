<?php

declare(strict_types=1);

use McpStat\Client;
use McpStat\Config;
use McpStat\FlushResult;
use McpStat\McpStat;
use McpStat\Transport\TransportInterface;

require __DIR__ . '/bootstrap.php';

if (class_exists('Mcp\\Server') || class_exists('Mcp\\Server\\Server') || !class_exists(McpStat::class)) {
    throw new RuntimeException('Run this check with no dev dependencies installed.');
}
$transport = new class () implements TransportInterface {
    public function send(Config $config, string $payload, int $event_count): FlushResult
    {
        $batch = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        if ($batch['sender_version'] !== Client::VERSION || count($batch['events']) !== $event_count) {
            throw new RuntimeException('Invalid core payload.');
        }
        return new FlushResult($event_count, 0, 'accepted');
    }
};
$client = new Client(new Config(str_repeat('k', 32)), $transport);
$client->startToolCall('search')->success();
if ($client->flush()->accepted !== 1 || $client->flush()->reason !== 'empty') {
    throw new RuntimeException('Core delivery failed without optional dependencies.');
}
echo 'Core without MCP dependencies: passed.', PHP_EOL;
