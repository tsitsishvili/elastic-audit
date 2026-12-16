# Elastic Audit for databases

`tsitsishvili/audit-database` is the database storage driver for [Elastic Audit](https://github.com/tsitsishvili/elastic-audit).
It stores HTTP and activity audit logs in MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ or SQLite 3.35+, with no Elasticsearch
needed. It requires [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core), which Composer installs
with it. Metrics, profiles and traces need the Elasticsearch driver.

This repository is a read-only split of the `packages/database` folder of the main repository. Send issues and pull
requests to [tsitsishvili/elastic-audit](https://github.com/tsitsishvili/elastic-audit).

## Install

```bash
composer require tsitsishvili/audit-database
php artisan vendor:publish --tag=audit-database-config
php artisan vendor:publish --tag=audit-database-migrations
php artisan migrate
```

The package does not load its migrations by itself, so your application decides when the schema changes. Then select the
driver in `.env`:

```dotenv
HTTP_LOGS_DRIVER=database
ACTIVITY_LOGS_DRIVER=database
```

## Configuration

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `AUDIT_DB_CONNECTION` | `audit_database.connection` | none, the default connection |
| none | `audit_database.tables.http_logs` | `audit_http_logs` |
| none | `audit_database.tables.activity_logs` | `audit_activity_logs` |

`config/audit_database.php` is where the table names are changed. If you change them, edit the published migrations to
match.

## More

The README, the guides for HTTP and activity logs and the upgrade notes live in the
[main repository](https://github.com/tsitsishvili/elastic-audit#readme).

## License

MIT.
