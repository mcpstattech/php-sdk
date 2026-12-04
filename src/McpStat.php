<?php

declare(strict_types=1);

namespace McpStat;

use Closure;
use LogicException;
use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Server\Builder;
use Mcp\Server\Event\ErrorEvent as ServerErrorEvent;
use Mcp\Server\Event\RequestEvent as ServerRequestEvent;
use Mcp\Server\Event\ResponseEvent as ServerResponseEvent;
use McpStat\Integration\McpSdk\McpStatEventDispatcher;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use WeakMap;

final class McpStat
{
    private static ?WeakMap $registrations = null;

    /** Подключает наблюдение до build(), сохраняя диспетчер и обработчики приложения. */
    public static function track(
        Builder $builder,
        Client $client,
        array $metadata = [],
        ?Closure $result_counter = null,
        bool $capture_arguments = false,
        ?string $result_path = null,
        ?Closure $metadata_provider = null,
    ): Builder {
        if ((!class_exists(RequestEvent::class) || !class_exists(ResponseEvent::class)
            || !class_exists(ErrorEvent::class))
            && (!class_exists(ServerRequestEvent::class) || !class_exists(ServerResponseEvent::class)
                || !class_exists(ServerErrorEvent::class))) {
            throw new LogicException('Unsupported mcp/sdk: see the MCPStat compatibility documentation.');
        }
        if (!method_exists($builder, 'setEventDispatcher')
            || !property_exists(Builder::class, 'eventDispatcher')) {
            throw new LogicException('Unsupported mcp/sdk: see the MCPStat compatibility documentation.');
        }

        // У Builder нет getter: читаем поле, но устанавливаем обёртку через публичный API.
        $delegate = (new ReflectionProperty(Builder::class, 'eventDispatcher'))->getValue($builder);
        if ($delegate !== null && !$delegate instanceof EventDispatcherInterface) {
            throw new LogicException('Unsupported mcp/sdk event dispatcher.');
        }

        self::$registrations ??= new WeakMap();
        $options = [$client, $metadata, $result_counter, $capture_arguments, $result_path, $metadata_provider];
        if (isset(self::$registrations[$builder])) {
            $registration = self::$registrations[$builder];
            if ($registration['options'] !== $options || $registration['dispatcher'] !== $delegate) {
                throw new LogicException('MCPStat is already configured on this Builder; keep one configuration.');
            }

            return $builder;
        }
        if ($delegate instanceof McpStatEventDispatcher) {
            throw new LogicException('MCPStat dispatcher is already installed; track a fresh builder.');
        }

        $dispatcher = new McpStatEventDispatcher(
            $client,
            $delegate,
            $metadata,
            $result_counter,
            $capture_arguments,
            $result_path,
            $metadata_provider,
        );
        $builder->setEventDispatcher($dispatcher);
        self::$registrations[$builder] = [
            'options' => $options,
            'dispatcher' => $dispatcher,
        ];

        return $builder;
    }
}
