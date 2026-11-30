<?php

declare(strict_types=1);

namespace McpStat;

enum OutcomeReason: string
{
    case OBSERVATION_TIMEOUT = 'observation_timeout';
    case CONNECTION_LOST = 'connection_lost';
    case CANCELLED = 'cancelled';
    case SHUTDOWN = 'shutdown';
    case OTHER = 'other';
}
