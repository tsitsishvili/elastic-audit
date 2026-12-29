## Elastic Audit: Elasticsearch driver

This package is the Elasticsearch storage driver for `tsitsishvili/audit-core`. It stores HTTP logs, activity logs, metrics and profiles in Elasticsearch. Performance monitoring itself (capture, `config/elastic_audit_metrics.php`, the Performance dashboard) lives in audit-core; this package is its Elasticsearch metrics store. The database and file drivers can store performance data too.

- Configuration lives in `config/log_elasticsearch.php` (connection, TLS, timeouts, index prefix and aliases; publish with the `elastic-audit-elasticsearch` tag). `config/elastic_audit_metrics.php` is shipped by audit-core (`elastic-audit-metrics` tag); its `driver` (`ELASTIC_AUDIT_METRICS_DRIVER`) selects this store when set to `elasticsearch` (unset, from audit-core 1.5, performance data goes to the storage the logs use; with 1.4 it is `elasticsearch`) and is not `ELASTIC_AUDIT_PROFILES_DRIVER`, which picks the profiler extension.
- Set a subsystem's driver to `elasticsearch` (`http_logs.driver`, `activity_logs.driver`) to store it here.
- Index management commands: `http-logs:create-index`, `activity-logs:create-index`, `elastic-audit:metrics:create-index`, `elastic-audit:profiles:create-index`, the matching `*:rollover` commands, and `elastic-audit:lifecycle-policy`. Run `php artisan list` for the full set.
- `php artisan elastic-audit:health` runs the Elasticsearch checks (cluster reachable, aliases and write index, mapping compatibility, lifecycle retention, plain-HTTP credentials) next to core's checks.
- Metrics and profiles are written to their own indexes (`elastic_audit_metrics.index_alias`, `elastic_audit_metrics.profiles.index_alias`) and power audit-core's Performance dashboard.
