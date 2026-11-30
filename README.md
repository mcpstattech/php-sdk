# MCPStat PHP SDK

Сбор телеметрии вызовов MCP, входящих параметров и количества результатов; отправка в **Metrix** после ответа клиенту.
Composer-пакет `mcpstat/php-sdk` не зависит от файлов приложения или приёмника Metrix.
Исходный код: [mcpstattech/php-sdk](https://github.com/mcpstattech/php-sdk).
Текущая реализация для планируемой версии 0.3 наблюдает синхронные `tools/call` и отдельно
HTTP GET/DELETE в Yii2/PHP-FPM. Отдельного отправителя и дисковой очереди нет.

## Подключение пакета

До регистрации в Packagist используйте Composer VCS repository в приложении-потребителе:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/mcpstattech/php-sdk"
        }
    ],
    "require": {
        "mcpstat/php-sdk": "dev-main"
    }
}
```

Для локальной разработки можно использовать соседний к приложению каталог `mcpstat-sdk/php-sdk`
через path repository. Путь относителен `composer.json` потребителя:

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

После регистрации пакета в Packagist и выпуска тега `v0.3.0` установка будет выполняться командой:

```sh
composer require mcpstat/php-sdk:^0.3
```

Установка через Packagist станет доступна после регистрации и выпуска тега.
Пакет не устанавливает себя в приложение автоматически.
При смене источника установки namespace `McpStat` и интерфейс пакета сохраняются.

## Требования

Требуются PHP 8.1+, ext-curl и ext-mbstring. Ядро не требует сторонних PHP-пакетов.
Адаптеры используют уже установленные в приложении `mcp/sdk`, PSR-14 и Yii2.
Адаптер MCP проверен на ревизии `mcp/sdk`
`a6f415578fa789783d010274d11c922e97659a8a`, содержащей
`Mcp\Event\RequestEvent`, `ResponseEvent`, `ErrorEvent` и `Builder::setEventDispatcher()`.
Наличие только `ReferenceHandlerInterface` в старой версии недостаточно; SDK не подменяет vendor-код.
Версию `mcp/sdk` следует закреплять lock-файлом приложения и проверять интеграционными тестами при обновлении.

## Подключение к MCP-серверу на Yii2/PHP-FPM

1. Скопируйте [`examples/yii2-config.php`](examples/yii2-config.php) в отслеживаемый
   `config/mcpstat.php` приложения, доступный как `@app/config/mcpstat.php`.
2. Передайте PHP-FPM переменную `MCPSTAT_COUNTER_KEY`.
   Необязательны `MCPSTAT_ENDPOINT`, `MCPSTAT_ENVIRONMENT`, `MCPSTAT_SERVER_VERSION`.
3. В месте настройки `Mcp\Server\Builder` сохраните существующие обработчики,
   middleware безопасности и регистрацию всех инструментов.
4. После добавления инструментов, перед `$builder->build()`, подключите:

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

Полный пример с безопасной обработкой неправильной конфигурации и локальной диагностикой —
[`examples/mcp-studio.php`](examples/mcp-studio.php). `Config` проверяет настройки и может выбросить
исключение при инициализации: пример отключает телеметрию в этом случае, сохраняя работу MCP.
Для локального HTTP-адреса явно задайте `allow_http => true`; по умолчанию разрешён только HTTPS.

Если приложение уже использует PSR-14 dispatcher, передайте его вторым аргументом
`new McpStatEventDispatcher($client, $existingDispatcher)`. Его события и исключения сохраняют
прежнее поведение. Не вызывайте `setEventDispatcher()` повторно после подключения SDK.

Один `Client` обслуживает один HTTP-запрос, ключ счётчика. Повторная регистрация
того же Client на Response ничего не добавляет; другой Client на том же Response — ошибка настройки.
Глобальные статические Client и перенос буфера между запросами не используются.

## Что наблюдается

Адаптер использует штатные события MCP, не меняет инструменты, аргументы, ответы и проверки доступа приложения.
Имя и версия клиента берутся из MCP session, если значения проходят контракт Metrix;
версия протокола берётся из session или явно переданных метаданных запроса.
Неправильные optional-значения из session пропускаются.
`session_id` — SHA-256 идентификатора MCP session; исходный идентификатор не отправляется.
Стабильный `mcp_user_id` приложение передаёт после авторизации третьим аргументом `metadata`
в `McpStatEventDispatcher`. Используйте непрозрачный ID или HMAC от ID учётной записи с постоянным
серверным секретом. Токен доступа, IP, email, имя и ID чата не подходят для этого поля.
Различные сессии одного ID означают одного пользователя в пределах сервера.
Отсутствующий ID означает неизвестного пользователя, а не нового уникального человека.
Наблюдает также неизвестные инструменты и ошибки входной JSON Schema, дошедшие до `CallToolRequest`.
Отказы HTTP-авторизации до запуска MCP, ошибки разбора JSON и завершение приостановленных Fiber
(sampling/elicitation) в первой версии не покрываются. Для stdio/длительных workers адаптер не заявлен.

| Ответ | outcome | Дополнение |
|---|---|---|
| `CallToolResult`, `isError=false` | `success` | длительность |
| `CallToolResult`, `isError=true` | `error` | `error_category=tool_error` |
| JSON-RPC Error | `error` | `error_category=jsonrpc_error`, числовой код |
| Неподдерживаемый тип результата | `unknown` | `outcome_reason=other`, без длительности |

Пакетный инструмент — один MCP-вызов. `success` не означает успешность каждого элемента бизнес-пакета.
Буфер содержит JSON разрешённых полей, включая входящие параметры после маскирования.
Объекты `Request`, `Response`, `Throwable`, содержимое результатов, заголовки и тексты ошибок не экспортируются.

## Входящие параметры и количество результатов

SDK 0.3 автоматически передаёт `input_arguments`: JSON-объект в строке до 16 КиБ.
Поля с именами, содержащими password, passwd, secret, token, authorization, cookie, api_key,
private_key или credential (без учёта регистра, включая apiKey), заменяются на `[REDACTED]`
на любой глубине. Metrix повторяет маскирование для сторонних отправителей.
Текст поискового запроса сохраняется: маскирование по имени поля не распознаёт секреты внутри
произвольного текста. Отправитель отвечает за допустимость содержимого параметров.
Слишком большие, глубоко вложенные или несериализуемые параметры пропускаются целиком;
событие вызова продолжает собираться. Исходные аргументы инструмента не изменяются.

Для успешного `CallToolResult` отправляются:

- `content_count` — количество блоков MCP `content`;
- `result_count` — количество записей в явном JSON-списке: в `structuredContent` либо в единственном
  текстовом блоке, если structuredContent отсутствует. Полностью пустой ответ без structuredContent — 0.

Например, `content=[{text: "[]"}]` даёт content_count=1 и result_count=0.
Произвольный текст, JSON-объект или несколько блоков не определяют число найденных записей:
поле result_count отсутствует. Ошибки и неизвестный исход не получают счётчики успешной выдачи.
Объект `{}` не считается пустым списком. Пагинация считает записи текущего ответа, а не total.

Для предметной обёртки вроде `{"items":[...]}` передайте счётчик четвёртым аргументом dispatcher:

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

Существующий dispatcher при необходимости остаётся вторым аргументом. Счётчик возвращает
неотрицательное целое или null; его ошибка не теряет событие и не меняет ответ инструмента.
В ручном наблюдении используйте `$client->startToolCall('search', ['input_arguments' => '{"query":"Yii2"}'])`
и `$call->success(result_count: 0, content_count: 1)`. Ручной отправитель маскирует параметры до передачи SDK.
Ноль и отсутствие счётчика сохраняются раздельно, включая старые события.

## GET и DELETE

Подключите `McpStatHttpMiddleware($client, $metadata)` первым элементом существующего middleware-стека
`StreamableHttpTransport`, сохранив middleware безопасности. Используйте тот же `Client`, что и dispatcher.
Он наблюдает только GET/DELETE, возвращает исходный PSR-7 ответ и не подавляет исключения транспорта.
Экспортируются `event_type=http_request`, `http_method`, `http_status_code`, `outcome`, `duration_ms`,
хеш ID сессии и явно переданные метаданные пользователя. Ошибка HTTP — статус 400–599;
исключение без ответа — `unknown` без длительности и статуса. Измеряется время до получения PSR-7 ответа,
а не полная жизнь SSE-потока. Клиент без надёжной связи с handshake остаётся неизвестным.
POST наблюдается dispatcher как вызов инструмента, второго HTTP-события для него нет.

Для версий `mcp/sdk`, не сохраняющих `protocol_version`, передайте dispatcher метаданные текущего
HTTP-запроса: `mcp_protocol_version` из `Mcp-Protocol-Version`; без заголовка транспорт использует
`2025-03-26`. Невалидное значение пропускайте через `EventValidator::validString()`.
Эти значения не должны приходить из аргументов инструмента. Пример подключения:

```php
$metadata = [
    'mcp_protocol_version' => $protocol_version,
    'mcp_user_id' => $opaque_authenticated_user_id,
];
$builder->setEventDispatcher(new McpStatEventDispatcher($client, metadata: $metadata));
$middleware = [new McpStatHttpMiddleware($client, $metadata), ...$existing_security_middleware];
```

Приёмник Metrix должен поддерживать `schema_version = 2`, входящие параметры, счётчики результатов
и события `http_request`. Перед подключением SDK администратор приёмника должен обновить Metrix
и применить его миграции штатным процессом развёртывания. Старые события остаются `tool_call`.
Прежний приёмник отклоняет новые поля; SDK сам не обновляет приёмник и не применяет миграции.

## Ручное наблюдение

```php
$call = $client->startToolCall('search', [
    'transport' => 'streamable_http',
]);

