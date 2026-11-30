# Changelog

## 0.4.0 — Unreleased

One package now combines a framework-independent telemetry core and optional MCP instrumentation.
The Client, Config, CallObservation, FlushResult, validation, buffering, and transport APIs retain
existing parameter names. The Metrix payload remains schema_version 2.
PHP 8.1+, ext-curl, and ext-mbstring remain required; there are no third-party PHP runtime requirements.

### Added

- McpStat::track() attaches observation to the official MCP Builder before build(), preserves the
  application's existing dispatcher, and prevents duplicate registration with identical settings.
  Conflicting registration fails explicitly without replacing the current dispatcher.
- The MCP dispatcher and GET/DELETE middleware remain in the same package. Integration tests use
  mcp/sdk 0.7.1. Core-only applications do not need to install MCP or PSR dependencies.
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

### Migration from 0.3

1. Keep Client and Config setup. Replace manual dispatcher wiring with McpStat::track(), or keep
   using McpStatEventDispatcher directly. Existing MCP class names and constructor arguments remain;
   capture_arguments is an additional optional final argument.
2. Pass metadata and your existing result_counter to track(). The SDK hashes the session ID;
   applications still supply an opaque authenticated mcp_user_id. Enable argument capture only
   after checking the data policy; masking field names cannot find every secret inside free text.
3. Keep McpStatHttpMiddleware before the existing security middleware, with the same Client and metadata.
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
[MCP](examples/mcp-server.php), [basic](examples/basic.php), [PHP-FPM](examples/php-fpm.php),
or [worker](examples/worker.php) examples. Resolve environment variables in application configuration.

Tests use the package's own Composer autoloader; MCPSTAT_SDK_TEST_AUTOLOAD is no longer used.
The isolated HTTP check needs only MCPSTAT_SDK_TEST_FPM and the package's installed dependencies.
