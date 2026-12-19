# Elastic Audit — Agent Guide

Guidance for AI coding agents integrating Elastic Audit into a **consuming Laravel application**. This file ships
inside the Composer distribution, so it is readable without any extra tooling at
`vendor/tsitsishvili/elastic-audit/AGENTS.md`, or at `vendor/tsitsishvili/audit-core/AGENTS.md` when the application
installs the split packages (`tsitsishvili/audit-database` or `tsitsishvili/audit-elasticsearch`).

If the application uses [Laravel Boost](https://laravel.com/docs/boost), the same guidance is delivered automatically —
see [With Laravel Boost](https://github.com/tsitsishvili/elastic-audit/blob/main/README.md#with-laravel-boost). This
file is the equivalent for applications that do not use Boost.

## What this package does

Elastic Audit records third-party HTTP traffic and actor/model activity in Elasticsearch or a database. It has two
independent audit subsystems, each with its own storage driver, plus optional application performance metrics that
need Elasticsearch:

| Subsystem       | Entry points                                   | Config                             | Storage                                 |
| --------------- | ---------------------------------------------- | ---------------------------------- | --------------------------------------- |
| Audit/HTTP logs | `HttpLog` facade, HTTP middleware              | `config/http_logs.php`             | `driver`: `elasticsearch` or `database` |
| Activity logs   | `ActivityLog` facade, `ActivityLoggable` trait | `config/activity_logs.php`         | `driver`: `elasticsearch` or `database` |
| Metrics         | Automatic transactions, spans, and profiles    | `config/elastic_audit_metrics.php` | Elasticsearch only                      |

The Elasticsearch driver uses the connection in `config/log_elasticsearch.php`; the database driver uses the connection
and table names in `config/audit_database.php`. `tsitsishvili/elastic-audit` contains both drivers;
`tsitsishvili/audit-elasticsearch` and `tsitsishvili/audit-database` contain one each, on top of
`tsitsishvili/audit-core`. Enable only the subsystem the task needs.

## Rules

- Set the package up with `php artisan elastic-audit:install` (`--all` or feature flags such as `--http`, with
  `--no-interaction`, plus `--http-driver=` / `--activity-driver=` when both drivers are installed) instead of
  publishing, migrating and creating indexes by hand.
- Read `config/app.php`, `config/http_logs.php`, `config/activity_logs.php`, `config/elastic_audit_metrics.php`,
  `config/log_elasticsearch.php`, and `config/audit_database.php` (the ones that exist) before changing an integration.
  **Never edit files under `vendor/`.**
- Check `http_logs.driver` and `activity_logs.driver` (`HTTP_LOGS_DRIVER`, `ACTIVITY_LOGS_DRIVER`, both `elasticsearch`
  by default) before touching storage. When choosing: use Elasticsearch for high volume and whenever metrics, profiles
  or the trace page are wanted; use the database driver when the application has no Elasticsearch cluster and a moderate
  volume, with `AUDIT_DB_CONNECTION` naming a dedicated connection so audit writes never share the application's
  transactions or load. **Never change the driver of a subsystem that already holds logs unless asked:** records are
  not moved between stores. Activity logs are on by default, so a database-only install sets
  `ACTIVITY_LOGS_DRIVER=database` or `ACTIVITY_LOGS_ENABLED=false`.
- On the database driver, publish the migrations once (`--tag=elastic-audit-database`) and run `php artisan migrate`;
  publishing them again adds duplicate migration files. **Schedule `http-logs:prune` and `activity-logs:prune` daily on
  the database driver:** a database has no lifecycle policy, so nothing else deletes expired rows.
- **Metrics, profiles and the trace page need the Elasticsearch package** (`tsitsishvili/elastic-audit` or
  `tsitsishvili/audit-elasticsearch`), whichever driver the logs use. A database-only install has none of them; find
  related rows there with the `request_id` and `trace_id` filters.
- Use `HttpLog::make(...)` instead of Laravel's `Http` facade when an outgoing provider request must be audited. It
  returns an `Illuminate\Http\Client\PendingRequest`, so fluent configuration and single-request verbs stay available.
  Do not use Laravel `pool()` / `batch()` for audited calls: they create separate pending requests without the package
  middleware. Hooks that mutate a request after the logger snapshots it can also make the stored request differ from
  what is sent.
- Pass real backed enum cases implementing `ProviderContract`, `EventTypeContract`, and `EntityTypeContract` to the HTTP
  logging APIs. Inspect the classes registered under `http_logs.enums` and **never invent enum cases**.
- For incoming callbacks, use `IncomingHttpLogMiddleware` and set the `third_party_*` request attributes from trusted
  server-side code. **Never derive provider, event, or entity types from user-controlled request input** — doing so lets
  a caller spoof audit metadata.
- Use `ActivityLog::record(...)` for explicit domain events and `ActivityLoggable` for automatic Eloquent lifecycle
  events. Activity actor and entity types are free-form strings; if the app models them as enums, pass `->value`.
- Set a stable, unique `APP_NAME` in every application writing to shared aliases. Both subsystems snapshot indexed
  `service.*` and `execution.*` fields before queue dispatch. Do not replace them with activity metadata, which is not
  indexed.
- `ActivityLoggable` records `$hidden` and encrypted-cast attributes as `[REDACTED]`, and records the stored row on
  `deleted` / `force_deleted`. Do not list a secret attribute in `$activityLogOnly`: that opts it back in.
- Raw SQL and query-builder writes bypass `ActivityLoggable`. Call `ActivityLog::record(...)` explicitly with meaningful
  changes after those writes; do not infer an audit trail from `DB::listen()` SQL text.
- HTTP `userId` and activity `actorId` accept integers, strings, UUIDs, or null. The package stores non-null ids as
  strings; preserve the application's real identifier instead of coercing UUIDs or string ids to integers.
- Logging dispatches queued jobs. Keep a worker running for the configured queues, and use `Bus::fake()` when asserting
  dispatch in tests — unit tests must not require a live Elasticsearch cluster or audit database. The jobs are
  encrypted, so dispatching processes and workers must share `APP_KEY`.
- Metrics are disabled by default. When enabled they automatically observe HTTP, completed queries, queue publish/run,
  commands, scheduled tasks, Redis, cache, mail, and notifications as transactions/spans. Sampled PHP profiles require
  `ext-excimer` (recommended) or modern `ext-xhprof` and use a separate profiles index. Keep both configured queues
  running and tune transaction, span, and profile sampling for production load.
- Preserve W3C `traceparent`/`tracestate` propagation for inbound HTTP, Laravel HTTP client calls, and queue payloads.
  Trace state must remain Fiber/coroutine-local in long-running runtimes. Do not turn sampled call frames into timing
  spans; profiles are separate artifacts linked through `transaction.profile_id`.
- Metric documents must never contain SQL bindings, HTTP bodies/headers/query strings, URL credentials, audit IDs, or
  error messages. Normalize inline SQL literals and dynamic endpoint identifiers before indexing. Do not instrument
  Elastic Audit's own capture/indexing code; metrics describe the consuming application.
- Complete capture or terminal indexing failures emit the sanitized `AuditOperationFailed` Laravel event. Listen to it
  for metrics or alerting; it intentionally contains no raw exception, headers, payloads, changes, or metadata.
- Review redaction before capturing new headers, fields, or metadata. Treat every `redaction.allow` entry as a security
  exception, because allowed values are stored in clear text.
- Payment provider bodies are not stored unless `HTTP_LOGS_PAYMENT_BODY_MODE=preview`; treat that like a
  `redaction.allow` entry.
- Bodies that do not decode to JSON or form key/value data (XML/SOAP, plain text) are stored as headers plus a keyed
  raw-body hash. Treat `HTTP_LOGS_UNDECODABLE_BODY_MODE=preview` like a `redaction.allow` entry: it stores those bodies in clear
  text, so opt in only when the provider's payloads are known to be secret-free. Bodies over
  `body_capture_max_bytes` (default 1 MB) are captured headers-only.
- Default document retention comes from each subsystem's `retention_days` (both 360) / `retain_forever` config. Pass
  `retentionDays` for a finite override or `retainForever: true` for a permanent individual event; never pass both.
  Permanent documents have a null `retention_days` and are ignored by prune commands. On Elasticsearch, ILM
  independently deletes whole indexes, so permanent storage also requires
  `log_elasticsearch.lifecycle.delete_enabled=false` and an updated policy. Finite values must be `1`–`32767`.
- The optional MCP server (`laravel/mcp`, `ELASTIC_AUDIT_MCP_ENABLED`) is read-only and gated by
  `ElasticAuditMcp::auth(fn (Request $request, string $source): bool)`, which is separate from `Dashboard::auth`. Without
  a callback only the `local` environment is allowed. Never reuse dashboard access for it, never add write tools, and
  never enable `include_http_bodies` without being asked. Its tools work with every driver; `explain_trace` includes
  spans only when metrics are on. Its route logs people in through `AuthenticateMcp` (`ELASTIC_AUDIT_MCP_GUARD`, else
  the app's `api` guard, else `sanctum`); keep an auth middleware on it, and name only guards that `config/auth.php`
  defines. See [MCP.md](https://github.com/tsitsishvili/elastic-audit/blob/main/MCP.md).
- After infrastructure or config changes, run `php artisan elastic-audit:health`. It checks the configured driver of
  each subsystem: the Elasticsearch connection, aliases and mappings, or the database connection, tables and columns.
  Add `--json` for deployment automation. Use `--all` only when aliases or tables for disabled subsystems have also
  been provisioned and should be checked. On Elasticsearch, install the lifecycle policy before creating indexes on a
  fresh environment.

## Log an outgoing provider request

```php
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;

$response = HttpLog::make(
    provider: Provider::Delivery,
    eventType: EventType::DeliveryOrderCreate,
    context: HttpLogContext::forEntity(
        entityType: EntityType::Order,
        entityId: (string) $order->getKey(),
        externalId: $order->provider_id,
        userId: auth()->id(),
    ),
)
    ->timeout(10)
    ->withToken(config('services.delivery.token'))
    ->post($url, $payload);
```

Keep the provider call's existing exception and response handling. Logging queues a sanitized event and preserves the
original request behavior.

## Log an incoming callback

```php
use Tsitsishvili\ElasticAudit\Http\Middleware\IncomingHttpLogMiddleware;

Route::post('/callbacks/delivery', DeliveryCallbackController::class)
    ->middleware(IncomingHttpLogMiddleware::class);

// Inside trusted application code — never from route params, query strings, headers, or the body:
$request->attributes->set('third_party_provider', Provider::Delivery->value);
$request->attributes->set('third_party_event_type', EventType::DeliveryStatusCallback->value);
$request->attributes->set('third_party_entity_type', EntityType::Order->value);
$request->attributes->set('third_party_entity_id', (string) $order->getKey());
$request->attributes->set('third_party_user_id', auth()->id());
```

The middleware skips capture when registered enum classes or matching values cannot be resolved. Successful callbacks
are queued from the middleware's `terminate()` phase after the response is sent; exception paths are captured inline so
their failure details are preserved. Use `HttpLog::logIncoming()` only when middleware cannot represent the flow, and
pass the real response and exception so status and failure data stay accurate.

## Record activity

```php
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\Facades\ActivityLog;

ActivityLog::record(
    action: 'order.status_updated',
    context: ActivityLogContext::forActor(
        actorType: 'user',
        actorId: auth()->id(),
        entityType: 'order',
        entityId: (string) $order->getKey(),
    ),
    changes: ['status' => ['old' => $oldStatus, 'new' => $order->status]],
    metadata: ['source' => 'checkout'],
);
```

Apply `ActivityLoggable` to an Eloquent model only when automatic `created`, `updated`, `deleted`, `restored`, and
`force_deleted` events are wanted. Use `$activityLogOnly` / `$activityLogExcept` to avoid noisy or sensitive attribute
diffs, and override `activityActor()`, `activityEntityId()`, or `activityMetadata()` only when the defaults do not fit
the domain. Activity jobs dispatch after the surrounding database transaction commits, so rolled-back model changes do
not produce audit records.

## Set up a fresh environment

With the Elasticsearch driver:

```bash
php artisan vendor:publish --tag=elastic-audit   # config + enum stubs
php artisan elastic-audit:lifecycle-policy       # install first
php artisan http-logs:create-index               # only if HTTP logs are enabled
php artisan activity-logs:create-index           # only if activity logs are enabled
php artisan elastic-audit:metrics:create-index   # only if metrics are enabled
php artisan elastic-audit:profiles:create-index  # only if profiles are enabled
php artisan elastic-audit:health
```

With the database driver (`HTTP_LOGS_DRIVER=database`, `ACTIVITY_LOGS_DRIVER=database`):

```bash
php artisan vendor:publish --tag=elastic-audit            # config + enum stubs
php artisan vendor:publish --tag=elastic-audit-database   # config/audit_database.php + migrations, once
php artisan migrate
php artisan elastic-audit:health
```

Then schedule the prune commands daily in the application:

```php
Schedule::command('http-logs:prune')->daily();
Schedule::command('activity-logs:prune')->daily();
```

Capture dispatches jobs rather than writing synchronously, so keep a worker running for `HTTP_LOGS_QUEUE`,
`ACTIVITY_LOGS_QUEUE`, `ELASTIC_AUDIT_METRICS_QUEUE`, and `ELASTIC_AUDIT_PROFILES_QUEUE` when the respective subsystems
are enabled. Configure dashboard authorization with `Dashboard::auth(...)` before exposing any dashboard outside
`local`.

## Verify changes

- Assert that disabled configurations are no-ops.
- Use `Bus::fake()` and assert `LogHttpRequestJob`, `LogActivityJob`, `LogMetricBatchJob`, or `LogProfileJob` dispatch
  instead of requiring Elasticsearch or an audit database.
- Use Laravel HTTP fakes for provider responses while exercising the audited `PendingRequest`.
- Test callback attribute mapping, especially invalid or absent enum values. Direct middleware unit tests must invoke
  `terminate()` for successful callbacks; full Laravel HTTP tests do this through the kernel.
- Test new redaction rules with representative camelCase, kebab-case, and snake_case keys.
- Run `php artisan elastic-audit:health` only where the configured store (the logs cluster or the audit database) is
  reachable. Add `--all` only when provisioned aliases or tables for disabled subsystems should also be checked.

## Deeper reference

These guides live in the main repository:

- [Audit Logs Guide](https://github.com/tsitsishvili/elastic-audit/blob/main/AUDIT_LOGS.md) — configuration
  reference, database storage, redaction, sampling, dashboards, troubleshooting.
- [Activity Logs Guide](https://github.com/tsitsishvili/elastic-audit/blob/main/ACTIVITY_LOGS.md) — activity config,
  manual logging, the `ActivityLoggable` trait, dashboard.
- [README](https://github.com/tsitsishvili/elastic-audit/blob/main/README.md) — storage drivers, quick start and
  requirements.