// Работа инструмента выполняется приложением.
$call->success();
// Или $call->error(ErrorCategory::TOOL_ERROR);
// Или $call->unknown(OutcomeReason::CANCELLED);
```

UUID v4 создаётся при начале наблюдения, UTC-время — с миллисекундами, длительность — через `hrtime()`.
Повторное завершение того же наблюдения ничего не делает. `unknown` не содержит `duration_ms`.
`Client::record(array $event)` доступен для готового события `schema_version = 2` без полей envelope.
На ручные метаданные действует тот же строгий список полей, что у Metrix.

## После ответа

`YiiAfterResponse` регистрирует один обработчик `Response::EVENT_AFTER_SEND`. При непустом буфере
он устанавливает `ignore_user_abort(true)`, проверяет PHP-FPM, вызывает `fastcgi_finish_request()`
и только после успешного завершения FastCGI выполняет `flush()`.
SDK не вызывает повторный `Response::send()`, ничего не выводит и не выпускает исключения
из этого обработчика, включая ошибки callback диагностики. Если FastCGI недоступен, события
отбрасываются с причиной `after_response_unavailable`; синхронной запасной отправки нет.

PHP-FPM worker занят до завершения отправки. По умолчанию HTTP connect timeout — 200 мс,
общий cURL timeout — 5 000 мс, одна попытка; оба значения можно уменьшить.
Metrix подтверждает пакет только после записи Redis AOF на диск: ожидание `WAITAOF` занимает
до 2 000 мс. Таймаут SDK оставляет запас на подключение, обработку пакета и передачу ответа.
Если интеграция явно задаёт прежний `timeout_ms => 1000`, удалите эту настройку или увеличьте её
до 5 000 мс; максимальное допустимое значение — 5 000 мс.
Это лимит HTTP-операции, не гарантия реального времени исполнения ОС и произвольного callback диагностики.
Диагностический callback должен выполнять только быструю локальную запись.

## Буфер и сбои

По умолчанию максимум 100 событий и 256 KiB сериализованного пакета вместе с envelope.
Можно задать `max_events` до 500 и `max_buffer_bytes` до 1 MiB.
Лимит проверяется до добавления новой записи. При переполнении отбрасывается новое событие.
Некорректные метаданные и повторный UUID в текущем буфере отбрасываются отдельно,
не отравляя остальной пакет.

`flush(): FlushResult` очищает извлечённый буфер **до** сети. Повторный вызов не повторяет пакет;
рекурсивный вызов возвращает `reentrant_flush`. Весь HTTP-пакет отправляется один раз.

| Результат Metrix | reason | Поведение |
|---|---|---|
| 202 + корректные batch_id и accepted | `accepted` | считаем принятыми |
| 202 с некорректным подтверждением | `invalid_acknowledgement` | считаем потерянными/неподтверждёнными |
| 401 / 403 | `unauthorized` / `forbidden` | отбрасываем, исправить ключ/доступ |
| 429 | `rate_limited` | отбрасываем; Retry-After не ждём |
| 5xx | `unavailable` | отбрасываем |
| 3xx | `redirect_rejected` | переходы запрещены, ключ не пересылается |
| Остальные HTTP-коды | `rejected` | отбрасываем |
| Сеть/таймаут/TLS | `network_error` | отбрасываем, при этом сервер мог принять пакет |
| Ответ более 16 KiB | `response_too_large` | прекращаем чтение и отбрасываем |

`getStats()` возвращает количество и размер ожидающих событий, число принятых и счётчики потерь
по фиксированным причинам. `FlushResult` содержит `accepted`, `dropped`, `reason`.
`dropped` означает отсутствие подтверждения, не доказанное отсутствие события в Metrix.
Автоматических повторов, сна по Retry-After, хранения на диске и восстановления после сбоя процесса нет.
Незавершённые наблюдения при завершении процесса теряются; SDK не придумывает их исход.
При длительной недоступности Metrix каждый запрос может занять дополнительный worker до HTTP-таймаута.
Телеметрию можно отключить, не подключая адаптеры; автоматического общего circuit breaker пока нет.

## Проверки

Команды выполняются из корня репозитория `php-sdk`:

```sh
composer validate --strict
composer install
composer test
composer lint
```

Проверка стиля использует существующую конфигурацию `.php-cs-fixer.dist.php`.
Если PHP CS Fixer 3 установлен отдельно:

```sh
php-cs-fixer fix --dry-run --diff --sequential
```

Для проверки адаптеров используйте автозагрузчик приложения с установленными Yii2 и нужной ревизией MCP SDK:

```sh
MCPSTAT_SDK_TEST_AUTOLOAD=/absolute/path/to/application/vendor/autoload.php composer test
```

Без optional dependencies тесты адаптеров явно пропускаются. Тесты ядра выполняются всегда.
Контракт проверяется также валидатором Metrix, если его autoloader доступен test runner.

Изолированная проверка настоящего PHP-FPM и локального имитатора Metrix:

```sh
MCPSTAT_SDK_TEST_AUTOLOAD=/absolute/path/to/application/vendor/autoload.php \
MCPSTAT_SDK_TEST_FPM=/absolute/path/to/php-fpm \
python3 tests/transport_http.py
```

Проверяются ответ клиенту до доставки, TLS, отсутствие redirect/retry, таймаут, лимит ответа,
HTTP-ошибки и подтверждение 202, включая задержку дольше двух секунд при стандартном таймауте SDK.
Рабочее приложение, базы и настоящий Metrix не используются.

## CI и подготовка репозитория

Workflow [`.github/workflows/ci.yml`](.github/workflows/ci.yml) находится в корне репозитория `php-sdk`.

GitHub Actions выполняет проверки при push, pull request и ручном запуске:

- PHP 8.1–8.5: проверка `composer.json`, установка тестовых зависимостей, `composer lint` и `composer test`.
- PHP 8.1: проверка PSR-12 и правил проекта через PHP CS Fixer 3 без изменения файлов.

Тесты запускаются без необязательных зависимостей; пропуски тестов адаптеров выводятся в журнал.
CI не проверяет интеграцию с Yii2, MCP SDK и настоящим PHP-FPM: для них используйте команды выше.
Workflow не публикует пакет, не создаёт теги и не требует секретов приложения.
Синтаксис workflow описан в [документации GitHub Actions](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax).

Пакет распространяется по [лицензии MIT](LICENSE); в `composer.json` указано `license: MIT`.
CI проверяет метаданные Composer с `--strict`. Регистрация Packagist и выпуск тега выполняются отдельно.

SDK отправляет `schema_version = 2`; счётчик определяется ключом. В конфигурации и пакете нет
`server_id` или `counter_id`. Пример конфигурации временно принимает прежнюю переменную
`MCPSTAT_PROJECT_KEY` как запасной источник ключа. Старые SDK v1 поддерживаются приёмником:
переданный ими server_id должен совпадать с Counter.server_id.
