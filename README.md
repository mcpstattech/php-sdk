# MCPStat PHP SDK

PHP SDK for MCPStat telemetry: independent core and optional MCP integration in one package, without Yii.

This checkout prepares **0.5.0 (unreleased)**. See [migration notes](CHANGELOG.md) for removed integrations.

## Installation

```sh
composer require mcpstat/php-sdk
```

Requires PHP 8.1+, ext-curl, and ext-mbstring.
The package is available on [Packagist](https://packagist.org/packages/mcpstat/php-sdk).

Examples: [basic observation](examples/basic.php), [PHP-FPM](examples/php-fpm.php),
[CLI/worker](examples/worker.php), and [automatic MCP observation](examples/mcp-server.php).
For Streamable HTTP, use [StreamableHttpIntegration](examples/streamable-http.php):
connect the Builder, install its middleware, then flush after the response.
`McpStat::track()` remains available for lower-level or stdio integration.
MCP integration uses an application-installed `mcp/sdk` (tested: 0.7.1 and 0.10.0).
MCP 2026-07-28 requires `mcp/sdk` 0.10.0 and PHP 8.2+; the standalone core still supports PHP 8.1.
Argument capture is opt-in. The application owns delivery timing through `flush()`.

## Documentation

- [English documentation](docs/en/README.md): integration, collected data, delivery, limits, and testing.
- [Russian documentation](docs/ru/README.md): integration, collected data, delivery, limits, and testing.

## License

[MIT](LICENSE).
