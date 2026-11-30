# MCPStat PHP SDK

Collect MCP call telemetry, input arguments, and result counts, and send them to **Metrix** after responding to the client.
The `mcpstat/php-sdk` Composer package is independent of application and Metrix receiver files.
Source: [mcpstattech/php-sdk](https://github.com/mcpstattech/php-sdk).
Version 0.3 observes synchronous `tools/call` requests and separate HTTP GET/DELETE requests in Yii2/PHP-FPM.
There is no separate sender process or disk queue.

## Installation

The package is available on [Packagist](https://packagist.org/packages/mcpstat/php-sdk):

```sh
composer require mcpstat/php-sdk
```

Composer selects a stable version; no custom `repositories` configuration is required.
To restrict updates to the 0.3 series, use `composer require mcpstat/php-sdk:^0.3`.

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

## Requirements

PHP 8.1+, ext-curl, and ext-mbstring are required. The core has no third-party PHP package dependencies.
Adapters use `mcp/sdk`, PSR-14, and Yii2 already installed in the application.
The MCP adapter has been tested against `mcp/sdk` revision
`a6f415578fa789783d010274d11c922e97659a8a`, which includes
`Mcp\Event\RequestEvent`, `ResponseEvent`, `ErrorEvent`, and `Builder::setEventDispatcher()`.
An older version providing only `ReferenceHandlerInterface` is insufficient; the SDK does not patch vendor code.
Pin `mcp/sdk` in the application's lock file and run integration tests when upgrading it.

## Integrating with a Yii2/PHP-FPM MCP server

1. Copy [`examples/yii2-config.php`](../../examples/yii2-config.php) to a tracked application
   `config/mcpstat.php` file accessible as `@app/config/mcpstat.php`.
2. Pass `MCPSTAT_COUNTER_KEY` to PHP-FPM.
   Optional variables: `MCPSTAT_ENDPOINT`, `MCPSTAT_ENVIRONMENT`, and `MCPSTAT_SERVER_VERSION`.
3. Keep existing handlers, security middleware, and tool registrations when configuring `Mcp\Server\Builder`.
4. After registering tools and before calling `$builder->build()`, add:

```php
use McpStat\Client;
use McpStat\Config;
use McpStat\Integration\McpSdk\McpStatEventDispatcher;
use McpStat\Integration\McpSdk\McpStatHttpMiddleware;
use McpStat\Integration\Yii2\YiiAfterResponse;

$client = new Client(new Config(...require Yii::getAlias('@app/config/mcpstat.php')));
YiiAfterResponse::register(Yii::$app->response, $client);
$builder->setEventDispatcher(new McpStatEventDispatcher($client));

return $builder->build();
```

See [`examples/mcp-studio.php`](../../examples/mcp-studio.php) for a complete example with safe handling
of invalid configuration and local diagnostics. `Config` validates settings and may throw during initialization;
the example disables telemetry in that case while keeping MCP operational.
For a local HTTP endpoint, explicitly set `allow_http => true`; only HTTPS is allowed by default.

If the application already uses a PSR-14 dispatcher, pass it as the second argument to
`new McpStatEventDispatcher($client, $existingDispatcher)`. Its events and exceptions retain their existing behavior.
Do not call `setEventDispatcher()` again after connecting the SDK.

Each `Client` serves one HTTP request and one counter key. Registering the same Client on the same Response
again adds nothing; registering another Client on that Response is a configuration error.
Global static Clients and buffers shared across requests are not used.

## Observed events

The adapter uses native MCP events without changing application tools, arguments, responses, or access checks.
Client name and version come from the MCP session if they satisfy the Metrix contract;
the protocol version comes from the session or explicitly supplied request metadata.
Invalid optional session values are omitted.
`session_id` is the SHA-256 hash of the MCP session identifier; the original identifier is never sent.
After authentication, the application supplies a stable `mcp_user_id` through the third `metadata` argument
of `McpStatEventDispatcher`. Use an opaque ID or an HMAC of the account ID with a persistent server secret.
Access tokens, IP addresses, email addresses, names, and chat IDs are unsuitable for this field.
Different sessions with the same ID identify one user within the server.
A missing ID means an unknown user, rather than a new unique person.
Unknown tools and input JSON Schema errors that reach `CallToolRequest` are also observed.
HTTP authorization failures before MCP execution, JSON parsing errors, and completion of suspended Fibers
(sampling/elicitation) are not covered in this version. The adapter does not claim support for stdio or long-running workers.

| Response | outcome | Additional fields |
|---|---|---|
| `CallToolResult`, `isError=false` | `success` | Duration |
| `CallToolResult`, `isError=true` | `error` | `error_category=tool_error` |
| JSON-RPC Error | `error` | `error_category=jsonrpc_error`, numeric code |
| Unsupported result type | `unknown` | `outcome_reason=other`, no duration |

A batch tool is one MCP call. `success` does not mean that every business item in the batch succeeded.
The buffer contains JSON of allowed fields, including input arguments after masking.
`Request`, `Response`, and `Throwable` objects, result contents, headers, and error messages are not exported.

## Input arguments and result counts

SDK 0.3 automatically sends `input_arguments`: a JSON object encoded as a string, up to 16 KiB.
Fields whose names contain password, passwd, secret, token, authorization, cookie, api_key,
private_key, or credential are replaced with `[REDACTED]` at any depth. Matching is case-insensitive
and includes camelCase names such as apiKey. Metrix repeats masking for external senders.
Search query text is retained: masking by field name cannot detect secrets inside arbitrary text.
The sender is responsible for ensuring that argument contents may be collected.
Arguments that are too large, too deeply nested, or not serializable are omitted entirely;
the call event is still collected. Original tool arguments are not modified.

For a successful `CallToolResult`, the SDK sends:

- `content_count`: the number of MCP `content` blocks.
- `result_count`: the number of records in an explicit JSON list in `structuredContent`, or in a single text block
  when structuredContent is absent. A completely empty response without structuredContent has a count of 0.

For example, `content=[{text: "[]"}]` produces content_count=1 and result_count=0.
Arbitrary text, a JSON object, or multiple blocks do not establish a record count:
result_count is omitted. Errors and unknown outcomes do not receive successful result counts.
An object `{}` is not an empty list. For paginated results, the count covers the current response, not the total.

For a domain-specific wrapper such as `{"items":[...]}`, pass a counter as the fourth dispatcher argument:

```php
$builder->setEventDispatcher(new McpStatEventDispatcher(
    $client,
    metadata: $metadata,
    result_counter: static function (string $tool, \Mcp\Schema\Result\CallToolResult $result): ?int {
        if ($tool !== 'search') {
            return null;
        }
        $items = $result->structuredContent['items'] ?? null;
        return is_array($items) && array_is_list($items) ? count($items) : null;
    },
));
```

An existing dispatcher can still be supplied as the second argument. The counter returns a non-negative integer
or null; a counter failure neither loses the event nor changes the tool response.
For manual observation, use `$client->startToolCall('search', ['input_arguments' => '{"query":"Yii2"}'])`
and `$call->success(result_count: 0, content_count: 1)`. Manual senders must mask arguments before passing them to the SDK.
Zero and a missing count remain distinct, including for older events.

## GET and DELETE

Add `McpStatHttpMiddleware($client, $metadata)` first in the existing `StreamableHttpTransport`
middleware stack, preserving security middleware. Use the same `Client` as the dispatcher.
It observes only GET/DELETE, returns the original PSR-7 response, and does not suppress transport exceptions.
Exported fields include `event_type=http_request`, `http_method`, `http_status_code`, `outcome`, `duration_ms`,
the session ID hash, and explicitly supplied user metadata. HTTP statuses 400–599 indicate an error;
an exception without a response produces `unknown` without duration or status.
Duration measures time until a PSR-7 response is returned, rather than the full lifetime of an SSE stream.
A client without a reliable link to the handshake remains unknown.
POST is observed by the dispatcher as a tool call; it does not generate a second HTTP event.

For `mcp/sdk` versions that do not persist `protocol_version`, pass current HTTP request metadata to the dispatcher:
set `mcp_protocol_version` from `Mcp-Protocol-Version`; without the header, the transport uses `2025-03-26`.
Filter invalid values with `EventValidator::validString()`.
These values must not come from tool arguments. Example:

```php
$metadata = [
    'mcp_protocol_version' => $protocol_version,
    'mcp_user_id' => $opaque_authenticated_user_id,
];
$builder->setEventDispatcher(new McpStatEventDispatcher($client, metadata: $metadata));
$middleware = [new McpStatHttpMiddleware($client, $metadata), ...$existing_security_middleware];
```

The Metrix receiver must support `schema_version = 2`, input arguments, result counts, and `http_request` events.
Before connecting the SDK, the receiver administrator must update Metrix and apply its migrations
through the normal deployment process. Older events remain `tool_call`.
An older receiver rejects the new fields; the SDK does not update the receiver or apply migrations.

## Manual observation

```php
$call = $client->startToolCall('search', [
    'transport' => 'streamable_http',
]);

// The application executes the tool.
$call->success();
// Or $call->error(ErrorCategory::TOOL_ERROR);
// Or $call->unknown(OutcomeReason::CANCELLED);
```

A UUID v4 is generated when observation starts. UTC timestamps have millisecond precision; duration uses `hrtime()`.
Completing the same observation again does nothing. `unknown` does not include `duration_ms`.
`Client::record(array $event)` accepts a complete `schema_version = 2` event without envelope fields.
Manual metadata uses the same strict field allowlist as Metrix.

## After-response delivery

`YiiAfterResponse` registers one `Response::EVENT_AFTER_SEND` handler. When the buffer is non-empty,
it sets `ignore_user_abort(true)`, checks for PHP-FPM, calls `fastcgi_finish_request()`,
and executes `flush()` only after FastCGI has finished successfully.
The SDK does not call `Response::send()` again, emit output, or let exceptions escape this handler,
including exceptions from diagnostic callbacks. If FastCGI is unavailable, events are discarded
with reason `after_response_unavailable`; there is no synchronous fallback.

The PHP-FPM worker remains occupied until delivery finishes. Defaults: HTTP connect timeout 200 ms,
total cURL timeout 5,000 ms, one attempt. Both timeout values can be reduced.
Metrix acknowledges a batch only after Redis AOF has been flushed to disk: `WAITAOF` may take up to 2,000 ms.
The SDK timeout allows additional time for connecting, processing the batch, and transmitting the response.
If an integration explicitly sets the previous `timeout_ms => 1000`, remove that setting or increase it to 5,000 ms;
the maximum allowed value is 5,000 ms.
This limits the HTTP operation, not OS scheduling or execution time of arbitrary diagnostic callbacks.
Diagnostic callbacks should perform only fast local writes.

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
Disable telemetry by not connecting the adapters; there is no automatic shared circuit breaker yet.

## Checks

Run these commands from the `php-sdk` repository root:

```sh
composer validate --strict
composer install
composer test
composer lint
```

Code style uses `.php-cs-fixer.dist.php`. If PHP CS Fixer 3 is installed separately:

```sh
php-cs-fixer fix --dry-run --diff --sequential
```

To test adapters, use the autoloader of an application with Yii2 and the required MCP SDK revision installed:

```sh
MCPSTAT_SDK_TEST_AUTOLOAD=/absolute/path/to/application/vendor/autoload.php composer test
```

Adapter tests are explicitly skipped when optional dependencies are missing. Core tests always run.
The contract is also checked against the Metrix validator when its autoloader is available to the test runner.

Isolated tests with real PHP-FPM and a local Metrix simulator:

```sh
MCPSTAT_SDK_TEST_AUTOLOAD=/absolute/path/to/application/vendor/autoload.php \
MCPSTAT_SDK_TEST_FPM=/absolute/path/to/php-fpm \
python3 tests/transport_http.py
```

These cover responding to the client before delivery, TLS, no redirects or retries, timeouts, response size limits,
HTTP errors, and 202 acknowledgements, including a delay longer than two seconds with the default SDK timeout.
No production application, databases, or real Metrix receiver are used.

## CI and releases

The workflow [`.github/workflows/ci.yml`](../../.github/workflows/ci.yml) is located in the `php-sdk` repository root.
GitHub Actions runs on push, pull requests, and manual dispatch:

- PHP 8.1–8.5: validate `composer.json`, install test dependencies, run `composer lint` and `composer test`.
- PHP 8.1: check PSR-12 and project rules with PHP CS Fixer 3 without modifying files.

Tests run without optional dependencies; skipped adapter tests are listed in the log.
CI does not test integration with Yii2, MCP SDK, or real PHP-FPM; use the commands above for those checks.
The workflow does not publish packages, create tags, or require application secrets.
See the [GitHub Actions workflow syntax documentation](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax).

The package is distributed under the [MIT license](../../LICENSE), with `license: MIT` in `composer.json`.
CI validates Composer metadata with `--strict`. Package versions are derived from Git tags such as `v0.3.0`.
Packagist auto-updates are configured through a GitHub webhook for the `push` event.
Pushing a new tag to GitHub automatically triggers version indexing in Packagist;
there is no need to click Update on the package page.

The SDK sends `schema_version = 2`; the counter is identified by its key. Neither configuration nor payloads
include `server_id` or `counter_id`. The configuration example temporarily accepts the older
`MCPSTAT_PROJECT_KEY` variable as a fallback key source. The receiver still supports older v1 SDKs:
their supplied server_id must match Counter.server_id.
