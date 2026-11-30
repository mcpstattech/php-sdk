<?php

declare(strict_types=1);

// Скопировать в отслеживаемый app/config/mcpstat.php; одинаково для всех PHP-FPM workers.
return [
    'api_key' => (string) (getenv('MCPSTAT_COUNTER_KEY') ?: getenv('MCPSTAT_PROJECT_KEY')),
    'endpoint' => getenv('MCPSTAT_ENDPOINT') ?: 'https://metrix.mcpstat.com/v1/events',
    'environment' => getenv('MCPSTAT_ENVIRONMENT') ?: 'production',
    'server_version' => getenv('MCPSTAT_SERVER_VERSION') ?: null,
];
