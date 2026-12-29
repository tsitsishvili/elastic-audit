# Elastic Audit for Elasticsearch: Agent Guide

Guidance for AI coding agents working **in this repository**. To integrate Elastic Audit into a consuming Laravel
application, read audit-core's
[AGENTS.md](https://github.com/tsitsishvili/audit-core/blob/main/AGENTS.md) instead (it also ships at
`vendor/tsitsishvili/audit-core/AGENTS.md`); it covers `HttpLog`, `ActivityLog`, redaction, the installer and the
safety rules.

## What this repository is

`tsitsishvili/elastic-audit` is the Elasticsearch storage driver for `tsitsishvili/audit-core`. It stores HTTP logs and
activity logs in Elasticsearch, manages their indexes and lifecycle policy, and holds the Elasticsearch storage for
application performance monitoring: the metrics and profile stores, their mappings, and the index, rollover and lifecycle
commands. The database and file drivers can store performance data too. APM itself (capture, the Performance dashboard,
`config/elastic_audit_metrics.php`) lives in audit-core.

| Repository                    | Role                                                                                                   |
|-------------------------------|--------------------------------------------------------------------------------------------------------|
| `tsitsishvili/audit-core`     | Capture, redaction, queued jobs, dashboards and assets, MCP, installer, health command, the test kit.  |
| `tsitsishvili/elastic-audit`  | This repository: the Elasticsearch driver, including the metrics and profile stores.                   |
| `tsitsishvili/audit-database` | The database driver.                                                                                   |
| `tsitsishvili/audit-file`     | The file driver: daily JSON Lines files.                                                               |

The repositories are [audit-core](https://github.com/tsitsishvili/audit-core),
[audit-database](https://github.com/tsitsishvili/audit-database) and
[audit-file](https://github.com/tsitsishvili/audit-file); local work expects audit-core checked out next to this one,
at `../audit-core`.

The Elasticsearch code is at the root: `src/`, `config/` (`log_elasticsearch.php`) and `resources/boost`. The
provider is `Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider`.

## Rules

- Every class keeps the `Tsitsishvili\ElasticAudit\` namespace. Tests use `Tsitsishvili\ElasticAudit\Tests\`; the test
  kit is `Tsitsishvili\ElasticAudit\Testing\` and comes from audit-core.
- Never rename config files or keys, `.env` variables, artisan commands, routes, route names or job classes.
- A change this driver needs from core (a contract method, a shared data object) goes to audit-core first and is
  tagged before `composer.json` raises its `tsitsishvili/audit-core` constraint. Do not copy core code here.
- Never commit a `path` repository in `composer.json`. For local work use the gitignored `composer.local.json`, a copy
  of `composer.json` with a path repository to `../audit-core`:

  ```bash
  COMPOSER=composer.local.json composer update
  ```

  Its lock, `composer.local.lock`, is gitignored too.
- Documentation of core features lives in audit-core. Link to it with absolute GitHub URLs; keep only this driver's
  facts (config, commands, indexes, APM storage) in this repository's [README.md](README.md). The guides are
  [AUDIT_LOGS.md](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md),
  [ACTIVITY_LOGS.md](https://github.com/tsitsishvili/audit-core/blob/main/ACTIVITY_LOGS.md),
  [MCP.md](https://github.com/tsitsishvili/audit-core/blob/main/MCP.md) and, for performance monitoring,
  [METRICS.md](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md).
- A breaking change gets its steps in [UPGRADE.md](UPGRADE.md). Follow [CONTRIBUTING.md](CONTRIBUTING.md),
  [CODING_STANDARDS.md](CODING_STANDARDS.md) and the threat model in [SECURITY.md](SECURITY.md).
- Never store raw secrets, tokens, passwords, full payment data or unredacted authorization headers, and never put SQL
  bindings, HTTP bodies, query strings, URL credentials or error messages in metric documents.
- Keep logging failures isolated from application behavior.

## Commands

Tests need PHP 8.4 or later.

```bash
composer test                       # phpunit
vendor/bin/phpunit --filter <name>  # single test
composer analyse                    # phpstan
composer format:test                # pint (composer format to fix)
```

With a disposable Elasticsearch cluster on port 9200:

```bash
ELASTICSEARCH_INTEGRATION=1 ELASTICSEARCH_URL=http://127.0.0.1:9200 \
    vendor/bin/phpunit tests/Integration/ElasticsearchSmokeTest.php
```

Add or update tests when changing commands, mappings, the store implementations, metrics or profiles, and update
[CHANGELOG.md](CHANGELOG.md) under `[Unreleased]` for every notable change.
