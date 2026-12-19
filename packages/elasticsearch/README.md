# Elastic Audit for Elasticsearch

`tsitsishvili/audit-elasticsearch` is the Elasticsearch storage driver for
[Elastic Audit](https://github.com/tsitsishvili/elastic-audit). It stores HTTP and activity audit logs in Elasticsearch,
manages indexes and the lifecycle policy, and adds application performance monitoring: metrics, traces and profiles.
It needs [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core), which Composer installs with it.

This repository is a read-only split of the `packages/elasticsearch` folder of the main repository. Send issues and
pull requests to [tsitsishvili/elastic-audit](https://github.com/tsitsishvili/elastic-audit).

## Install

```bash
composer require tsitsishvili/audit-elasticsearch
php artisan elastic-audit:install
```

To get everything in one package, require `tsitsishvili/elastic-audit` instead.

## Configuration

```bash
php artisan vendor:publish --tag=elastic-audit-elasticsearch   # config/log_elasticsearch.php
php artisan vendor:publish --tag=elastic-audit-metrics         # config/elastic_audit_metrics.php
```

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
| `ELASTIC_AUDIT_METRICS_ENABLED` | `elastic_audit_metrics.enabled` | `false` |
| `ELASTIC_AUDIT_METRICS_RETENTION_DAYS` | `elastic_audit_metrics.retention_days` | `30` |
| `ELASTIC_AUDIT_PROFILES_ENABLED` | `elastic_audit_metrics.profiles.enabled` | `true` |
| `ELASTIC_AUDIT_PROFILES_SAMPLE_RATE` | `elastic_audit_metrics.profiles.sample_rate` | `0.01` |

The files hold more keys (TLS, timeouts, sampling per instrumentation); see them for the full list. Create the indexes
with `php artisan elastic-audit:lifecycle-policy`, `http-logs:create-index`, `activity-logs:create-index`,
`elastic-audit:metrics:create-index` and `elastic-audit:profiles:create-index`.

## More

The README, the guides for HTTP and activity logs, the metrics guide and the upgrade notes live in the
[main repository](https://github.com/tsitsishvili/elastic-audit#readme).

## License

MIT.
