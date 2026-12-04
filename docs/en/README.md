# MCPStat PHP SDK

Standalone PHP library for collecting MCP telemetry and sending it to **Metrix**.
One package contains an independent core and optional official MCP SDK integration.
McpStat::track() connects automatic observation; the application decides when to send events.
Source: [mcpstattech/php-sdk](https://github.com/mcpstattech/php-sdk).

## Installation

The package is available on [Packagist](https://packagist.org/packages/mcpstat/php-sdk):

```sh
composer require mcpstat/php-sdk
```

Composer selects a stable version; no custom `repositories` configuration is required.
This checkout prepares **0.5.0**, which is not published yet. Stable installation will not include
these changes until a release tag is published. See [CHANGELOG](../../CHANGELOG.md) for migration from 0.3.

For local development, you can use a sibling `mcpstat-sdk/php-sdk` directory as a path repository.
The path is relative to the consuming application's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../mcpstat-sdk/php-sdk",
            "options": {
                "symlink": true
            }
        }
    ],
    "require": {
        "mcpstat/php-sdk": "@dev"
    }
}
```

The package does not configure application integration automatically.
Changing the installation source preserves the `McpStat` namespace and package interfaces.

## Requirements and integration

PHP 8.1+, ext-curl, and ext-mbstring. There are no third-party PHP runtime dependencies.
Examples: [basic observation](../../examples/basic.php), [PHP-FPM](../../examples/php-fpm.php),
[CLI/worker](../../examples/worker.php), and [MCP server with track()](../../examples/mcp-server.php).
They use synthetic results; running them with a real key
sends events to Metrix.

```php
use McpStat\Client;
use McpStat\Config;
use McpStat\ErrorCategory;

$client = new Client(new Config(
    api_key: (string) getenv('MCPSTAT_COUNTER_KEY'),
    environment: 'production',
));

$call = $client->startToolCall('search', [
    'transport' => 'streamable_http',
]);

try {
    $items = search($arguments); // The application's existing handler.
    $call->success(result_count: count($items));
} catch (Throwable $error) {
    $call->error(ErrorCategory::EXECUTION_ERROR);
    throw $error;
}

// At the application's chosen delivery point, separately from the handler:
$result = $client->flush();
```

`Config` validates the key, endpoint, metadata, and limits; invalid configuration throws an exception.
The default endpoint is `https://metrix.mcpstat.com/v1/events`; explicitly set `allow_http: true`
for local HTTP. Keep keys in the environment and required settings in tracked configuration.
Use one Client per counter key and bounded batch of events. In long-running processes, call `flush()`
between jobs or batches. The SDK registers no global shutdown handlers and does not manage application responses.

## Unified Streamable HTTP integration

One StreamableHttpIntegration connects the dispatcher, HTTP middleware, Client, and shared metadata.
The application supplies environment settings, an opaque user ID, and the argument capture decision.
The SDK extracts protocol metadata from the HTTP request.

```php
use McpStat\Client;
use McpStat\Config;
use McpStat\Integration\McpSdk\StreamableHttpIntegration;

$client = new Client(new Config(api_key: (string) getenv('MCPSTAT_COUNTER_KEY')));
$integration = new StreamableHttpIntegration(
    $client,
    metadata: [
        'mcp_user_id' => $opaque_authenticated_user_id,
    ],
    result_path: 'items',
);
$integration->track($builder);
$server = $builder->build();
// Put $integration->middleware() first in the existing secured transport middleware stack.
// After finishing the response, the application calls $integration->flush().
```

The complete [Streamable HTTP example](../../examples/streamable-http.php) uses the native MCP transport,
preserves security middleware, and delivers after the response under PHP-FPM.
track() returns the same Builder; middleware() returns this object's middleware;
flush() sends the original Client's buffer. Repeated track() with the same object and Builder is safe.
Use a separate integration for another key or user metadata configuration. Reusing one integration across
HTTP requests does not mix their protocol context: process() scopes it to the request, restores it in finally,
and isolates concurrent Fibers. New Fibers do not automatically inherit HTTP context. Completion of suspended
MCP calls involving sampling/elicitation remains unsupported.

