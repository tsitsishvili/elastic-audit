# Activity Logs

[Back to Elastic Audit](README.md) · [Audit Logs](AUDIT_LOGS.md)

This guide is independent from the [Audit Logs](AUDIT_LOGS.md) subsystem and can be enabled on its own, with its own
storage driver.

## Project Documents

- [Agent Guide](AGENTS.md)
- [Changelog](CHANGELOG.md)
- [Upgrade Guide](UPGRADE.md)
- [Contributing](https://github.com/tsitsishvili/elastic-audit/blob/main/CONTRIBUTING.md)
- [Coding Standards](https://github.com/tsitsishvili/elastic-audit/blob/main/CODING_STANDARDS.md)

## Table of Contents

- [Overview](#overview)
- [How It Works](#how-it-works)
- [Activity Configuration](#activity-configuration)
- [Create the Activity Index](#create-the-activity-index)
- [Manual Logging](#manual-logging)
- [Automatic Model Logging (the `ActivityLoggable` trait)](#automatic-model-logging-the-activityloggable-trait)
- [Actor Resolution](#actor-resolution)
- [Document Shape](#document-shape)
- [Activity Dashboard](#activity-dashboard)
- [Pruning Activity Logs](#pruning-activity-logs)
- [Guarantees](#guarantees)

## Overview

An independent subsystem for recording **what actors did or changed** — user actions and Eloquent model
changes — stored in a dedicated Elasticsearch index or database table. It is fully decoupled from the HTTP logger: the
two share only the service provider and, when both use it, the storage connection. Each has its own config, storage
driver, DTOs, job, commands, and dashboard, so activity logs can live in a database while HTTP logs stay in
Elasticsearch, or the other way round.

### How It Works

The capture → queue → store pipeline mirrors the HTTP logger:

```text
ActivityLogger::record() 
→ ActivityLogData (immutable DTO) 
→ LogActivityJob (queued)
→ ActivityLogStore (the activity_logs.driver)
→ Elasticsearch write alias, or the audit_activity_logs table
```

Capture never throws and is gated by `activity_logs.enabled`. Writes happen asynchronously on the configured queue.
Activity jobs wait for the active database transaction to commit; a rollback discards the queued audit event so the log
cannot claim that an uncommitted model change occurred. Application identity and execution origin are snapshotted into
the DTO before it is queued, so a worker in another application cannot relabel the event. The Elasticsearch document ID
is the raw `eventId` ULID, and the database driver keeps `event_id` unique.

### Activity Configuration

Published alongside the other configs under the `elastic-audit` tag (or alone with `elastic-audit-activity`):

```bash
php artisan vendor:publish --tag=elastic-audit
```

`config/activity_logs.php`:

```php
return [
    'enabled'           => env('ACTIVITY_LOGS_ENABLED', true),
    'queue'             => env('ACTIVITY_LOGS_QUEUE', 'default'),
    // 'elasticsearch' or 'database'
    'driver'            => env('ACTIVITY_LOGS_DRIVER', 'elasticsearch'),
    'job'               => [
        'tries'         => env('ACTIVITY_LOGS_JOB_TRIES', 3),
        'backoff'       => explode(',', (string) env('ACTIVITY_LOGS_JOB_BACKOFF', '10,30,120')),
        'timeout'       => env('ACTIVITY_LOGS_JOB_TIMEOUT', 30),
        'batch_timeout' => env('ACTIVITY_LOGS_BATCH_JOB_TIMEOUT', 60),
    ],
    'retention_days'    => env('ACTIVITY_LOGS_RETENTION_DAYS', 360),
    'retain_forever'    => env('ACTIVITY_LOGS_RETAIN_FOREVER', false),

    // null derives both names from log_elasticsearch.index_prefix
    'index_alias'       => null,
    'index_alias_write' => null,

    // Redaction applied to the 'changes' and 'metadata' maps before queueing.
    'redaction' => [
        'block' => [],
        'allow' => [],
    ],

    'dashboard' => [
        'enabled'    => env('ACTIVITY_LOGS_DASHBOARD_ENABLED', true),
        'prefix'     => env('ELASTIC_AUDIT_DASHBOARD_PREFIX', 'logger'),
        'path'       => env('ACTIVITY_LOGS_DASHBOARD_PATH', 'activity'),
        'middleware' => ['web'],
        'per_page'   => 25,
    ],
];
```

On the Elasticsearch driver it reuses the existing `log_elasticsearch.php` connection — activity logs are never written
to the product-search cluster. On the database driver it uses the `audit_database.connection` (`AUDIT_DB_CONNECTION`)
and the `audit_activity_logs` table; see [Database Storage](AUDIT_LOGS.md#database-storage) for its setup and how it
differs from Elasticsearch. Activity logs are on by default and default to `elasticsearch`, so an application with only
the database driver installed sets `ACTIVITY_LOGS_DRIVER=database` or `ACTIVITY_LOGS_ENABLED=false`.

Source identity uses Laravel's existing `config('app.name')` and `config('app.env')` values. Give every application
that writes to shared aliases a stable, unique `APP_NAME`.

The `changes` and `metadata` maps are redacted by key name before queueing, using the same rules as the HTTP logger
(so a model's `password` / `email` attribute diffs never reach Elasticsearch in clear text). Tune it with
`activity_logs.redaction.block` / `.allow` — same semantics as the
HTTP [Redaction Notes](AUDIT_LOGS.md#redaction-notes), but a
single flat list since activity events have no headers. Sensitive change fields retain their `{old, new}` structure
with both values redacted, and activity error messages receive the HTTP credential/URL sanitizer plus a 2048-byte cap.

Relevant environment variables:

| Variable                          | Default         | Purpose                                                                                           |
|-----------------------------------|-----------------|---------------------------------------------------------------------------------------------------|
| `ACTIVITY_LOGS_ENABLED`           | `true`          | Master on/off switch for capture                                                                  |
| `ACTIVITY_LOGS_DRIVER`            | `elasticsearch` | Storage driver: `elasticsearch` or `database`                                                     |
| `ACTIVITY_LOGS_QUEUE`             | `default`       | Queue the indexing job is dispatched to                                                           |
| `ACTIVITY_LOGS_JOB_TRIES`         | `3`             | Attempts for each queued activity log job                                                         |
| `ACTIVITY_LOGS_JOB_BACKOFF`       | `10,30,120`     | Comma-separated retry backoff seconds for activity log jobs                                       |
| `ACTIVITY_LOGS_JOB_TIMEOUT`       | `30`            | Timeout in seconds for single activity log jobs                                                   |
| `ACTIVITY_LOGS_BATCH_JOB_TIMEOUT` | `60`            | Timeout in seconds for activity bulk replay jobs                                                  |
| `ACTIVITY_LOGS_RETENTION_DAYS`    | `360`           | Default finite retention; must be an integer from `1` through `32767`                             |
| `ACTIVITY_LOGS_RETAIN_FOREVER`    | `false`         | Make permanent retention the default; finite context overrides remain available                   |
| `ACTIVITY_LOGS_DASHBOARD_ENABLED` | `true`          | Register the dashboard routes                                                                     |
| `ELASTIC_AUDIT_DASHBOARD_PREFIX`  | `logger`        | Shared URL prefix for both dashboards. Composes as `{prefix}/{path}`. Set to `''` for root paths. |
| `ACTIVITY_LOGS_DASHBOARD_PATH`    | `activity`      | This dashboard's subpath under the group prefix. Served at `/logger/activity`.                    |
| `APP_NAME`                        | `Laravel`       | Application identity indexed on HTTP and activity documents. Keep it stable and unique when aliases are shared. |
| `APP_ENV`                         | `local`         | Deployment environment indexed with the application identity.                                     |

### Create the Activity Index

This applies to the Elasticsearch driver. On the database driver, publish and run the migrations instead
(`php artisan vendor:publish --tag=elastic-audit-database`, then `php artisan migrate`). When activity logs use another
driver, `activity-logs:create-index` and `activity-logs:rollover` print that there is no Elasticsearch index and exit 0.

```bash
php artisan activity-logs:create-index
```

Creates the physical index with a `dynamic: strict` mapping and attaches the read/write aliases. A fresh setup starts
with `<prefix>_activity_logs-000001`; if an index exists without a write alias, the command advances to `-000002`,
`-000003`, and so on. When the write alias already exists, re-running the command uses Elasticsearch's rollover API
instead of manually moving the alias, preserving lifecycle progression for the previous generation.

The command also installs an index template for `<prefix>_activity_logs-*` so Elasticsearch-created rollover indexes
inherit the activity log mapping, lifecycle settings, replica settings, and read alias.

> **Upgrading an existing installation:** `actor.id` is now a `keyword` instead of a `long`. Elasticsearch cannot
> change that mapping in place. Run `php artisan activity-logs:create-index` before sending string or UUID actor ids;
> the command creates the next physical index with the new mapping and moves the write alias to it. Existing indices
> stay on the read alias. Reindex old documents only if external queries require one uniform field type across all
> index generations.

With the v3 default lifecycle config, create or update the shared ILM policy first:

```bash
php artisan elastic-audit:lifecycle-policy
php artisan activity-logs:create-index
```

### Manual Logging

Use the `ActivityLog` facade. Build an `ActivityLogContext` describing the actor and entity, then record an
action with an optional field-level diff and metadata.

```php
use Tsitsishvili\ElasticAudit\Facades\ActivityLog;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;

// User-driven change with a before/after diff
ActivityLog::record(
    action: 'order.status_updated',
    context: ActivityLogContext::forActor(
        actorType: 'user',
        actorId: $userId,
        entityType: 'order',
        entityId: (string) $order->id,
        requestId: $request->header('X-Request-ID'), // optional; auto-ULID if omitted
    ),
    changes: [
        'status' => ['old' => 'pending', 'new' => 'paid'],
        'amount' => ['old' => 100,       'new' => 95],
    ],
);

// System/cron action — no actor id, marked as failed
ActivityLog::record(
    action: 'invoice.auto_cancelled',
    context: ActivityLogContext::forActor(
        actorType: 'cron',
        actorId: null,
        entityType: 'invoice',
        entityId: (string) $invoice->id,
    ),
    metadata: ['reason' => 'payment_timeout'],
    success: false,
    errorClass: TimeoutException::class,
    errorMessage: 'Payment confirmation timed out',
);
```

`entityType` is a free string label for the entity being changed (e.g. `order`, `invoice`) — pass your own
enum's `->value` if you keep one. `actorType` is a free string — conventionally `user`, `system`, `cron`, or
`job`. `actorId` accepts `int|string|null`; the DTO preserves the supplied PHP value and the indexer stores every
non-null actor id as a keyword string. `retentionDays` defaults to `360` and can be overridden per call via
`ActivityLogContext::forActor(..., retentionDays: 90)`. Use
`ActivityLogContext::forActor(..., retainForever: true)` for a permanent individual event, or set
`ACTIVITY_LOGS_RETAIN_FOREVER=true` to make that the default. An explicit `retentionDays` overrides the permanent
default; passing both options on one context is invalid.

Raw SQL and query-builder writes do not emit Eloquent events. Record them explicitly after the write, preferably inside
the same database transaction so the queued audit event is released only after commit:

```php
use Illuminate\Support\Facades\DB;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\Facades\ActivityLog;

DB::transaction(function () use ($invoice, $oldStatus): void {
    DB::table('invoices')
        ->where('id', $invoice->id)
        ->update(['status' => 'cancelled']);

    ActivityLog::record(
        action: 'invoice.status_updated',
        context: ActivityLogContext::forActor(
            actorType: 'system',
            actorId: null,
            entityType: 'invoice',
            entityId: (string) $invoice->id,
            executionOrigin: ExecutionOrigin::manual('invoice.expiry'),
        ),
        changes: [
            'status' => ['old' => $oldStatus, 'new' => 'cancelled'],
        ],
    );
});
```

The explicit `ExecutionOrigin` is optional. Without it, the package automatically records the active HTTP route and
controller, queue job class, scheduled task, or Artisan command. It never captures a stack trace, filesystem path, raw
URL, or query string as execution metadata.

### Automatic Model Logging (the `ActivityLoggable` trait)

Add the trait to an Eloquent model to log `created` / `updated` / `deleted` automatically with a computed diff.
Models using Laravel's `SoftDeletes` also log `restored` and `force_deleted`:

```php
use Illuminate\Database\Eloquent\Model;
use Tsitsishvili\ElasticAudit\Traits\ActivityLoggable;

class Order extends Model
{
    use ActivityLoggable;

    // Optional — defaults to Str::snake(class_basename($model)), e.g. "order"
    protected string $activityEntityType = 'order';

    // Optional — fields excluded from the diff.
    // Defaults to ['created_at', 'updated_at', 'deleted_at'] when not defined.
    protected array $activityLogExcept = ['updated_at', 'created_at'];

    // Optional — if non-empty, only these fields appear in the diff.
    protected array $activityLogOnly = [];

    // Optional — override when actor resolution is not the authenticated user.
    protected function activityActor(): array
    {
        return ['job', 123];
    }

    // Optional — override when the audit entity id differs from the model key.
    protected function activityEntityId(): string
    {
        return (string) $this->uuid;
    }

    // Optional — extra contextual data attached to every auto-logged event.
    // Override to enrich events with arbitrary arrays (request IP, tenant,
    // tags, etc.). Receives the event name and computed diff; redacted by
    // key name like `changes` before queueing.
    protected function activityMetadata(string $event, array $changes): array
    {
        return [
            'ip'     => request()->ip(),
            'tenant' => $this->tenant_id,
            'tags'   => ['billing', 'auto'],
        ];
    }
}
```

| Eloquent event | Action logged            | `changes` content                                            |
|----------------|--------------------------|--------------------------------------------------------------|
| `created`      | `{entity}.created`       | `{field: {old: null, new: value}}` for all logged attributes |
| `updated`      | `{entity}.updated`       | `{field: {old, new}}` for dirty fields only                  |
| `deleted`      | `{entity}.deleted`       | `{field: {old: value, new: null}}` for the stored row        |
| `restored`     | `{entity}.restored`      | `{}` (SoftDeletes models only)                               |
| `forceDeleted` | `{entity}.force_deleted` | `{field: {old: value, new: null}}` (SoftDeletes models only) |

`$activityLogOnly` is applied first (whitelist), then `$activityLogExcept` (blacklist). The entity id defaults to
`(string) $model->getKey()` and can be overridden via `activityEntityId()`. `activityMetadata()` defaults to `[]` and
lands in the `metadata` map (stored but not indexed — see below), mirroring the `metadata:` argument of a manual
`ActivityLog::record()` call. Hook failures and malformed custom actor values are isolated so audit capture can never
prevent model persistence. A force delete emits only `{entity}.force_deleted`, not an additional deleted event.

`old` values are the raw stored ones (`getRawOriginal()`): no casts or accessors run, so a boolean cast shows the
stored `1`, a JSON cast shows the stored string, and a deletion leaves out edits that were never saved.

Attributes listed in the model's `$hidden` and attributes with an encrypted cast (`encrypted`, `encrypted:array`,
`AsEncryptedArrayObject`, `AsEncryptedCollection`, …) are recorded as `{old: "[REDACTED]", new: "[REDACTED]"}`: the
event shows that they changed, never their value. Listing such an attribute in `$activityLogOnly` opts it in; an
encrypted attribute is then logged as its stored ciphertext. Key-name redaction still applies afterwards.

### Actor Resolution

The trait resolves the current actor automatically:

1. `Auth::check()` is true → `actorType: "user"`, `actorId: Auth::id()`
2. Otherwise → `actorType: "system"`, `actorId: null`

For manual `ActivityLog::record()` calls you set the actor explicitly via the context.

If an activity is recorded while an HTTP request with a W3C `traceparent` header is active, the trait stores
`trace.id`, `trace.span_id`, and `trace.traceparent` automatically. Manual calls can pass `traceId`, `spanId`, or
`traceParent` to `ActivityLogContext::forActor(...)`. With none of these and metrics enabled, `trace.id` and
`trace.span_id` are filled from the trace the metrics recorder has open.

### Document Shape

```json
{
  "@timestamp": "2026-06-04T10:00:00Z",
  "event_id": "01JX...",
  "schema_version": 4,
  "request_id": "01JX...",
  "service": {
    "name": "billing-api",
    "environment": "production"
  },
  "execution": {
    "type": "http",
    "name": "orders.update",
    "action": "App\\Http\\Controllers\\OrderController@update"
  },
  "trace": {
    "id": "4bf92f3577b34da6a3ce929d0e0e4736",
    "span_id": "00f067aa0ba902b7",
    "traceparent": "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00"
  },
  "actor": {
    "type": "user",
    "id": "42"
  },
  "action": "order.status_updated",
  "entity": {
    "type": "order",
    "id": "99"
  },
  "changes": {
    "status": {
      "old": "pending",
      "new": "paid"
    }
  },
  "metadata": {
    "ip": "1.2.3.4"
  },
  "success": true,
  "error": {
    "class": null,
    "message": null
  },
  "retention_days": 360
}
```

`service.*`, `execution.*`, `event_id`, `action`, `actor`, and `entity` are indexed. `changes` and `metadata` are stored
but **not indexed** (`enabled: false`) because their keys are caller-defined. The database driver stores the same
record in its `document` column and copies the filter fields into their own columns, so `changes` and `metadata` cannot
be filtered there either.

The document's Elasticsearch `_id` is the `event_id` ULID itself, and the database driver keeps `event_id` unique, so
retried queue jobs overwrite the same record instead of creating duplicates.

### Activity Dashboard

When `activity_logs.dashboard.enabled` is true, the dashboard is served under the configured path (default
`/logger/activity`):

- **Overview** — total / success / failure counts, top actions, top actor types.
- **List** — paginated, newest first, filterable by application, execution type/name, action, actor type, success,
  entity id, and date range.
- **Detail** — application/execution source, full event, a before/after change table, and a metadata dump. Legacy
  malformed diff entries render
  defensively instead of breaking the page.

The pages read through the configured driver. On the database driver, the overview's counts and top lists differ from
Elasticsearch in small ways listed under [Differences from Elasticsearch](AUDIT_LOGS.md#differences-from-elasticsearch).

Access is gated by the same authorization callback as the HTTP dashboard:

```php
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;

Dashboard::auth(fn ($request) => $request->user()?->can('viewActivityLogs') === true);
```

By default (no callback registered) access is restricted to the `local` environment.

Dashboard CSS and JavaScript are served automatically from the Composer package with immutable cache headers; no asset
publish step is required. An application may still publish a static copy for direct web-server or CDN delivery:

```bash
php artisan vendor:publish --tag=elastic-audit-assets --force
```

### Pruning Activity Logs

```bash
php artisan activity-logs:prune
```

Deletes records older than their own `retention_days` value and prints how many it deleted. Permanent records store
null, so this command ignores them. On Elasticsearch, ILM is independent: when
`LOG_ELASTICSEARCH_LIFECYCLE_DELETE_ENABLED=true`, it deletes whole indexes without inspecting document retention.

On the database driver, schedule the command daily. A database has no lifecycle policy, so nothing else deletes old
rows. It deletes the rows whose `expires_at` has passed in batches, and never rows kept forever (see
[Database retention and pruning](AUDIT_LOGS.md#database-retention-and-pruning)):

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('activity-logs:prune')->daily();
```

To guarantee permanent activity storage, set `ACTIVITY_LOGS_RETAIN_FOREVER=true`. On Elasticsearch, also set
`LOG_ELASTICSEARCH_LIFECYCLE_DELETE_ENABLED=false`, then rerun `php artisan elastic-audit:lifecycle-policy`. The health
command rejects a permanent subsystem default that conflicts with enabled index deletion. These defaults affect only
new records; migrate historical numeric `retention_days` values before resuming pruning if they must also be kept.

The command exits with a non-zero status when the store reports a failure. On Elasticsearch it composite-pages every
distinct retention value and fails when a search times out, has failed shards, or a `delete_by_query` response reports
timeout, version conflicts, or per-item failures. This lets CI, cron, and monitoring detect incomplete retention work.

For ILM/rollover on Elasticsearch, install the shared lifecycle policy and use the activity rollover command:

```bash
php artisan elastic-audit:lifecycle-policy
php artisan activity-logs:rollover
```

`elastic-audit:lifecycle-policy` may be run while `LOG_ELASTICSEARCH_LIFECYCLE_ENABLED=false`; it warns, but still
creates or updates the shared policy named by `LOG_ELASTICSEARCH_LIFECYCLE_POLICY`. New indexes only receive lifecycle
settings when lifecycle is enabled before `activity-logs:create-index` runs.

Use `php artisan elastic-audit:health` to check the configured driver: on Elasticsearch, cluster reachability,
canonical names, aliases and write-index topology, write-index and template mappings, and lifecycle state; on the
database driver, the connection, the table and its columns. It also checks job retry options. Add `--json` for one
machine-readable result that retains the command's success/failure exit code.
For high-volume replays, `LogActivityBatchJob` accepts a list of `ActivityLogData` DTOs. On Elasticsearch it indexes
them through the bulk API, and bulk responses with per-item Elasticsearch failures are treated as job failures, even
when Elasticsearch returns HTTP 200. On the database driver it upserts them in chunks.

### Guarantees

- **Capture never throws.** A logging failure can never break the surrounding request. Complete capture loss and jobs
  that exhaust their retries emit a sanitized application error and `AuditOperationFailed`, but are not propagated.
- **Transactional events reflect committed state.** Single and batch activity jobs dispatch after commit and are not
  stored when the surrounding database transaction rolls back.
- **Raw writes are explicit.** Eloquent model events are automatic; raw SQL/query-builder writes require
  `ActivityLog::record()` with caller-supplied domain changes.
- **Disabled is a true no-op.** With `activity_logs.enabled = false`, `record()` returns immediately and no job
  is dispatched.
- **Backward compatibility.** The record shape is versioned via `ActivityLogData::SCHEMA_VERSION` and is the same on
  every driver; the Elasticsearch mapping is `dynamic: strict`.
