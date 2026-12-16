# Elastic Audit for databases

`tsitsishvili/audit-database` is the database storage driver for [Elastic Audit](https://github.com/tsitsishvili/elastic-audit).
It stores HTTP and activity audit logs in MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ or SQLite 3.35+, with no Elasticsearch
needed. It requires [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core), which Composer installs
with it. Metrics, profiles and the trace page need the Elasticsearch driver.

This repository is a read-only split of the `packages/database` folder of the main repository. Send issues and pull
requests to [tsitsishvili/elastic-audit](https://github.com/tsitsishvili/elastic-audit).

## Install

```bash
composer require tsitsishvili/audit-database
php artisan elastic-audit:install
```

The installer asks which subsystems to set up, writes their driver to `.env`, publishes the config and the migrations,
and asks before it runs `php artisan migrate`. It does not set `AUDIT_DB_CONNECTION`, so set that first (see step 1)
when the tables belong on another connection. To do it by hand instead:

1. Publish the config, select the driver in `.env`, and point `AUDIT_DB_CONNECTION` at a dedicated connection from
   `config/database.php`, so audit writes never share the application's transactions or load. Left unset, the tables
   go on the default connection. Activity logs are on by default, so set `ACTIVITY_LOGS_DRIVER=database` or
   `ACTIVITY_LOGS_ENABLED=false` even if you only want HTTP logs.

    ```bash
    php artisan vendor:publish --tag=audit-database-config
    ```

    ```dotenv
    HTTP_LOGS_DRIVER=database
    ACTIVITY_LOGS_DRIVER=database
    AUDIT_DB_CONNECTION=audit
    ```

2. Publish the migrations once and run them. The package does not load its migrations by itself, so your application
   decides when the schema changes. Each publish copies them again under a new date, so do not publish them twice.
   `--tag=elastic-audit-database` publishes the config and the migrations together.

    ```bash
    php artisan vendor:publish --tag=audit-database-migrations
    php artisan migrate
    ```

3. Schedule pruning daily. A database has no lifecycle policy, so nothing else deletes expired rows:

    ```php
    Schedule::command('http-logs:prune')->daily();
    Schedule::command('activity-logs:prune')->daily();
    ```

4. Check the connection, tables and columns with `php artisan elastic-audit:health`.

## Configuration

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `AUDIT_DB_CONNECTION` | `audit_database.connection` | none, the default connection |
| none | `audit_database.tables.http_logs` | `audit_http_logs` |
| none | `audit_database.tables.activity_logs` | `audit_activity_logs` |

The migrations read the connection and the table names from `config/audit_database.php` when they run, so set them
before running `php artisan migrate`; the published migrations need no editing. The table names have no env variable.
The driver reads the same names, so changing them after the migrations have run means renaming the tables too.

## More

The README, the guides for HTTP and activity logs and the upgrade notes live in the
[main repository](https://github.com/tsitsishvili/elastic-audit#readme).

## License

MIT.