For POST, middleware supplies context to the dispatcher without creating a separate HTTP event.
GET/DELETE produce http_request with the same shared metadata. For handshake-era connections, the
current request's protocol version wins over session and static metadata. For MCP 2026-07-28, the
validated RequestMeta takes precedence. Only a single Mcp-Protocol-Version value recognized by the installed
MCP SDK's ProtocolVersion enum is accepted. An absent header gives 2025-03-26, matching the tested transport.
Empty, repeated, or unsupported values are not exported as HTTP request versions; the native
ProtocolVersionMiddleware owns request rejection. The SDK changes no headers, arguments, responses, or access
settings. Persistent tool session IDs come from the MCP session, not an HTTP header override;
handshake-era GET/DELETE hash the session header. Do not supply mcp_protocol_version, session_id, or transport manually when using this integration.

### Counting with result_path

result_path is a dot-separated sequence of field names: items, results, or data.items.
It is a simple path without JSONPath, wildcards, or automatic field selection. structuredContent takes
precedence; JSON from a single TextContent is parsed only when structuredContent is absent.
A found empty list gives 0. Missing fields, null, objects, strings, malformed JSON, or multiple text blocks
mean an unknown count: result_count is omitted. Even an empty response without the configured field does not
mean 0. Tool errors receive no result_count.

Use the existing result_counter for heterogeneous application formats. result_path and result_counter
cannot be supplied together; configuration errors are reported when constructing the integration or tracking.
With neither option, the previous root-list counting behavior is preserved. result_path is also an additional
named argument to McpStat::track() and McpStatEventDispatcher.

## initialize and tools/list

track() and StreamableHttpIntegration automatically observe initialize and tools/list as
`event_type=mcp_request`, including successful replies and JSON-RPC errors before any tools/call.
They capture client/session metadata, IP when available, duration and outcome. Initialization parameters,
tool catalogs, schemas, descriptions and pagination cursors are not captured. initialize reads client
name/version from the request and protocol version from the successful server reply.
Argument capture and result_counter/result_path apply only to tool calls.

Manual integrations may call startMcpRequest('initialize')->initialized($negotiated_protocol_version)
or startMcpRequest('tools/list')->success(). error(ErrorCategory::JSONRPC_ERROR, $code) and unknown()
use the existing outcome contract. Other MCP methods are rejected. tool_name, input_arguments,
result_count, content_count and HTTP fields are forbidden for mcp_request.

These requests appear in the journal/live feed under MCP request and do not increase Calls.
They count against the existing telemetry event quota. Repeated initialization does not identify a new
person; repeated tools/list calls, including catalog pages, produce separate events.
Only dispatched synchronous MCP requests are observed; notifications and requests rejected before the
dispatcher are outside this scope. Update Metrix before deploying this SDK: older receivers reject
mcp_request. No new ClickHouse columns are required for this event type.

## MCP integration with track()

Install `mcp/sdk` in the application for automatic observation. The tested versions are **0.7.1 and 0.10.0**,
used by integration tests. It provides RequestEvent, ResponseEvent, ErrorEvent and Builder::setEventDispatcher().
An arbitrary release providing only ReferenceHandlerInterface is insufficient. This package does not install MCP
automatically or update application dependencies.

```php
use McpStat\Client;
use McpStat\Config;
use McpStat\McpStat;

$client = new Client(new Config(api_key: (string) getenv('MCPSTAT_COUNTER_KEY')));
// $builder already contains the application's security settings, handlers, and tools.
McpStat::track($builder, $client, metadata: [
    'transport' => 'streamable_http',
]);
$server = $builder->build();
```

track() returns the same Builder and must run before build(). Register tools before or after track().
The existing ReferenceHandler, event dispatcher, tool schemas, arguments, responses, and access checks are
preserved. No tools or schema parameters are injected. Repeating track() with identical arguments does nothing.
Different settings on the same Builder, replacing its dispatcher and tracking again, or tracking a clone
of an already tracked Builder causes LogicException. Setup errors are explicit; the application decides
whether to disable telemetry. Do not call setEventDispatcher() after track(): that replaces observation.

