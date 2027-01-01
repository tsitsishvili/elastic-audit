# Elastic Audit for Elasticsearch

[![Tests](https://github.com/tsitsishvili/elastic-audit/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/elastic-audit/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/elastic-audit)](https://packagist.org/packages/tsitsishvili/elastic-audit)
[![License](https://img.shields.io/packagist/l/tsitsishvili/elastic-audit)](LICENSE)

**The Elasticsearch storage driver for Elastic Audit: audit logs for the third-party API calls your Laravel app makes,
with the secrets removed before anything is stored.**

`tsitsishvili/elastic-audit` is built on [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme),
which holds capture, redaction, the queued jobs, the dashboards and the MCP server. This package stores HTTP logs and
activity logs in Elasticsearch 8 or 9, manages their indexes and lifecycle policy, and can store the data of
audit-core's application performance monitoring (APM) there too, as metrics and profiles.

![A payment request as the application sent it, and the same request as Elastic Audit stored it](art/redaction.png)

![The HTTP log overview: a week of third-party traffic with volume, failures and latency](art/dashboard.png)

## What this package adds

- **Elasticsearch storage** for HTTP logs and activity logs: index templates, aliases, rollover and an index lifecycle
  policy.
- **Index and retention commands** for logs, metrics and profiles.
- **Elasticsearch health checks** for `php artisan elastic-audit:health`.
- **Performance monitoring storage, optional.** The Elasticsearch metrics and profiles stores behind audit-core's
  performance monitoring: indexes, rollover and lifecycle. See [Performance monitoring storage](#performance-monitoring-storage).

Logging an outgoing request, recording activity, redaction, the HTTP and activity dashboards, the MCP server and
performance monitoring itself (capture, the Performance dashboard, trace search, profiles) are core features,
[documented in audit-core](#features-documented-in-audit-core). The logging features work the same whichever driver
stores the logs.

## Packages

Elastic Audit is one core and three storage drivers, each in its own repository:

| Package | Role |
|---|---|
| [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) | The core: capture, redaction, queued writes, dashboards, the MCP server, the installer and the health command |
| [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit#readme) | The Elasticsearch driver, with a metrics and profile store for performance monitoring. This repository |
| [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) | The database driver: MySQL, MariaDB, PostgreSQL or SQLite |
| [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) | The file driver: daily JSON Lines files on one server |

## Install

```bash
composer require tsitsishvili/elastic-audit
php artisan elastic-audit:install
```

Composer installs `tsitsishvili/audit-core` with it. The installer asks which features to enable, publishes the config
files, writes `.env`, creates the lifecycle policy and the missing indexes, and ends with what is left to do. Run a
queue worker for the logs queue afterwards. Starting from the core alone, the installer can also fetch this package. For
the installer's options, see audit-core's
[README](https://github.com/tsitsishvili/audit-core/blob/main/README.md#installer); for the manual steps, its
[Audit Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#installation).

Requirements:

- PHP `^8.2` and Laravel `^12.0 || ^13.0`. PHP 8.6 needs Laravel 13: on PHP 8.6, Laravel 12 fails as soon as a
  session starts.
- `tsitsishvili/audit-core` `^1.4`, which Composer installs with this package
- Elasticsearch 8 or 9, through its PHP client `^8.5 || ^9.0`, which this package installs
- A queue worker, because logs and enabled metrics are written through queued jobs
- Optional, for profiles: `ext-excimer` (recommended) or `ext-xhprof`. Metrics and tracing work without them.

## Configuration

```bash
php artisan vendor:publish --tag=elastic-audit-elasticsearch   # config/log_elasticsearch.php
php artisan vendor:publish --tag=elastic-audit-metrics         # config/elastic_audit_metrics.php (the file ships with audit-core)
```

Both are also included in `--tag=elastic-audit`. Each subsystem reads its own driver setting. The HTTP and activity log
drivers default to `elasticsearch`; see [Performance monitoring storage](#performance-monitoring-storage) for the metrics
driver:

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `LOG_ELASTICSEARCH_HOST` | `log_elasticsearch.hosts.*.host` | `localhost` |
| `LOG_ELASTICSEARCH_PORT` | `log_elasticsearch.hosts.*.port` | `9200` |
| `LOG_ELASTICSEARCH_SCHEME` | `log_elasticsearch.hosts.*.scheme` | `https` |
| `LOG_ELASTICSEARCH_USERNAME` / `LOG_ELASTICSEARCH_PASSWORD` | `log_elasticsearch.basicAuthentication.*` | empty |
| `LOG_ELASTICSEARCH_API_KEY` | `log_elasticsearch.api_key` | none |
| `LOG_ELASTICSEARCH_INDEX_PREFIX` | `log_elasticsearch.index_prefix` | derived from `APP_NAME` |
| `LOG_ELASTICSEARCH_REPLICAS` | `log_elasticsearch.replicas` | `1` |
| `LOG_ELASTICSEARCH_LIFECYCLE_ENABLED` | `log_elasticsearch.lifecycle.enabled` | `true` |
| `ELASTIC_AUDIT_METRICS_DRIVER` | `elastic_audit_metrics.driver` | unset: `elasticsearch` with core 1.4; from 1.5, picked from the logs' storage |
| `ELASTIC_AUDIT_METRICS_ENABLED` | `elastic_audit_metrics.enabled` | `false` |
| `ELASTIC_AUDIT_METRICS_RETENTION_DAYS` | `elastic_audit_metrics.retention_days` | `30` |
| `ELASTIC_AUDIT_PROFILES_ENABLED` | `elastic_audit_metrics.profiles.enabled` | `true` |
| `ELASTIC_AUDIT_PROFILES_SAMPLE_RATE` | `elastic_audit_metrics.profiles.sample_rate` | `0.01` |

The files hold more keys (TLS, timeouts, sampling per instrumentation); see them for the full list. Set a stable,
unique `APP_NAME` in every application that writes to shared aliases. The settings of the logging features themselves
are in audit-core's
[configuration reference](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#configuration-reference).

## Commands

| Command | Purpose |
|---|---|
| `elastic-audit:lifecycle-policy` | Create or update the index lifecycle policy. Run it before creating indexes on a fresh cluster. |
| `http-logs:create-index`, `activity-logs:create-index` | Create the log indexes and aliases. |
| `http-logs:rollover`, `activity-logs:rollover` | Roll the write index over. |
| `elastic-audit:metrics:create-index`, `elastic-audit:profiles:create-index` | Create the metrics and profiles indexes. |
| `elastic-audit:metrics:rollover`, `elastic-audit:profiles:rollover` | Roll those indexes over. |
| `elastic-audit:metrics:prune`, `elastic-audit:profiles:prune` | Delete expired metrics and profiles. |
| `http-logs:prune`, `activity-logs:prune` | Delete expired log documents (registered by audit-core; this package supplies the Elasticsearch pruning). |

The log index and lifecycle commands print that there is no Elasticsearch index and exit 0 when their subsystem uses
another driver. Run `php artisan list` for the full set.

## Health checks

`php artisan elastic-audit:health` (audit-core's command) runs this package's checks next to its own: the cluster is
reachable, the aliases and write index exist, mappings are compatible, lifecycle retention is configured, and
credentials are not sent over plain HTTP. Add `--json` for deployment automation.

## Performance monitoring storage

Application performance monitoring (capture, configuration, the Performance dashboard, trace search and profiles) is a
core feature and needs a metrics store. All three drivers have one; this package stores the data in Elasticsearch. It is
optional and off by default; see audit-core's
[Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md) for what is captured and how to
configure it.

The setting is `ELASTIC_AUDIT_METRICS_DRIVER`, not `ELASTIC_AUDIT_PROFILES_DRIVER`, which picks the PHP profiler
extension. Set it to `elasticsearch` to store performance data with this package, whatever stores the logs. With it
unset, audit-core 1.4 uses `elasticsearch`, and audit-core 1.5 or later uses the storage the logs use, in the order the
Metrics Guide gives under
[The default](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default).

The one exception concerns audit-core 1.5 or later: a published `config/elastic_audit_metrics.php` whose `driver` line
has `elasticsearch` as its default (`'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch')`) keeps
`elasticsearch`, so look at that line in your file. A published copy with no `driver` key, or with no default in it,
changes nothing: the rule for your core version applies.

- `<index_prefix>_metrics` holds transactions and spans; `<index_prefix>_profiles` holds sampled PHP call stacks linked
  to their transaction. Both use the connection in `config/log_elasticsearch.php`, with the aliases from
  `elastic_audit_metrics.index_alias` and `elastic_audit_metrics.profiles.index_alias` (null derives them from the
  index prefix).
- Provision them with `elastic-audit:lifecycle-policy`, `elastic-audit:metrics:create-index` and
  `elastic-audit:profiles:create-index`; roll them over with the matching `*:rollover` commands. Run the metrics
  create-index command again after a release that changes the metrics schema; it updates the template and rolls over
  the strict write mapping.
- The lifecycle (ILM) policy rolls the indexes over and deletes expired ones; `retention_days` and
  `profiles.retention_days` control what the prune commands delete.
- `elastic-audit:health` checks the metrics and profiles aliases, write indexes and mappings when the metrics driver is
  `elasticsearch`.

What differs from the other drivers: percentiles are Elasticsearch's estimates, not exact values. That includes the
percentile per chart bucket (p95 in the overview chart, p75 in a function's trend). See
[Differences between storages](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#differences-between-storages).
As on every storage, the transaction list stops paging at 10,000 rows, here Elasticsearch's result window.

## Features documented in audit-core

- [README](https://github.com/tsitsishvili/audit-core/blob/main/README.md): what audit-core is, its install, the config
  files and settings of HTTP logs, activity logs and the MCP server, and the
  [installer](https://github.com/tsitsishvili/audit-core/blob/main/README.md#installer).
- [AGENTS.md](https://github.com/tsitsishvili/audit-core/blob/main/AGENTS.md): the guide for AI coding agents
  integrating Elastic Audit, with the rules, examples and safety invariants.
- [Audit Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md): logging outgoing requests and
  incoming callbacks, redaction, sampling, dashboards, queues and troubleshooting. Its Elasticsearch parts are
  [Create Elasticsearch Index](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#create-elasticsearch-index),
  [Lifecycle, Rollover, and Health](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#lifecycle-rollover-and-health)
  and
  [Searching Logs in Elasticsearch](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#searching-logs-in-elasticsearch).
- [Activity Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/ACTIVITY_LOGS.md): manual logging, the
  `ActivityLoggable` trait and the activity dashboard.
- [MCP Server Guide](https://github.com/tsitsishvili/audit-core/blob/main/MCP.md): the optional read-only MCP server.
- [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md): application performance monitoring,
  which this package can store; see [Performance monitoring storage](#performance-monitoring-storage).

## Not running Elasticsearch?

Two other storage drivers need no Elasticsearch client:

- [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) stores logs in MySQL 8+,
  MariaDB 10.6+, PostgreSQL 13+ or SQLite 3.35+. See
  [Database Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-storage).
- [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) stores logs in daily JSON Lines files,
  for a small application on one server. See
  [File Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#file-storage).

The driver is chosen per subsystem (`HTTP_LOGS_DRIVER`, `ACTIVITY_LOGS_DRIVER`), so one application can use more than
one. Performance data can be stored by any of the three drivers: audit-database 1.4.0 or later and audit-file 1.3.0 or
later store it too. Records are never moved between stores: switching a subsystem to another driver starts it on an empty
store.

## Project Documents

- [Changelog](CHANGELOG.md)
- [Upgrade Guide](UPGRADE.md)
- [Security Policy and Threat Model](SECURITY.md)
- [Agent Guide](AGENTS.md), for AI coding agents working in this repository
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

`tsitsishvili/audit-core`, `tsitsishvili/audit-database` and `tsitsishvili/audit-file` have their own 1.x version
lines. Breaking changes and the steps they need are in the [Upgrade Guide](UPGRADE.md).

## License

MIT.
