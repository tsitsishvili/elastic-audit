# Contributing

This package is shared by internal Laravel applications. Keep changes small, explicit, and backward-compatible unless a major version is planned.

Before contributing, read the [Coding Standards](CODING_STANDARDS.md).

## About this repository

`tsitsishvili/elastic-audit` is the Elasticsearch storage driver of Elastic Audit. It provides the Elasticsearch
metrics and profile store behind audit-core's application performance monitoring. The logging API, redaction, queued
writes, dashboards, MCP server, installer, health command and the test kit live in
[`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core); the database driver is
[`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database) and the file driver is
[`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file). Each is its own repository.

- A change the driver needs from core, such as a new contract method or a shared data object, goes to audit-core first
  and is tagged before this repository raises its `tsitsishvili/audit-core` constraint.
- Every class keeps the `Tsitsishvili\ElasticAudit\` namespace, whichever repository holds it.
- Documentation of core features (logging, redaction, dashboards, MCP, performance monitoring) belongs in audit-core:
  its [README](https://github.com/tsitsishvili/audit-core/blob/main/README.md) and guides. Link to it with absolute
  GitHub URLs. This repository's [README](README.md) holds the Elasticsearch facts, and [UPGRADE.md](UPGRADE.md) the
  steps of every breaking change.

## Local Setup

Composer lock files are intentionally not committed for this library. Confirm the active PHP binary first, then resolve
dependencies for that runtime:

```bash
php -v
composer update
```

If multiple PHP versions are installed, invoke Composer through the intended binary. For example, a Homebrew PHP 8.4
installation may use:

```bash
/opt/homebrew/opt/php@8.4/bin/php /usr/local/bin/composer update
```

To work against a local checkout of audit-core instead of its tag, keep a gitignored `composer.local.json`: a copy of
`composer.json` with a path repository for the sibling checkout, never committed.

```json
"repositories": [{"type": "path", "url": "../audit-core", "options": {"symlink": true, "versions": {"tsitsishvili/audit-core": "1.2.x-dev"}}}]
```

The `versions` option is needed because a checkout on a topic branch reads as `dev-<branch>`, which does not satisfy
`^1.2`.

```bash
COMPOSER=composer.local.json composer update
```

Its lock, `composer.local.lock`, is gitignored too.

Do not reuse a `vendor/` directory resolved by a newer PHP version when testing an older runtime. Either resolve
dependencies again with that runtime or use a clean container.

Validate Composer metadata:

```bash
composer validate --no-check-publish
composer audit --no-dev
composer analyse
composer format:test
```

Run the package tests after a test runner is configured (see
[Development / Testing](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#development--testing)):

```bash
composer test
```

With a disposable Elasticsearch cluster listening on port 9200, run the real integration smoke test:

```bash
ELASTICSEARCH_INTEGRATION=1 ELASTICSEARCH_URL=http://127.0.0.1:9200 \
    vendor/bin/phpunit tests/Integration/ElasticsearchSmokeTest.php
```

The tests of core, and the dashboard assets, are in audit-core; this repository has no frontend build.

## Development Guidelines

- Preserve the public API unless the change is released as a new major version.
- Keep logging failures isolated from application/provider behavior.
- Never store raw secrets, tokens, passwords, full payment data, or unredacted authorization headers.
- Do not resolve trusted log metadata from user-controlled request input.
- Keep config keys backward-compatible when possible.
- Add or update tests when changing logging behavior, redaction behavior, queue behavior, commands, or Elasticsearch mappings.
- Update [`README.md`](README.md) when installation, configuration, or usage changes.
- Update [`CHANGELOG.md`](CHANGELOG.md) for every notable change.

## Versioning

Use Git tags as Composer versions.

```bash
git tag v1.0.0
git push origin v1.0.0
```

Version rules:

- `PATCH`, for example `v1.0.1`: bug fixes only.
- `MINOR`, for example `v1.1.0`: backward-compatible features.
- `MAJOR`, for example `v2.0.0`: breaking changes.

Breaking changes include:

- Removing or renaming public classes, methods, config keys, commands, or contracts.
- Changing enum contract expectations.
- Changing indexed document shape in a way that breaks existing dashboards or queries.
- Changing queue behavior in a way consuming applications must adapt to.
- Changing redaction behavior in a way that affects security assumptions.

### Branch Policy

- `main` is the source of the latest stable release and must remain releasable.
- Use short-lived topic branches for features and fixes.
- Keep `vN.x` branches only when an older major is receiving intentional backports.
- Do not use a permanent `dev` branch as an integration branch; it obscures which line is releasable.
- Tag releases from `main`. Backport tags may be created from the corresponding supported maintenance branch.

## Release Checklist

Before tagging a release:

- Confirm the package installs in a consuming Laravel application.
- Run Composer validation.
- Run the runtime dependency audit.
- Run tests.
- Run static analysis and the formatting check.
- Run the PHP compatibility matrix and the Elasticsearch 8/9 smoke matrix.
- Review redaction-sensitive changes carefully.
- Update `CHANGELOG.md`.
- Commit the release changes.
- Tag the release with a SemVer tag, for example `v1.0.0`.
- Push the tag to GitHub.

## Pull Request Checklist

Before requesting review:

- The change is scoped to one behavior or feature.
- Tests were added or updated when behavior changed.
- Documentation was updated when usage changed.
- `CHANGELOG.md` includes the change under `[Unreleased]`.
- No generated dependencies, IDE files, local env files, or logs are included.
- No secrets or real provider payloads are included in code, tests, or docs.
