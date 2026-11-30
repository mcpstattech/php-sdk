<?php

declare(strict_types=1);

namespace McpStat\Transport;

use McpStat\Config;
use McpStat\FlushResult;

interface TransportInterface
{
    public function send(Config $config, string $payload, int $event_count): FlushResult;
}
