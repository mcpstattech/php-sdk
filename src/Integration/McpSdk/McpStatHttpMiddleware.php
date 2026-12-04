<?php

declare(strict_types=1);

namespace McpStat\Integration\McpSdk;

use Closure;
use McpStat\Client;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Совместимый отдельный middleware; для общего HTTP-контекста используйте StreamableHttpIntegration. */
final class McpStatHttpMiddleware implements MiddlewareInterface
{
    private readonly StreamableHttpIntegration $integration;

    public function __construct(
        Client $client,
        array $metadata = [],
        ?Closure $client_ip_resolver = null,
    ) {
        $this->integration = new StreamableHttpIntegration(
            $client,
            $metadata,
            client_ip_resolver: $client_ip_resolver,
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $this->integration->process($request, $handler);
    }
}
