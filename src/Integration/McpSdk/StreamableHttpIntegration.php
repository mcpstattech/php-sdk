<?php

declare(strict_types=1);

namespace McpStat\Integration\McpSdk;

use Closure;
use Fiber;
use InvalidArgumentException;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Server\Builder;
use McpStat\Client;
use McpStat\EventValidator;
use McpStat\FlushResult;
use McpStat\McpStat;
use McpStat\OutcomeReason;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use WeakMap;

/** Связывает наблюдение MCP и HTTP с одним клиентом и контекстом текущего запроса. */
final class StreamableHttpIntegration implements MiddlewareInterface
{
    private array $request_metadata = [];
    private WeakMap $fiber_metadata;
    private readonly Closure $metadata_provider;

    public function __construct(
        private readonly Client $client,
        private readonly array $metadata = [],
        private readonly ?Closure $result_counter = null,
        private readonly bool $capture_arguments = false,
        private readonly ?string $result_path = null,
        private readonly ?Closure $client_ip_resolver = null,
    ) {
        if ($result_path !== null && ($result_counter !== null
            || !EventValidator::validString($result_path, 256) || in_array('', explode('.', $result_path), true))) {
            throw new InvalidArgumentException('Use a non-empty dot-separated result_path or a result_counter.');
        }
        $this->fiber_metadata = new WeakMap();
        $this->metadata_provider = function (): array {
            $fiber = Fiber::getCurrent();
            $metadata = $fiber === null ? $this->request_metadata : ($this->fiber_metadata[$fiber] ?? []);
            return array_intersect_key($metadata, [
                'transport' => true,
                'client_ip' => true,
                'mcp_protocol_version' => true,
            ]);
        };
    }

    public function track(Builder $builder): Builder
    {
        $metadata = $this->metadata;
        unset($metadata['mcp_protocol_version'], $metadata['session_id'], $metadata['client_ip']);
        $metadata['transport'] = 'streamable_http';

        return McpStat::track(
            $builder,
            $this->client,
            $metadata,
            $this->result_counter,
            $this->capture_arguments,
            $this->result_path,
            $this->metadata_provider,
        );
    }

    public function middleware(): MiddlewareInterface
    {
        return $this;
    }

    public function flush(): FlushResult
    {
        return $this->client->flush();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $fiber = Fiber::getCurrent();
        $previous = $fiber === null ? $this->request_metadata : ($this->fiber_metadata[$fiber] ?? []);
        $metadata = $this->metadata;
        unset($metadata['mcp_protocol_version'], $metadata['session_id'], $metadata['client_ip']);
        $metadata['transport'] = 'streamable_http';
        $http_method = null;
        try {
            $http_method = $request->getMethod();
            $versions = $request->getHeader('Mcp-Protocol-Version');
            $version = $versions === [] ? ProtocolVersion::V2025_03_26->value : ($versions[0] ?? '');
            if (count($versions) <= 1
                && EventValidator::validString($version, EventValidator::STRING_LIMITS['mcp_protocol_version'])
                && ProtocolVersion::tryFrom($version) !== null) {
                $metadata['mcp_protocol_version'] = $version;
            }
            $session_id = $request->getHeaderLine('Mcp-Session-Id');
            if ($version !== '2026-07-28' && $session_id !== '') {
                $metadata['session_id'] = hash('sha256', $session_id);
            }
        } catch (Throwable) {
            $this->client->noteDrop('observation_error');
        }
        try {
            // Заголовки прокси разрешает только приложение через свой доверенный resolver.
            $client_ip = $this->client_ip_resolver !== null
                ? ($this->client_ip_resolver)($request)
                : ($request->getServerParams()['REMOTE_ADDR'] ?? null);
            if (is_string($client_ip) && filter_var($client_ip, FILTER_VALIDATE_IP) !== false) {
                $metadata['client_ip'] = $client_ip;
            }
        } catch (Throwable) {
            // Ошибка определения IP не должна влиять на обработку запроса или терять событие.
        }
        if ($fiber === null) {
            $this->request_metadata = $metadata;
        } else {
            $this->fiber_metadata[$fiber] = $metadata;
        }

        $call = null;
        try {
            if (in_array($http_method, ['GET', 'DELETE'], true)) {
                $call = $this->client->startHttpRequest($http_method, $metadata);
            }
            try {
                $response = $handler->handle($request);
            } catch (Throwable $error) {
                $call?->unknown(OutcomeReason::OTHER);
                throw $error;
            }
            $call?->httpResponse($response->getStatusCode());

            return $response;
        } finally {
            if ($fiber === null) {
                $this->request_metadata = $previous;
            } elseif ($previous === []) {
                unset($this->fiber_metadata[$fiber]);
            } else {
                $this->fiber_metadata[$fiber] = $previous;
            }
        }
    }
}
