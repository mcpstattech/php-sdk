<?php

declare(strict_types=1);

use Mcp\Server\Builder;
use McpStat\Client;
use McpStat\Config;
use McpStat\FlushResult;
use McpStat\Integration\McpSdk\McpStatEventDispatcher;
use McpStat\Integration\Yii2\YiiAfterResponse;
use Psr\EventDispatcher\EventDispatcherInterface;
use yii\web\Response;

// Вызывать в buildServer() после штатной настройки Builder, до build().
return static function (
    Builder $builder,
    Response $response,
    array $config,
    ?EventDispatcherInterface $delegate = null,
): void {
    try {
        $client = new Client(new Config(...$config));
        YiiAfterResponse::register($response, $client, static function (FlushResult $result, array $stats): void {
            if ($result->dropped > 0 || $stats['dropped']) {
                Yii::warning([
                    'reason' => $result->reason,
                    'accepted' => $result->accepted,
                    'dropped' => $stats['dropped'],
                ], 'mcpstat.delivery');
            }
        });
        $builder->setEventDispatcher(new McpStatEventDispatcher($client, $delegate));
    } catch (Throwable) {
        // Ошибка настройки SDK не должна отключать MCP. Не журналируем исходное исключение или config.
        try {
            Yii::warning('MCPStat telemetry is disabled: setup failed.', 'mcpstat.delivery');
        } catch (Throwable) {
        }
    }
};