The tested Builder has no dispatcher getter. To preserve the application's dispatcher, track() reads its private
eventDispatcher property with ReflectionProperty, then installs the wrapper through the public setter.
This is the only access to Builder internals. Re-run integration tests when upgrading MCP SDK.
An incompatible Builder is rejected before its dispatcher is replaced.

McpStatEventDispatcher observes synchronous initialize, tools/list and tools/call: success and JSON-RPC Error,
plus isError for tool calls, including
unknown tools and schema failures that reach CallToolRequest. Timing ends at the response event, with no
telemetry I/O. Completion of suspended Fibers (sampling/elicitation), JSON parse failures, and authentication
failures before MCP are not covered. transport is not guessed; supply it as metadata when known.
For handshake-era connections, valid client identity and protocol version come from the MCP session.
For MCP 2026-07-28 they come from per-request metadata, as described below.
Persistent session_id is hashed with SHA-256; the application supplies mcp_user_id after authentication.
Session and request objects are never retained in the event buffer.

### Protocol and mcp/sdk versions

- `mcp/sdk 0.7.1`: MCP `2024-11-05`, `2025-03-26`, `2025-06-18`, and `2025-11-25`.
- `mcp/sdk 0.10.0`: the same revisions plus MCP `2026-07-28`; requires PHP 8.2+.
  The independent MCPStat core still supports PHP 8.1 without installing MCP dependencies.

Use `Mcp\Server\Server::builder()` with 0.10.0 and `Mcp\Server::builder()` with 0.7.1.
Events moved from `Mcp\Event` to `Mcp\Server\Event`; instrumentation accepts both APIs without
installing global aliases. Package examples select the available server class.

With 0.10.0, ordinary `Builder::build()` also serves MCP 2026-07-28 requests without `initialize`.
Client identity and protocol version come from the validated per-request `RequestMeta`, populated
by the native SDK from `params._meta`, ahead of HTTP/static metadata. Missing `clientInfo` means
no exported client name/version. Temporary Session IDs are never exported as `session_id`, even
if a stale ID remains in static metadata or HTTP headers. MCPStat does not synthesize analytics sessions.
For persistent handshake-era HTTP sessions on 0.10.0, the application must call `$builder->setSession()`;
without it, ephemeral session IDs are omitted too. The native SDK owns `server/discover`, header validation,
and version selection; MCPStat does not emit a separate event for `server/discover`.

MRTR is observed per attempt: `InputRequiredResult` produces `unknown` / `other`, without duration
or successful result counts. A client retry is a separate event. Logical-call aggregation and background
Tasks completion are not tracked. On 0.10.0, explicit `structuredContent: null` does not fall back to
text JSON or count as an empty result with count 0.

### Arguments and result counts

capture_arguments is off by default. Pass `capture_arguments: true` to track() to enable collection.
Before buffering, the integration recursively masks field names containing password, passwd, secret, token,
authorization, cookie, api_key, private_key, or credential, case-insensitively, including camelCase.
Values become [REDACTED]; original arguments are unchanged. Over 16 KiB, excessive nesting, or a JSON error
omits arguments without losing the call event. Field-name masking cannot find every secret inside arbitrary
text; enable collection deliberately. Metrix filtering remains an additional defense.

On success, content_count is the number of MCP content blocks. result_count is determined only for an explicit
list in structuredContent, or a JSON list in a single text block when structuredContent is absent.
A completely empty result counts as 0; objects, arbitrary text, and ambiguous responses have an unknown count.
Errors do not receive successful counts.

Supply a result_counter for application-specific formats such as CRM:

```php
use Mcp\Schema\Result\CallToolResult;

McpStat::track(
    $builder,
    $client,
    result_counter: static function (string $tool_name, CallToolResult $result): ?int {
        $data = $result->structuredContent;
        foreach (['items', 'results'] as $field) {
            if (isset($data[$field]) && is_array($data[$field]) && array_is_list($data[$field])) {
                return count($data[$field]);
            }
        }
        return isset($data['id']) && is_int($data['id']) && $data['id'] > 0 ? 1 : null;
    },
);
```

