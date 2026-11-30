<?php

declare(strict_types=1);

namespace McpStat\Transport;

use McpStat\Config;
use McpStat\FlushResult;

interface TransportInterface
{
    /**
     * Выполняет одну ограниченную по времени попытку доставки без управления буфером и жизненным циклом приложения.
     * Сумма accepted и dropped должна совпадать с event_count; dropped означает отсутствие подтверждения.
     */
    public function send(Config $config, string $payload, int $event_count): FlushResult;
}
