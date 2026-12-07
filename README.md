# Elastic Audit

[![Tests](https://github.com/tsitsishvili/elastic-audit/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/elastic-audit/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/elastic-audit)](https://packagist.org/packages/tsitsishvili/elastic-audit)
[![License](https://img.shields.io/packagist/l/tsitsishvili/elastic-audit)](LICENSE)

**Audit logs for the third-party API calls your Laravel app makes, with the secrets removed before anything is
stored.**

Logging an API call usually means logging everything in it: the bearer token, the card number, the customer's email.
Elastic Audit records those calls, and the webhooks you receive, in your own Elasticsearch, and redacts what should
never be kept before the log is even queued.

![A payment request as the application sent it, and the same request as Elastic Audit stored it](art/redaction.png)

## What you get

- **HTTP logs.** Outgoing requests to providers and incoming webhooks: request, response, status, timing, attempt, and
  the entity and trace each call belongs to.
- **Redaction before storage.** Headers and body fields are matched by name, so `Authorization`, `customer_email`,
  `billingEmail`, `card[number]` and `otp_code` never reach the queue or the index. See
  [Redaction Notes](AUDIT_LOGS.md#redaction-notes).
- **An activity trail.** Who changed what, with old and new values, from Eloquent models or your own domain events.
- **Traces and performance, optional.** One timeline for a request, its queries, outbound calls and queue jobs, plus
  transactions, spans and PHP profiles. See the [Metrics Guide](METRICS.md).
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

It fits when your application calls payment, shipping, messaging or similar APIs, you need to answer "what exactly did
we send, and what came back?" weeks later, and you already run Elasticsearch or are willing to.

Know these before you install:

- **It needs Elasticsearch** (8 or 9) and a queue worker. There is no database driver.
- **Redaction works by field name.** A secret inside free text, or under a key that does not look sensitive, is stored
  as it is. Add your own names with `redaction.block`. Bodies that are not JSON or form data are not stored at all by
  default, only a keyed hash of them.
- **Only calls made through the package are logged.** Laravel's `Http::pool()` and `batch()` bypass it.
- **It is not a tamper-proof ledger.** See the [Security Policy and Threat Model](SECURITY.md).

## How it is organised

The package has two independent subsystems that share one Elasticsearch connection:

- **Audit logs / HTTP logs** — outgoing third-party requests and incoming callbacks through the `HttpLog` facade and
  HTTP middleware.
- **Activity logs** — actor actions and Eloquent model changes through the `ActivityLog` facade and
  `ActivityLoggable` trait.

Each subsystem has its own config, Elasticsearch index/aliases, queue, console commands, and optional dashboard, so an
application can enable only what it needs. Both document types include the configured application identity and a
snapshotted execution origin (HTTP route/controller, queue job, scheduled task, Artisan command, or an explicit
manual origin).

Optional [application performance monitoring](METRICS.md) automatically captures transactions and spans for inbound
HTTP, SQL, queues, commands, scheduled tasks, outbound Laravel HTTP, Redis, cache, mail, and notifications. Searchable
timings use a dedicated metrics index; sampled Excimer/XHProf call stacks use a separate profiles index. A built-in
performance dashboard links transactions, traces, and profiles. The subsystem is disabled by default and excludes
request bodies, SQL bindings, query strings, message content, cache keys, Redis arguments, and error messages.

## Guides

- [Audit Logs Guide](AUDIT_LOGS.md) — third-party HTTP request/callback logging, redaction, sampling, dashboards, and
  Elasticsearch queries.
  - [Installation](AUDIT_LOGS.md#installation) · [Configuration reference](AUDIT_LOGS.md#configuration-reference) ·
    [Logging outgoing requests](AUDIT_LOGS.md#logging-outgoing-requests) ·
    [Logging incoming callbacks](AUDIT_LOGS.md#logging-incoming-callbacks) · [Dashboard](AUDIT_LOGS.md#dashboard) ·
    [Troubleshooting](AUDIT_LOGS.md#troubleshooting)
- [Activity Logs Guide](ACTIVITY_LOGS.md) — actor/entity activity logging, automatic Eloquent change capture, and the
  activity dashboard.
  - [Configuration](ACTIVITY_LOGS.md#activity-configuration) · [Manual logging](ACTIVITY_LOGS.md#manual-logging) ·
    [Automatic model logging](ACTIVITY_LOGS.md#automatic-model-logging-the-activityloggable-trait) ·
    [Dashboard](ACTIVITY_LOGS.md#activity-dashboard)
- [Metrics Guide](METRICS.md) — transactions/spans, W3C propagation, Excimer-first profiling, performance dashboard,
  security, separate metrics/profile indices, queues, and retention.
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

```bash
composer require tsitsishvili/elastic-audit:^6.0
php artisan elastic-audit:install
```

The installer shows a checklist of features (activity logs, HTTP logs, metrics, profiles, MCP), pre-ticked with what is
already on. Skip it with `--all` or `--activity`, `--http`, `--metrics`, `--profiles`, `--mcp`; a non-interactive run
needs one of them. It publishes the config files and enum stubs, writes `.env` and `.env.example`, and, unless you pass
`--no-elasticsearch`, creates the lifecycle policy and the missing indexes. It never overwrites an existing config file
and never rolls an existing index over. Running it again adds features, and unticking one switches it off (config,
indexes and data are kept). It ends with what is left to do: the queue worker, dashboard and MCP authorisation.

### Manual setup

1. Publish the config files and enum stubs (see [Publish Configuration](AUDIT_LOGS.md#publish-configuration)):

    ```bash
    php artisan vendor:publish --tag=elastic-audit
    ```

   To publish one feature, use `elastic-audit-elasticsearch`, `elastic-audit-activity`, `elastic-audit-http`,
   `elastic-audit-metrics` or `elastic-audit-mcp`.

2. Give every application a stable, unique `APP_NAME`, configure Elasticsearch, and enable the subsystem you need in
   `.env`
   (see [Environment Variables](AUDIT_LOGS.md#environment-variables) and
   [Register Application Enums](AUDIT_LOGS.md#register-application-enums)).
3. Install the lifecycle policy, then create the Elasticsearch indices and aliases
   ([HTTP](AUDIT_LOGS.md#create-elasticsearch-index) · [Activity](ACTIVITY_LOGS.md#create-the-activity-index)):

    ```bash
    php artisan elastic-audit:lifecycle-policy
    php artisan http-logs:create-index              # when HTTP logs are enabled
    php artisan activity-logs:create-index          # when activity logs are enabled
    php artisan elastic-audit:metrics:create-index  # when metrics are enabled
    php artisan elastic-audit:profiles:create-index # when profiles are enabled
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
or a context's `retainForever: true` for documents, and disable `log_elasticsearch.lifecycle.delete_enabled` to keep
rolled-over indexes. See [Lifecycle, Rollover, and Health](AUDIT_LOGS.md#lifecycle-rollover-and-health).

HTTP capture is bounded to 1 MB by default; larger bodies are headers-only, and bodies that cannot be key-redacted
(such as XML or plain text) default to hash-only metadata. Successful incoming callbacks are queued after the response
is sent, while activity jobs wait for the surrounding database transaction to commit. Review the upgrade guide before
moving an existing installation to this release line.

## Requirements

- PHP `^8.2`
- Laravel `^12.0 || ^13.0`
- Elasticsearch PHP client `^8.5 || ^9.0`
- A queue worker, because audit logs and enabled metrics are indexed through queued jobs

Continuous profiles additionally require `ext-excimer` (recommended) or `ext-xhprof`; metrics and tracing work without
either profiling extension.

## AI Agents

Elastic Audit ships package-owned agent resources that teach coding agents how to configure the package, use its HTTP
and activity APIs, preserve trusted audit metadata, apply redaction, and verify queued logging without a live
Elasticsearch cluster. They work with or without [Laravel Boost](https://laravel.com/docs/boost).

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

Select `tsitsishvili/elastic-audit (guidelines, skills)` when prompted.

> Discovery requires `tsitsishvili/elastic-audit` to be a direct entry in the application's `composer.json`. Boost does
> not scan transitive dependencies.

### Without Laravel Boost

Every agent resource is plain Markdown, so no tooling is required. Either point the agent at the guide in place:

```
vendor/tsitsishvili/elastic-audit/AGENTS.md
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
    "tsitsishvili/elastic-audit": "^6.0"
  }
}
```

Breaking changes and the steps they need are in the [Upgrade Guide](UPGRADE.md).