This is an alternative track() call, not a second call after the first example. Return a non-negative integer
or null. Counter failures preserve the tool response and event, omitting result_count.

### HTTP and application lifecycle

For separate wiring without StreamableHttpIntegration, add `new McpStatHttpMiddleware($client, $metadata)` from
`McpStat\Integration\McpSdk` before the existing security middleware; preserve that stack.
Use the same Client and consistent metadata for the dispatcher and middleware. The middleware observes only
GET/DELETE, without a second POST event. Original PSR-7 responses and handler exceptions are preserved.
Mcp-Session-Id is hashed; a valid Mcp-Protocol-Version is included as metadata.
Timing ends when the response returns, rather than at the end of an SSE stream.

track() performs no delivery, registers no shutdown handlers, and does not finish HTTP responses.
In CRM, the application registers Response::EVENT_AFTER_SEND and flushes only after successful
fastcgi_finish_request(). See the framework-free [PHP-FPM example](../../examples/php-fpm.php).
For CLI/workers, flush between jobs and during controlled process termination.

## Core contract

Each Client owns its buffer and counters, with no static client or shared state.
Finishing an observation and calling record() perform no network I/O. Only flush() calls the transport.
The core does not read HTTP requests, sessions, environment variables, or framework configuration:
the application supplies Config and metadata. Config and CurlTransport stay in one package;
TransportInterface allows an application to supply its own delivery implementation.

- startToolCall() / startHttpRequest() return a CallObservation even for invalid metadata:
  the event is omitted and the reason is counted in diagnostics.
- record() returns true when a completed event enters the buffer, or false when rejected.
  This confirms local recording, not delivery to Metrix.
- flush() returns FlushResult with accepted, dropped, and reason. An empty buffer causes no network I/O.
- discard(reason) clears the buffer without sending; subsequent observations continue to work.
- getStats() returns queued, queued_bytes, accepted, and dropped counters by reason for the Client's lifetime.
  queued_bytes measures the serialized pending batch, not total PHP process memory.
- noteDrop() accepts fixed reasons; an unknown reason is counted as observation_error.
  after_response_unavailable and after_response_error remain available for application diagnostics.

Invalid keys, endpoints, or limits cause InvalidArgumentException when Config is constructed.
Applications may catch initialization errors if telemetry is optional. Event validation and delivery errors
do not escape into tool handlers; applications continue handling their own tool errors.
Diagnostics contain counts and fixed reasons, without keys, event contents, or exception messages.

## Observations and data

`startToolCall()` creates a `tools/call` observation; complete it with one of these methods:

- `success(result_count: null, content_count: null)` — success with optional record and content-block counts.
- `error(ErrorCategory::TOOL_ERROR)` — tool failure; for JSON-RPC errors use
  `error(ErrorCategory::JSONRPC_ERROR, -32602)`.
- `unknown(OutcomeReason::CANCELLED)` — unknown outcome without duration.

The SDK generates a UUID v4, UTC timestamps with millisecond precision, and measures duration with `hrtime()`.
Completing an observation again does nothing. Unfinished observations are never sent.
`Client::record(array $event)` accepts a complete event without envelope fields, using the same validation rules.
The application retains its error handling and authorization; the SDK does not intercept tool execution.

Pass metadata as the second argument to `startToolCall()` / `startHttpRequest()`.
Supported metadata includes transport (`stdio`, `streamable_http`, `sse`, `other`), client name/version,
MCP protocol version, server version/build, environment, session_id, mcp_user_id, and input/output sizes.
See `EventValidator::OPTIONAL_FIELDS` and `EventValidator::STRING_LIMITS` for complete lists and limits.
Config's `environment` and `server_version` override observation metadata.

The manual Client API does not extract metadata from sessions or requests. Supply a SHA-256 hash of the session identifier
as `session_id`, and an opaque ID or account HMAC with a persistent secret as `mcp_user_id`.
Do not use tokens, IP addresses, emails, names, or chat IDs. A missing ID means an unknown user.

### Arguments and result counts

