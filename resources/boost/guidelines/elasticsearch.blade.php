## Elastic Audit: Elasticsearch driver

This package is the Elasticsearch storage driver for `tsitsishvili/audit-core`. It stores HTTP logs, activity logs, metrics and profiles in Elasticsearch.

- Configuration lives in `config/log_elasticsearch.php` (connection, TLS, timeouts, index prefix and aliases) and `config/elastic_audit_metrics.php` (metrics and profiles). Publish them with the `elastic-audit-elasticsearch` and `elastic-audit-metrics` tags.
- Set a subsystem's driver to `elasticsearch` (`http_logs.driver`, `activity_logs.driver`) to store it here.
- Index management commands: `http-logs:create-index`, `activity-logs:create-index`, `elastic-audit:metrics:create-index`, `elastic-audit:profiles:create-index`, the matching `*:rollover` commands, and `elastic-audit:lifecycle-policy`. Run `php artisan list` for the full set.
- `php artisan elastic-audit:health` runs the Elasticsearch checks (cluster reachable, aliases and write index, mapping compatibility, lifecycle retention, plain-HTTP credentials) next to core's checks.
- Metrics and profiles are written to their own indexes (`elastic_audit_metrics.index_alias`, `elastic_audit_metrics.profiles.index_alias`) and power the Performance dashboard.
