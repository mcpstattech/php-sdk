# Changelog

## 0.5.0 — Unreleased

One package now combines a framework-independent telemetry core and optional MCP instrumentation.
The Client, Config, CallObservation, FlushResult, validation, buffering, and transport APIs retain
existing parameter names. The Metrix payload remains schema_version 2.
PHP 8.1+, ext-curl, and ext-mbstring remain required; there are no third-party PHP runtime requirements.

### Added

- MCP 2026-07-28 instrumentation with mcp/sdk 0.10.0, preserving the 0.7.1 event API and older protocol revisions.
  Validated per-request client metadata replaces session identity for modern requests; temporary session IDs
  are not exported. Native SDK discovery, transport validation, and access checks remain unchanged.
- MRTR input_required attempts remain unknown until a separate retry completes; no logical-call aggregation
  or background Tasks completion tracking is added. Explicit structured null no longer falls back to text.
- CI tests both MCP SDK versions; 0.10.0 integration requires PHP 8.2+, while the core retains PHP 8.1.

- Automatic initialize/tools/list observations use event_type=mcp_request, including JSON-RPC errors,
  client/session metadata and the negotiated initialize protocol version. No initialization parameters,
  tool catalogs or cursors are collected. Manual integrations can use startMcpRequest()/initialized().
  Requires the updated Metrix receiver; tool-call metrics keep their existing scope.

- Optional client_ip metadata accepts IPv4/IPv6. StreamableHttpIntegration captures REMOTE_ADDR per request;
  client_ip_resolver supports application-validated proxy addresses or disabling capture. Proxy headers
  are ignored by default; missing/invalid addresses and resolver failures do not drop the event.
  Requires the updated Metrix receiver and client_ip ClickHouse migration before use.

- StreamableHttpIntegration owns shared Client/metadata wiring for Builder observation and HTTP middleware,
  exposing track(), middleware(), and flush(). HTTP context is scoped to a request and isolated across Fibers.
- POST requests supply their validated MCP protocol version to the tool observer without a duplicate HTTP event.
  GET/DELETE use the same shared metadata. Native security middleware still owns request rejection.
- Optional result_path counts a list inside structuredContent or single-block text JSON; missing or non-list
  values remain unknown. result_counter remains available for custom formats; combining both is rejected.
- Existing static track() and direct dispatcher/middleware APIs remain available with their original arguments.
- McpStat::track() attaches observation to the official MCP Builder before build(), preserves the
  application's existing dispatcher, and prevents duplicate registration with identical settings.
  Conflicting registration fails explicitly without replacing the current dispatcher.
- The MCP dispatcher and GET/DELETE middleware remain in the same package. Integration tests use
  mcp/sdk 0.7.1 and 0.10.0. Core-only applications do not need to install MCP or PSR dependencies.
- Framework-free examples cover manual observations, track(), PHP-FPM, and workers.
- CI runs real MCP integration tests and separately checks the core without dev dependencies.
- Composer archives exclude installed dependencies, local caches, and composer.lock.

### Breaking changes

- Removed McpStat\Integration\Yii2\YiiAfterResponse. The application owns after-response delivery;
  the SDK registers no shutdown handlers and does not call fastcgi_finish_request().
- MCP argument capture is now off by default. Set capture_arguments: true explicitly on track()
  or McpStatEventDispatcher to enable recursive sensitive-key masking and bounded collection.
  Raw tool responses and error messages are not exported.
- The dispatcher no longer assumes streamable_http. Supply a known transport in metadata;
  the HTTP middleware always marks its GET/DELETE observations as streamable_http.

### Versioning

0.4.0 was developed on main but was not tagged or published. This release includes those changes;
there is no intermediate 0.4 release to install.

### Migration from 0.3

1. Keep Client and Config setup. Replace manual dispatcher wiring with McpStat::track(), or keep
   using McpStatEventDispatcher directly. Existing MCP class names and constructor arguments remain;
   capture_arguments is an additional optional final argument.
2. Prefer StreamableHttpIntegration for HTTP. Pass metadata and either result_path or your existing result_counter.
   The SDK hashes the session ID;
   applications still supply an opaque authenticated mcp_user_id. Enable argument capture only
   after checking the data policy; masking field names cannot find every secret inside free text.
3. Put the integration's middleware() before existing security middleware. Legacy separate wiring still works.
4. Replace YiiAfterResponse::register() with an application-owned after-send handler. Under PHP-FPM,
   flush only after successfully finishing the response. In workers, flush between jobs and on graceful exit.
5. Monitor FlushResult and getStats(). There is still one HTTP attempt, with no background sender or retry.

track() reads Builder's private eventDispatcher property because MCP SDK has no public getter.
It installs through the public setter. The compatibility test covers this dependency on Builder internals;
re-run integration tests before upgrading MCP SDK. Setup errors are explicit, so applications can choose
whether to disable optional telemetry. Never replace the dispatcher after track().

The tested MCP version is 0.7.1. Version 0.7.0 matches the earlier CRM revision but has an unrelated
client SSE transport vulnerability fixed in 0.7.1:
[GHSA-7m52-jw36-44r3](https://github.com/modelcontextprotocol/php-sdk/security/advisories/GHSA-7m52-jw36-44r3).
The SDK does not update application dependencies automatically.

Replace examples/yii2-config.php and examples/mcp-studio.php with the
[Streamable HTTP](examples/streamable-http.php), [MCP](examples/mcp-server.php), [basic](examples/basic.php), [PHP-FPM](examples/php-fpm.php),
or [worker](examples/worker.php) examples. Resolve environment variables in application configuration.

Tests use the package's own Composer autoloader; MCPSTAT_SDK_TEST_AUTOLOAD is no longer used.
The isolated HTTP check needs only MCPSTAT_SDK_TEST_FPM and the package's installed dependencies.