`input_arguments` is an optional string containing a JSON object, up to 16 KiB.
The application selects permitted data and masks secrets **before** passing it to the SDK.
This is the manual Client API contract. The track() integration prepares arguments and counts results as above.
Arbitrary text may contain secrets even when field names are safe.

```php
$call = $client->startToolCall('search', [
    'input_arguments' => json_encode([
        'query' => 'public search',
    ], JSON_THROW_ON_ERROR),
]);
$call->success(result_count: 0, content_count: 1);
```

`result_count` and `content_count` are non-negative integers allowed only on successful tool calls.
Zero differs from a missing count; leave unknown counts null. Count the current response for pagination.
Request, response, and exception objects and arbitrary fields are rejected by the validator.

### HTTP GET and DELETE

```php
$call = $client->startHttpRequest('GET', [
    'transport' => 'streamable_http',
]);
// The application handles the HTTP request.
$call->httpResponse(200);
// For an exception without a response: $call->unknown(OutcomeReason::OTHER).
```

GET and DELETE are supported: statuses 100–399 indicate success, 400–599 indicate error with `http_error`.
Unknown outcomes have no status or duration. POST is represented as a tool call.
The application chooses observation boundaries, including how to measure streaming responses.

## Client IP

StreamableHttpIntegration captures `client_ip` from the current request's `REMOTE_ADDR` for tool calls
and GET/DELETE events. Missing or invalid IPv4/IPv6 addresses are omitted. Request/Fiber isolation
also applies to IP addresses. stdio has no automatic client IP.

Forwarded, X-Forwarded-For and X-Real-IP are ignored. Behind a proxy, pass a `client_ip_resolver`
callback that uses your application's trusted proxy configuration, for example:

```php
$integration = new StreamableHttpIntegration(
    $client,
    client_ip_resolver: static fn ($request) => $request->getAttribute('trusted_client_ip'),
);
```

The application must set that trusted attribute. The callback receives the current ServerRequestInterface.
A null/invalid return or an exception omits the IP without losing the event or falling back to REMOTE_ADDR.
Use `static fn () => null` to disable capture. Static client_ip metadata is removed by the integration;
manual startToolCall()/startHttpRequest() metadata may include a valid `client_ip`.
McpStatHttpMiddleware also accepts `client_ip_resolver`. IP identifies an observed network endpoint,
which may belong to a cloud service, and does not replace mcp_user_id.
Update Metrix and apply its client_ip migration before using this SDK: older receivers reject the field.

## Delivery

`flush()` synchronously sends the buffer to Metrix. The application chooses the delivery point:
after completing an HTTP response or between CLI/worker jobs. Under PHP-FPM, the application can call
`fastcgi_finish_request()` before `flush()`; the SDK does not call it automatically. The application handles
request completion and client disconnection. The [PHP-FPM example](../../examples/php-fpm.php) sends only after successfully completing the FastCGI
response; without FastCGI it discards the buffer without synchronous delivery. In a worker, a PHP shutdown
handler does not replace flushing between jobs. There is no separate shutdown() method: the SDK owns no
background tasks or persistent connections.

Defaults: connect timeout 200 ms, total request timeout 5,000 ms, one attempt.
Metrix may take up to 2,000 ms to acknowledge Redis AOF persistence, so short timeouts can lose acknowledgements.
Configure limits through Config; timeout_ms cannot exceed 5,000. Delivery occupies the current process
until the HTTP operation finishes; there is no background sender.

The SDK sends `schema_version = 2`; the key identifies the counter, with no server_id/counter_id fields.
The receiver must support arguments, result counts, and http_request events.
The SDK does not update the receiver or apply its migrations.

## Buffering and failures

Defaults: at most 100 events and 256 KiB per serialized batch, including the envelope.
You can set `max_events` up to 500 and `max_buffer_bytes` up to 1 MiB.
Limits are checked before a record is added. When the buffer is full, the new event is discarded.
Invalid metadata and duplicate UUIDs within the current buffer are discarded separately without invalidating the batch.

