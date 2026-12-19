# Elastic Audit

[![Tests](https://github.com/tsitsishvili/elastic-audit/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/elastic-audit/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/elastic-audit)](https://packagist.org/packages/tsitsishvili/elastic-audit)
[![License](https://img.shields.io/packagist/l/tsitsishvili/elastic-audit)](LICENSE)

**Audit logs for the third-party API calls your Laravel app makes, with the secrets removed before anything is
stored.**

Logging an API call usually means logging everything in it: the bearer token, the card number, the customer's email.
Elastic Audit records those calls, and the webhooks you receive, in your own Elasticsearch or database, and redacts
what should never be kept before the log is even queued.

![A payment request as the application sent it, and the same request as Elastic Audit stored it](art/redaction.png)

## What you get

- **HTTP logs.** Outgoing requests to providers and incoming webhooks: request, response, status, timing, attempt, and
  the entity and trace each call belongs to.
- **Redaction before storage.** Headers and body fields are matched by name, so `Authorization`, `customer_email`,
  `billingEmail`, `card[number]` and `otp_code` never reach the queue or the index. See
  [Redaction Notes](AUDIT_LOGS.md#redaction-notes).
- **An activity trail.** Who changed what, with old and new values, from Eloquent models or your own domain events.
- **Elasticsearch or a database.** Each kind of log goes to Elasticsearch or to MySQL, MariaDB, PostgreSQL or SQLite.
  See [Storage drivers](#storage-drivers).
- **Traces and performance, optional.** One timeline for a request, its queries, outbound calls and queue jobs, plus
  transactions, spans and PHP profiles, stored in Elasticsearch. See the [Metrics Guide](METRICS.md).
- **Dashboards included.** Served by the package itself, behind your own authorization callback.

Capture runs through encrypted queue jobs, and a failure to log never breaks the request being logged.

![The HTTP log overview: a week of third-party traffic with volume, failures and latency](art/dashboard.png)

## Log a call

Use `HttpLog::make()` where you would use Laravel's `Http` facade. It returns the same `PendingRequest`:

```php
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;

$response = HttpLog::make(
    provider: Provider::Stripe,
    eventType: EventType::PaymentCharge,
    context: HttpLogContext::forEntity(EntityType::Order, (string) $order->id),
)
    ->withToken(config('services.stripe.secret'))
    ->post('https://api.stripe.com/v1/payment_intents', $payload);
```

`Provider`, `EventType` and `EntityType` are backed enums in your application. For webhooks, add
`IncomingHttpLogMiddleware` to the route and name the provider from your own code. For model changes, add the
`ActivityLoggable` trait. The guides below cover each one.

## Is it for you?

It fits when your application calls payment, shipping, messaging or similar APIs, and you need to answer "what exactly
did we send, and what came back?" weeks later.

Know these before you install:

- **It needs a queue worker and a place to store logs:** Elasticsearch 8 or 9, or a MySQL 8+, MariaDB 10.6+,
  PostgreSQL 13+ or SQLite 3.35+ database. Performance monitoring needs Elasticsearch.
- **Redaction works by field name.** A secret inside free text, or under a key that does not look sensitive, is stored
  as it is. Add your own names with `redaction.block`. Bodies that are not JSON or form data are not stored at all by
  default, only a keyed hash of them.
- **Only calls made through the package are logged.** Laravel's `Http::pool()` and `batch()` bypass it.
- **It is not a tamper-proof ledger.** See the [Security Policy and Threat Model](SECURITY.md).

## How it is organised

The package has two independent subsystems, each stored by the driver you choose for it:

- **Audit logs / HTTP logs** — outgoing third-party requests and incoming callbacks through the `HttpLog` facade and
  HTTP middleware.
- **Activity logs** — actor actions and Eloquent model changes through the `ActivityLog` facade and
  `ActivityLoggable` trait.

Each subsystem has its own config, storage driver (an Elasticsearch index and aliases, or a database table), queue,
console commands, and optional dashboard, so an application can enable only what it needs. Both record types include
the configured application identity and a snapshotted execution origin (HTTP route/controller, queue job, scheduled
task, Artisan command, or an explicit manual origin).

Optional [application performance monitoring](METRICS.md) automatically captures transactions and spans for inbound
HTTP, SQL, queues, commands, scheduled tasks, outbound Laravel HTTP, Redis, cache, mail, and notifications. Searchable
timings use a dedicated metrics index; sampled Excimer/XHProf call stacks use a separate profiles index. A built-in
performance dashboard links transactions, traces, and profiles. The subsystem is disabled by default and excludes
request bodies, SQL bindings, query strings, message content, cache keys, Redis arguments, and error messages. It is
part of the Elasticsearch driver and needs Elasticsearch, whichever driver the logs use.

## Storage drivers

HTTP logs and activity logs are written through a storage driver, chosen per subsystem:

| Driver          | Package                            | Stores logs in                                             |
|-----------------|------------------------------------|------------------------------------------------------------|
| `elasticsearch` | `tsitsishvili/audit-elasticsearch` | Elasticsearch 8 or 9, with a lifecycle policy and rollover |
| `database`      | `tsitsishvili/audit-database`      | MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ or SQLite 3.35+    |

`tsitsishvili/elastic-audit` includes both. Each subsystem reads its own setting, and both default to `elasticsearch`:

```dotenv
HTTP_LOGS_DRIVER=database
ACTIVITY_LOGS_DRIVER=elasticsearch
```

Capture, redaction, queued writes, the HTTP and activity dashboards and the MCP tools work the same with either
driver. To choose:

- **Elasticsearch is recommended for high volume**, and it is the only store for performance monitoring: metrics,
  profiles and the trace page.
- **The database driver** suits applications that do not run an Elasticsearch cluster and log a moderate volume.
  Point `AUDIT_DB_CONNECTION` at a dedicated connection from `config/database.php`, so audit writes never share the
  application's transactions or load. Without it, the tables are created on the default connection. SQLite is for
  tests and small apps.
- **A database has no lifecycle policy.** Schedule `http-logs:prune` and `activity-logs:prune` daily on the database
  driver, or expired rows are never deleted.

The database driver differs from Elasticsearch in a few details, such as filters that ignore case under MySQL's
default collation. See
[Database Storage](AUDIT_LOGS.md#database-storage). Records are never moved between stores: switching a subsystem to
another driver starts it on an empty store.

## Guides

- [Audit Logs Guide](AUDIT_LOGS.md) — third-party HTTP request/callback logging, redaction, sampling, dashboards,
  database storage, and Elasticsearch queries.
  - [Installation](AUDIT_LOGS.md#installation) · [Configuration reference](AUDIT_LOGS.md#configuration-reference) ·
    [Database storage](AUDIT_LOGS.md#database-storage) ·
    [Logging outgoing requests](AUDIT_LOGS.md#logging-outgoing-requests) ·
    [Logging incoming callbacks](AUDIT_LOGS.md#logging-incoming-callbacks) · [Dashboard](AUDIT_LOGS.md#dashboard) ·
    [Troubleshooting](AUDIT_LOGS.md#troubleshooting)
- [Activity Logs Guide](ACTIVITY_LOGS.md) — actor/entity activity logging, automatic Eloquent change capture, and the
  activity dashboard.
  - [Configuration](ACTIVITY_LOGS.md#activity-configuration) · [Manual logging](ACTIVITY_LOGS.md#manual-logging) ·
    [Automatic model logging](ACTIVITY_LOGS.md#automatic-model-logging-the-activityloggable-trait) ·
    [Dashboard](ACTIVITY_LOGS.md#activity-dashboard)
- [Metrics Guide](METRICS.md) — transactions/spans, W3C propagation, Excimer-first profiling, performance dashboard,
  security, separate metrics/profile indices, queues, and retention. Needs Elasticsearch.
- [MCP Server Guide](MCP.md) — optional read-only MCP server that lets Claude, ChatGPT and other assistants query the
  audit trail, with per-source access control, OAuth setup and a record of every tool call.
- [Agent Guide](AGENTS.md) — condensed rules, examples, and safety invariants for AI coding agents integrating the
  package. See [AI Agents](#ai-agents) for how to deliver it to an agent.

## MCP server

An optional, read-only [MCP server](MCP.md) lets authorised people ask Claude, ChatGPT or Claude Code about the audit
trail. It needs `laravel/mcp`, is off by default (`ELASTIC_AUDIT_MCP_ENABLED`), and decides access per source with
`ElasticAuditMcp::auth()`, separately from `Dashboard::auth()`. Results are sent to the AI vendor, so enable it only
where your agreement with that vendor covers audit data. See the [MCP guide](MCP.md).

## Quick Start

Require the package for the storage you want, then run the installer:

```bash
composer require tsitsishvili/elastic-audit:^7.0       # everything: both drivers and performance monitoring
composer require tsitsishvili/audit-elasticsearch:^1.0 # Elasticsearch driver and performance monitoring
composer require tsitsishvili/audit-database:^1.0      # database driver only, without the Elasticsearch client

php artisan elastic-audit:install
```

The two driver packages require `tsitsishvili/audit-core`, which holds capture, redaction, the queued jobs, the
dashboards and the MCP server. `tsitsishvili/elastic-audit` contains all three. The split packages are read-only copies
of this repository's `packages/*` folders, on their own 1.x version line. `tsitsishvili/elastic-audit` 7.x already
contains them, so don't require them next to it.

The installer shows a checklist of features (activity logs, HTTP logs, metrics, profiles, MCP), pre-ticked with what is
already on. Metrics and profiles are offered only when the Elasticsearch driver is installed. Skip the checklist with
`--all` or `--activity`, `--http`, `--metrics`, `--profiles`, `--mcp`; a non-interactive run needs one of them. When
both drivers are installed, it asks where HTTP logs and where activity logs should be stored. `--http-driver=` and
`--activity-driver=` (`elasticsearch` or `database`) answer without asking, and a non-interactive re-run keeps the
driver the application already uses.

It publishes the config files and enum stubs and writes `.env` and `.env.example`, including `HTTP_LOGS_DRIVER` and
`ACTIVITY_LOGS_DRIVER`. Then each driver in use sets up its storage:

- **Elasticsearch:** unless you pass `--no-elasticsearch`, it creates the lifecycle policy and the missing indexes. It
  never rolls an existing index over.
- **Database:** it publishes `config/audit_database.php` and the migrations, and asks before running
  `php artisan migrate`. A non-interactive run lists the command instead. It does not set `AUDIT_DB_CONNECTION` or
  schedule pruning; see [Storage drivers](#storage-drivers).

It never overwrites an existing config file, and a re-run never publishes a migration twice. Running it again adds
features, and unticking one switches it off (config, indexes, tables and data are kept). It ends with what is left to
do: storage commands it did not run, the queue worker, dashboard and MCP authorisation.

### Manual setup

1. Publish the config files and enum stubs (see [Publish Configuration](AUDIT_LOGS.md#publish-configuration)):

    ```bash
    php artisan vendor:publish --tag=elastic-audit
    ```

   To publish one feature, use `elastic-audit-elasticsearch`, `elastic-audit-activity`, `elastic-audit-http`,
   `elastic-audit-metrics` or `elastic-audit-mcp`. The Elasticsearch and metrics tags exist only when the
   Elasticsearch driver is installed.

2. Give every application a stable, unique `APP_NAME`, enable the subsystem you need, and set its driver in `.env`
   (see [Environment Variables](AUDIT_LOGS.md#environment-variables) and
   [Register Application Enums](AUDIT_LOGS.md#register-application-enums)). Activity logs are on by default, so on a
   database-only install set `ACTIVITY_LOGS_DRIVER=database` or `ACTIVITY_LOGS_ENABLED=false`.
3. Set up the storage of each driver in use.

   **Elasticsearch:** configure the connection, install the lifecycle policy, then create the indices and aliases
   ([HTTP](AUDIT_LOGS.md#create-elasticsearch-index) · [Activity](ACTIVITY_LOGS.md#create-the-activity-index)):

    ```bash
    php artisan elastic-audit:lifecycle-policy
    php artisan http-logs:create-index              # when HTTP logs are enabled
    php artisan activity-logs:create-index          # when activity logs are enabled
    php artisan elastic-audit:metrics:create-index  # when metrics are enabled
    php artisan elastic-audit:profiles:create-index # when profiles are enabled
    ```

   **Database:** publish the config and migrations, run them, and schedule the prune commands daily
   (see [Database Storage](AUDIT_LOGS.md#database-storage)):

    ```bash
    php artisan vendor:publish --tag=elastic-audit-database
    php artisan migrate
    ```

4. Run a queue worker for the configured logs queue (see [Queues](AUDIT_LOGS.md#queues)):

    ```bash
    php artisan queue:work --queue=default
    ```

For usage, see [logging outgoing requests](AUDIT_LOGS.md#logging-outgoing-requests),
[logging incoming callbacks](AUDIT_LOGS.md#logging-incoming-callbacks), and
[recording activity](ACTIVITY_LOGS.md#manual-logging).

`ActivityLoggable` observes Eloquent lifecycle events only. Raw SQL and query-builder writes must call
`ActivityLog::record()` explicitly with their meaningful before/after values; the package does not install a database
query listener for activity auditing. Enabling application metrics does observe completed query timings, but those
measurements are not an audit trail and do not infer model changes.

Permanent retention is supported independently for documents and indexes. Use a subsystem's `retain_forever` setting
or a context's `retainForever: true` for documents, and on Elasticsearch disable
`log_elasticsearch.lifecycle.delete_enabled` to keep rolled-over indexes. See
[Lifecycle, Rollover, and Health](AUDIT_LOGS.md#lifecycle-rollover-and-health). On the database driver a permanent
record has no expiry, and the prune commands never delete it.

HTTP capture is bounded to 1 MB by default; larger bodies are headers-only, and bodies that cannot be key-redacted
(such as XML or plain text) default to hash-only metadata. Successful incoming callbacks are queued after the response
is sent, while activity jobs wait for the surrounding database transaction to commit. Review the upgrade guide before
moving an existing installation to this release line.

## Requirements

- PHP `^8.2`
- Laravel `^12.0 || ^13.0`
- For the Elasticsearch driver: Elasticsearch 8 or 9, through its PHP client `^8.5 || ^9.0`, which the driver installs
- For the database driver: MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ or SQLite 3.35+
- A queue worker, because audit logs and enabled metrics are written through queued jobs

Metrics and profiles need the Elasticsearch driver. Continuous profiles additionally require `ext-excimer`
(recommended) or `ext-xhprof`; metrics and tracing work without either profiling extension.

## AI Agents

Elastic Audit ships package-owned agent resources that teach coding agents how to configure the package, choose a
storage driver, use its HTTP and activity APIs, preserve trusted audit metadata, apply redaction, and verify queued
logging without a live Elasticsearch cluster or database. They work with or without
[Laravel Boost](https://laravel.com/docs/boost).

The resources ship in `tsitsishvili/elastic-audit` and, for the split packages, in `tsitsishvili/audit-core`.

| Resource                                          | Purpose                                            |
| ------------------------------------------------- | -------------------------------------------------- |
| `resources/boost/guidelines/core.blade.php`       | Always-on rules, injected by Boost                 |
| `resources/boost/skills/elastic-audit-development` | Agent Skill loaded on demand for integration work  |
| `AGENTS.md`                                       | Standalone guide for agents, no tooling required   |

### With Laravel Boost

Boost is optional and is not a runtime dependency. In a consuming Laravel application, install it normally:

```bash
composer require laravel/boost --dev
php artisan boost:install
```

Boost discovers the package's guidelines and skill automatically and writes them to the application's configured
coding-agent files. If Boost was installed before Elastic Audit, pick up the newly available resources with:

```bash
php artisan boost:update --discover
```

Select `tsitsishvili/elastic-audit (guidelines, skills)` when prompted, or `tsitsishvili/audit-core` with the split
packages.

> Discovery requires the package that ships the resources to be a direct entry in the application's `composer.json`:
> `tsitsishvili/elastic-audit`, or `tsitsishvili/audit-core` with the split packages. Boost does not scan transitive
> dependencies, so an application that requires only `tsitsishvili/audit-database` or
> `tsitsishvili/audit-elasticsearch` also needs `composer require tsitsishvili/audit-core:^1.0`.

### Without Laravel Boost

Every agent resource is plain Markdown, so no tooling is required. Either point the agent at the guide in place:

```
vendor/tsitsishvili/elastic-audit/AGENTS.md
vendor/tsitsishvili/audit-core/AGENTS.md     # with the split packages
```

…or copy the resources into the application so they sit alongside its own agent configuration:

```bash
php artisan vendor:publish --tag=elastic-audit-ai
```

This publishes:

- `.ai/skills/elastic-audit-development/` — the Agent Skill, ready to move to `.claude/skills/`, `.cursor/skills/`,
  `.github/skills/`, or wherever the application's agent reads skills from.
- `AGENTS.elastic-audit.md` — the standalone guide, to reference from or paste into the application's root `AGENTS.md`
  or `CLAUDE.md`.

Published files are copies. Re-run the command with `--force` after upgrading the package to refresh them.

> If the application later adopts Laravel Boost, Boost treats `.ai/skills/elastic-audit-development` as a user-owned
> skill and prefers it over the package's own copy. Either keep the published copy refreshed with `--force`, or delete
> it and let Boost read the skill straight from the package.

## Project Documents

- [Changelog](CHANGELOG.md)
- [Upgrade Guide](UPGRADE.md)
- [Security Policy and Threat Model](SECURITY.md)
- [Contributing](https://github.com/tsitsishvili/elastic-audit/blob/main/CONTRIBUTING.md)
- [Coding Standards](https://github.com/tsitsishvili/elastic-audit/blob/main/CODING_STANDARDS.md)

## Versioning

Releases follow [Semantic Versioning](https://semver.org) and are published as Git tags. Depend on a stable tag, and
avoid `dev-main` in production:

```json
{
  "require": {
    "tsitsishvili/elastic-audit": "^7.0"
  }
}
```

`tsitsishvili/audit-core`, `tsitsishvili/audit-elasticsearch` and `tsitsishvili/audit-database` are released together
on their own 1.x version line, and `tsitsishvili/elastic-audit` 7.x contains them. Breaking changes and the steps they
need are in the [Upgrade Guide](UPGRADE.md).
