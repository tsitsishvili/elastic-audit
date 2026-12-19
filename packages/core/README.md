# Elastic Audit core

`tsitsishvili/audit-core` is the core of [Elastic Audit](https://github.com/tsitsishvili/elastic-audit): HTTP and
activity audit logging for Laravel with redaction, queued writes, dashboards and an optional MCP server. It does not
store anything itself. Records go to a storage driver, so install one next to it:

- [`tsitsishvili/audit-elasticsearch`](https://github.com/tsitsishvili/audit-elasticsearch) for Elasticsearch
- [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database) for MySQL, MariaDB, PostgreSQL or SQLite

This repository is a read-only split of the `packages/core` folder of the main repository. Send issues and pull requests
to [tsitsishvili/elastic-audit](https://github.com/tsitsishvili/elastic-audit).

## Install

```bash
composer require tsitsishvili/audit-core tsitsishvili/audit-database
# or: composer require tsitsishvili/audit-core tsitsishvili/audit-elasticsearch
```

To get everything in one package, require `tsitsishvili/elastic-audit` instead.

## Configuration

Publish the config files you need:

```bash
php artisan vendor:publish --tag=elastic-audit-http       # config/http_logs.php and the enum stubs
php artisan vendor:publish --tag=elastic-audit-activity   # config/activity_logs.php
php artisan vendor:publish --tag=elastic-audit-mcp        # config/elastic_audit_mcp.php
```

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_ENABLED` | `http_logs.enabled` | `false` |
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `HTTP_LOGS_QUEUE` | `http_logs.queue` | `default` |
| `HTTP_LOGS_RETENTION_DAYS` | `http_logs.retention_days` | `360` |
| `HTTP_LOGS_SAMPLE_RATE` | `http_logs.sample_rate` | `1.0` |
| `HTTP_LOGS_DASHBOARD_ENABLED` | `http_logs.dashboard.enabled` | `true` |
| `ACTIVITY_LOGS_ENABLED` | `activity_logs.enabled` | `true` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_QUEUE` | `activity_logs.queue` | `default` |
| `ACTIVITY_LOGS_RETENTION_DAYS` | `activity_logs.retention_days` | `360` |
| `ACTIVITY_LOGS_DASHBOARD_ENABLED` | `activity_logs.dashboard.enabled` | `true` |
| `ELASTIC_AUDIT_DASHBOARD_PREFIX` | `*.dashboard.prefix` | `logger` |
| `ELASTIC_AUDIT_MCP_ENABLED` | `elastic_audit_mcp.enabled` | `false` |

The driver is one of `elasticsearch` or `database`, chosen per subsystem. The files hold more keys (job retries, body
limits, redaction); see them for the full list.

## More

The README, the guides for HTTP and activity logs, the MCP guide and the upgrade notes live in the
[main repository](https://github.com/tsitsishvili/elastic-audit#readme).

## License

MIT.
