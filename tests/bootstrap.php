<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Только тесты: прежние импорты запускают один набор сценариев с обеими версиями MCP SDK.
foreach ([
    'Mcp\\Server' => 'Mcp\\Server\\Server',
    'Mcp\\Event\\RequestEvent' => 'Mcp\\Server\\Event\\RequestEvent',
    'Mcp\\Event\\ResponseEvent' => 'Mcp\\Server\\Event\\ResponseEvent',
    'Mcp\\Event\\ErrorEvent' => 'Mcp\\Server\\Event\\ErrorEvent',
    'Mcp\\Capability\\Registry\\ElementReference' => 'Mcp\\Server\\Capability\\Registry\\ElementReference',
    'Mcp\\Capability\\Registry\\ReferenceHandlerInterface'
        => 'Mcp\\Server\\Capability\\Registry\\ReferenceHandlerInterface',
] as $legacy => $current) {
    if (!class_exists($legacy) && !interface_exists($legacy)
        && (class_exists($current) || interface_exists($current))) {
        class_alias($current, $legacy);
    }
}
