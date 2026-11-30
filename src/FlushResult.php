<?php

declare(strict_types=1);

namespace McpStat;

final class FlushResult
{
    public function __construct(
        public readonly int $accepted,
        public readonly int $dropped,
        public readonly string $reason,
    ) {
    }
}
