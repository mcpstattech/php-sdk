<?php

declare(strict_types=1);

namespace McpStat\Integration\McpSdk;

use McpStat\Client;
use McpStat\EventValidator;
use McpStat\OutcomeReason;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/** GET и DELETE наблюдаются отдельно; тела, заголовки и исходные ID не экспортируются. */
final class McpStatHttpMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Client $client, private readonly array $metadata = [])
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!in_array($request->getMethod(), ['GET', 'DELETE'], true)) {
            return $handler->handle($request);
        }

        $call = null;
        try {
            $metadata = [
                'transport' => 'streamable_http',
            ] + $this->metadata;
            $session_id = $request->getHeaderLine('Mcp-Session-Id');
            if ($session_id !== '') {
                $metadata['session_id'] = hash('sha256', $session_id);
            }
            $version = $request->getHeaderLine('Mcp-Protocol-Version');
            if (EventValidator::validString($version, EventValidator::STRING_LIMITS['mcp_protocol_version'])) {
                $metadata['mcp_protocol_version'] = $version;
            }
            $call = $this->client->startHttpRequest($request->getMethod(), $metadata);
        } catch (Throwable) {
            $this->client->noteDrop('observation_error');
        }

        try {
            $response = $handler->handle($request);
        } catch (Throwable $error) {
            $call?->unknown(OutcomeReason::OTHER);
            throw $error;
        }
        $call?->httpResponse($response->getStatusCode());

        return $response;
    }
}
