<?php

declare(strict_types=1);

namespace McpStat\Integration\Yii2;

use Closure;
use LogicException;
use McpStat\Client;
use McpStat\FlushResult;
use Throwable;
use WeakMap;
use yii\web\Response;

final class YiiAfterResponse
{
    private static ?WeakMap $registrations = null;

    /** Диагностика получает только счётчики и фиксированную причину, без тела ответа и credentials. */
    public static function register(Response $response, Client $client, ?Closure $diagnostics = null): void
    {
        self::$registrations ??= new WeakMap();
        if (isset(self::$registrations[$response])) {
            if (self::$registrations[$response] !== $client) {
                throw new LogicException('One Metrix client must be used per Yii response.');
            }
            return;
        }
        self::$registrations[$response] = $client;
        $sent = false;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($client, $diagnostics, &$sent): void {
            if ($sent) {
                return;
            }
            $sent = true;
            try {
                if ($client->getStats()['queued'] === 0) {
                    $result = new FlushResult(0, 0, 'empty');
                } elseif (PHP_SAPI !== 'fpm-fcgi' || !function_exists('fastcgi_finish_request')) {
                    $result = $client->discard('after_response_unavailable');
                } else {
                    // Yii AFTER_SEND ещё не означает, что FastCGI передал клиенту всё тело ответа.
                    ignore_user_abort(true);
                    if (!fastcgi_finish_request()) {
                        $result = $client->discard('after_response_unavailable');
                    } else {
                        $result = $client->flush();
                    }
                }
                if ($diagnostics !== null) {
                    $diagnostics($result, $client->getStats());
                }
            } catch (Throwable) {
                // В том числе не выпускаем исключения пользовательского диагностического logger.
                $client->discard('after_response_error');
            }
        });
    }
}