`flush(): FlushResult` clears the extracted buffer **before** network delivery. Calling it again does not resend the batch;
a recursive call returns `reentrant_flush`. Each HTTP batch is sent once.

| Metrix response | reason | Behavior |
|---|---|---|
| 202 with valid batch_id and accepted | `accepted` | Treat as accepted |
| 202 with invalid acknowledgement | `invalid_acknowledgement` | Treat as lost/unconfirmed |
| 401 / 403 | `unauthorized` / `forbidden` | Discard; fix key/access |
| 429 | `rate_limited` | Discard; do not wait for Retry-After |
| 5xx | `unavailable` | Discard |
| 3xx | `redirect_rejected` | Reject redirects; do not forward the key |
| Other HTTP statuses | `rejected` | Discard |
| Network/timeout/TLS | `network_error` | Discard, although the server may have accepted the batch |
| Response larger than 16 KiB | `response_too_large` | Stop reading and discard |

`getStats()` returns the number and size of queued events, accepted counts, and loss counters by fixed reasons.
`FlushResult` contains `accepted`, `dropped`, and `reason`.
`dropped` means an acknowledgement is missing, not proof that the event is absent from Metrix.
There are no automatic retries, Retry-After delays, disk persistence, or process crash recovery.
Unfinished observations are lost when the process exits; the SDK does not infer their outcomes.
During a prolonged Metrix outage, each request may occupy an additional worker until the HTTP timeout.
Disable telemetry by not creating a Client; there is no automatic shared circuit breaker yet.

### Custom transport

TransportInterface::send(Config $config, string $payload, int $event_count): FlushResult receives a complete
JSON envelope and its event count. It owns one time-bounded delivery attempt, including validation of its
receiver's acknowledgement. Non-negative accepted and dropped counts must sum to event_count;
otherwise the entire batch is dropped with invalid_transport_result. Transport exceptions become transport_error.
Custom transports enforce their own timeout: Client cannot interrupt arbitrary PHP code.

The buffer is extracted before send(). Events recorded on the same Client during delivery remain for the next
flush(); a recursive flush() returns reentrant_flush. Both the outgoing batch and a new bounded buffer may exist
in memory during delivery. Network retries, automatic sending, and background processes in a custom transport
are outside the SDK contract.

## Checks

From the `php-sdk` root:

```sh
composer validate --strict
composer install
composer lint
composer test
php-cs-fixer fix --dry-run --diff --sequential
```

Install PHP CS Fixer 3 separately; it uses `.php-cs-fixer.dist.php`.
SDK tests use the package's own Composer autoloader and require-dev dependencies, including MCP SDK 0.7.1 or 0.10.0.
No CRM, Yii, or receiver is needed. McpFlowTest runs a real in-memory MCP exchange; IntegrationTest covers
track(), dispatcher preservation, opt-in capture, redaction, and HTTP middleware.
ModernProtocolTest is skipped only on mcp/sdk 0.7.1; on 0.10.0 it checks HTTP, stdio, and MRTR.
Isolated PHP-FPM and local fake Metrix check:

```sh
MCPSTAT_SDK_TEST_FPM=/absolute/path/to/php-fpm python3 tests/transport_http.py
```

This checks response before delivery, TLS, redirect/retry rejection, timeouts, response limits,
HTTP errors, and a 202 acknowledgement delayed by over two seconds. No live services or databases are used.

## Compatibility and CI

Only `McpStat\Integration\Yii2\YiiAfterResponse` has been removed.
The MCP dispatcher and HTTP middleware remain in this package; track() is the recommended entry point.
Argument capture is now explicit opt-in. See [CHANGELOG](../../CHANGELOG.md) for migration.

[CI](../../.github/workflows/ci.yml) checks Composer, syntax, and tests on PHP 8.1–8.5,
with mcp/sdk 0.7.1, PHP 8.2–8.5 with mcp/sdk 0.10.0, and style on PHP 8.1.
A separate CI job installs without require-dev and runs
php tests/core_smoke.php to check the standalone core. Run the PHP-FPM check separately as above.
The workflow does not publish the package. Git tags define versions; license: [MIT](../../LICENSE).
