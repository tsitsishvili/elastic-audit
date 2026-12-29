# Upgrade Guide

This document lists notable behavior changes and any steps required when upgrading. For the full list of changes see the
[Changelog](CHANGELOG.md). Since 7.0 the core has its own repository and
[changelog](https://github.com/tsitsishvili/audit-core/blob/main/CHANGELOG.md); the [README](README.md#packages) lists
the packages.

Changes are tagged by **likelihood of impact** so you can quickly find what affects you.

## Upgrading from 7.0 to 7.1

7.1.0 is a minor release, so an existing `^7.0` constraint picks it up. It requires `tsitsishvili/audit-core` ^1.4, which
conflicts with `tsitsishvili/audit-database` below 1.3 and `tsitsishvili/audit-file` below 1.2, so update every Elastic
Audit package you have installed in one command. Leave out the drivers you do not use:

```bash
composer update tsitsishvili/audit-core tsitsishvili/elastic-audit tsitsishvili/audit-database tsitsishvili/audit-file
```

HTTP and activity log entries gain `source.app`, `source.runtime` and `source.name`, and both mappings are strict, so an
index created by 7.0 rejects the new entries.

### High impact: roll the write indexes over before the new code runs

This affects every application that stores HTTP logs or activity logs in Elasticsearch.

1. From a release that already holds the new code, and before traffic or workers switch to it, run the command of each
   log you use, then the health check:

   ```bash
   php artisan http-logs:create-index       # when HTTP logs are used
   php artisan activity-logs:create-index   # when activity logs are used
   php artisan elastic-audit:health
   ```

   The create commands install the template and roll the write alias onto an index that accepts `source`. Existing
   indexes stay readable, and their entries show `—` for the source. Processes still on the old code can write to the
   new index during a staged deployment. The health command fails while a write index is still on the old schema
   version, and names the command to run.
2. Move the queue workers to the new code with or before the web processes. A worker on the old code cannot read any
   Elastic Audit job queued by the new code, whether it holds an HTTP log, an activity, metrics or a profile: the job
   lands in `failed_jobs`, and `php artisan queue:retry` recovers it after the worker is updated. This covers the
   workers of every queue these settings name: `HTTP_LOGS_QUEUE` (`http_logs.queue`), `ACTIVITY_LOGS_QUEUE`
   (`activity_logs.queue`), `ELASTIC_AUDIT_METRICS_QUEUE` (`elastic_audit_metrics.queue`) and
   `ELASTIC_AUDIT_PROFILES_QUEUE` (`elastic_audit_metrics.profiles.queue`).
3. Set `ELASTIC_AUDIT_SOURCE_APP` for each deployment, such as `api` or `admin`, and rebuild the config cache
   (`php artisan config:cache`). Without it the source name holds only the runtime, such as `queue`.

After a rollback of the code, jobs the new code already queued stay unreadable to the old workers. Retry them with
`php artisan queue:retry` once the new code is back.

### High impact: applications that share aliases or a queue

This affects you when several applications write to the same aliases, or run their jobs through the same queue.

- **Shared aliases.** Roll over once, from an application that already holds the new code. After that, an application
  still on 7.0 must not run `http-logs:create-index` or `activity-logs:create-index`: it would install the old template
  and roll the write alias onto an index with the old mapping, which rejects the entries of the upgraded applications.
  Its own `elastic-audit:health` reports the schema as incompatible after the rollover. That is expected until the
  application is upgraded, and it can keep writing meanwhile.
- **Shared queue.** Move every application's workers on that queue to the new code before the web processes or
  dispatchers of any application move to it. A 7.0 worker of one application cannot read a job queued by the new code
  of another.

### Medium impact: republish customized dashboard views

The dashboards show, filter and count the source. If you published the views, publish them again and apply your changes
again:

```bash
php artisan vendor:publish --tag=elastic-audit-views --force
```

## Upgrading from 6.x

7.0.0 is a major release: HTTP logs and activity logs can be stored in a database or in log files as well as in
Elasticsearch, and the package is now the Elasticsearch driver of a shared core,
[`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme). An existing `^6.0` constraint does not
pick it up. Require it with:

```bash
composer require tsitsishvili/elastic-audit:^7.0
```

This also installs `tsitsishvili/audit-core`, which now holds capture, redaction, the queued jobs, the dashboards, the
MCP server, the installer and the health command. **An application that keeps its logs in Elasticsearch needs no code
or config change.** Both subsystems stay on Elasticsearch until you set a driver. Config files and keys, `.env`
variables, artisan commands, route names, publish tags and class names are unchanged, and so are index names, aliases
and mappings, so no create-index or rollover run is required. Jobs queued by 6.x run under 7.0, and listeners for
`AuditOperationFailed` keep firing.

### Medium impact: republish customized dashboard views

The HTTP and activity overview pages now read summary objects from the storage driver instead of raw Elasticsearch
aggregations. Overview views published from 6.x read a `$metrics` variable that is no longer passed, so they show zeros
and empty charts. If you published the views, republish them and apply your changes again:

```bash
php artisan vendor:publish --tag=elastic-audit-views --force
```

The `elastic-audit-views` tag and the core provider publish every view, the performance dashboard's metrics views
included: they live in audit-core's `resources/views/metrics`. Applications that never published the views have
nothing to do. The performance overview view now receives an `$overview` object (a `MetricsOverview`) instead of
`$data`, so a published copy of the metrics views shows no data until you republish it.

### Medium impact: performance monitoring moved to audit-core

Capture, `config/elastic_audit_metrics.php`, the `Performance` facade, the Performance dashboard and trace search now
ship with audit-core; this package is the Elasticsearch metrics and profile store. Nothing changes for applications
that use the Elasticsearch driver: config keys, `.env` variables, commands, routes and job classes are as before. A
new setting, `ELASTIC_AUDIT_METRICS_DRIVER` (`elastic_audit_metrics.driver`, default `elasticsearch`), selects the
store; it is not `ELASTIC_AUDIT_PROFILES_DRIVER`, which picks the profiler extension. Performance monitoring is active
only when metrics are enabled and a store is registered. The Performance pages need that; trace search and the trace
page stay available whenever the dashboard is enabled. `elastic-audit:health` reports an error when metrics are
enabled without a store. The guide is audit-core's
[METRICS.md](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md).

The performance overview view now receives `$overview` instead of `$data`. If you published the metrics views,
republish them (`php artisan vendor:publish --tag=elastic-audit-views --force`) and apply your changes again.

### Medium impact: the MCP route picks its auth guard

Only applications that enabled the MCP server are affected. The default `elastic_audit_mcp.middleware` was
`['auth:api', 'throttle:60,1']`. In an application without an `api` guard, for example one that logs in with Sanctum,
every request to the route failed with `Auth guard [api] is not defined.` The default is now:

```php
'middleware' => [\Tsitsishvili\ElasticAudit\Http\Middleware\AuthenticateMcp::class, 'throttle:60,1'],
```

`AuthenticateMcp` uses the guard named by the new `ELASTIC_AUDIT_MCP_GUARD` setting (`elastic_audit_mcp.guard`), else
`api` when `config/auth.php` defines it, else `sanctum`. With none of them it refuses every request; it never lets one
through without a login. An application with an `api` guard keeps using it.

A `config/elastic_audit_mcp.php` published with 6.1.0 or 6.1.1 still lists `auth:api`. If the application has no
`api` guard, replace that entry with the line above, or name a guard it has, such as `auth:sanctum`. Run
`php artisan elastic-audit:health`: it now reports an MCP middleware guard that `config/auth.php` does not define.

### Low impact: `elastic-audit:install --mcp` alone no longer sets up Elasticsearch

The installer runs storage setup only for the features that store data: activity logs, HTTP logs, metrics and
profiles. A run with only `--mcp` used to create the lifecycle policy and report health; it now publishes the MCP config
and writes `.env` only. Run `php artisan elastic-audit:lifecycle-policy` and `php artisan elastic-audit:health` yourself
if a deploy script relied on that.

### Low impact: command output and skips

- `http-logs:prune` and `activity-logs:prune` print one line, `Deleted N records.`, instead of a line per retention
  value. On Elasticsearch they still prune the same documents and exit non-zero on the same failures. The Laravel log
  entries for each retention value remain, prefixed with the store's class name (`ElasticsearchHttpLogStore`,
  `ElasticsearchActivityLogStore`) instead of the command's.
- `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune` also print one `Deleted N records.` line, with no
  per-retention lines, and report a failure with a different message (`Failed to prune metrics: <error>` or
  `Failed to prune profiles: <error>`).
- `http-logs:create-index`, `activity-logs:create-index`, `http-logs:rollover` and `activity-logs:rollover` print that
  there is no Elasticsearch index and exit 0 when their subsystem uses another driver.
  `elastic-audit:lifecycle-policy` does the same when no enabled subsystem stores logs in Elasticsearch and metrics are
  off; it used to create the policy regardless.
- `elastic-audit:health` adds one line per enabled subsystem naming its driver, such as `HTTP logs:
  driver=elasticsearch.`, and fails when no installed package provides that driver.

### Low impact: dashboard error message

The HTTP and activity dashboards say "Failed to query the audit log store. Check the application log for details."
instead of "Failed to query Elasticsearch. …" when the store cannot be read, and so does a trace page when its HTTP or
activity rows cannot be read. The rest of the performance dashboard keeps its wording, and the notice is labelled
"Storage error:" instead of "Elasticsearch error:".

### Low impact: Laravel Boost guidelines and skill

Applications using Laravel Boost lose the core guideline and the `elastic-audit-development` skill until
`tsitsishvili/audit-core` is a direct dependency: 6.x shipped them itself, and Boost reads only direct entries in
`composer.json`, not transitive dependencies. Require it, then pick the resources up again:

```bash
composer require tsitsishvili/audit-core
php artisan boost:update --discover
```

### Optional: store a subsystem in a database

The database driver is a separate package, `tsitsishvili/audit-database`, for MySQL 8+, MariaDB 10.6+, PostgreSQL 13+
or SQLite 3.35+. Elasticsearch stays the recommended store for high volume. To move HTTP logs, activity logs or both,
first install it next to this package: `composer require tsitsishvili/audit-database:^1.1`. Then:

1. Set the driver in `.env`, and point `AUDIT_DB_CONNECTION` at a dedicated connection from `config/database.php`, so
   audit writes never share the application's transactions or load. Without it, the tables go on the default
   connection.

    ```dotenv
    HTTP_LOGS_DRIVER=database
    ACTIVITY_LOGS_DRIVER=database
    AUDIT_DB_CONNECTION=audit
    ```

2. Publish the config and the migrations once, then run them:

    ```bash
    php artisan vendor:publish --tag=elastic-audit-database
    php artisan migrate
    ```

3. Schedule pruning daily. A database has no lifecycle policy, so nothing else deletes expired rows:

    ```php
    Schedule::command('http-logs:prune')->daily();
    Schedule::command('activity-logs:prune')->daily();
    ```

4. Restart the queue workers (`php artisan queue:restart`) and run `php artisan elastic-audit:health`.

`php artisan elastic-audit:install --http --http-driver=database` (or `--activity --activity-driver=database`) does
steps 1 and 2 for a subsystem, apart from `AUDIT_DB_CONNECTION`, and asks before it runs the migrations. Existing
records stay in Elasticsearch: nothing is copied between stores, and the dashboards and MCP tools read only the
subsystem's current driver. See [Database Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-storage) for how the driver differs from
Elasticsearch.

**Performance data.** Performance monitoring (metrics, profiles and the spans on the trace page) needs a metrics store.
At 7.0 only this package had one. With audit-core 1.5, audit-database 1.4.0 and audit-file 1.3.0 have one too; see
[Where performance data is stored](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#where-performance-data-is-stored).

An application that stores both subsystems in a database and does not use performance monitoring can replace
`tsitsishvili/elastic-audit` with `tsitsishvili/audit-database:^1.1`, which leaves out the Elasticsearch client (the
two have their own version lines). The Elasticsearch commands (`*:create-index`, `*:rollover`,
`elastic-audit:lifecycle-policy`) go with it, so remove them from deploy scripts first.

### Optional: store a subsystem in log files

The file driver is a third package, [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme). It
stores logs in daily JSON Lines files and suits a small application on one server, not a high volume. Install it next to
this package with `composer require tsitsishvili/audit-file`, set `HTTP_LOGS_DRIVER=file` or
`ACTIVITY_LOGS_DRIVER=file`, schedule the same two prune commands daily, restart the queue workers and run
`php artisan elastic-audit:health`. `php artisan elastic-audit:install --http --http-driver=file` does the setup for a
subsystem. As with the database driver, existing records stay in Elasticsearch. See
[File Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#file-storage) for the files and the
driver's limits.

## Upgrading from 6.1.2

6.1.3 is a patch release, so an existing `^6.0` constraint picks it up with
`composer update tsitsishvili/elastic-audit`. Only applications that enabled performance monitoring
(`ELASTIC_AUDIT_METRICS_ENABLED=true`) are affected. No default or mapping changed, so no create-index or rollover run
is required.

### Medium impact: scheduled task fingerprints change

`scheduler.fingerprint` was a plain SHA-256 of the task's description or command, which anyone reading the metrics
could use to confirm a guess at a command holding a secret. It is now an HMAC under a key derived from `APP_KEY`, so
every scheduled task gets a new fingerprint. Do not compare fingerprints across the upgrade or across an `APP_KEY`
rotation. No fingerprint is stored when `APP_KEY` is empty.

### Low impact: some query statements keep only their first keyword

When a statement's literals end in different places depending on whether the database treats a backslash as an
escape, `db.statement` now keeps only the leading keyword (for example `UPDATE`) and `db.fingerprint` is taken from
it, so those statements group together. On MySQL this needs a backslash right before a quote in an inline literal and
a connection that configures neither `modes` nor `strict` (Laravel's default `config/database.php` sets `strict`). On
PostgreSQL, whose `standard_conforming_strings` setting the package cannot see, the backslash before a quote is enough.
Laravel binds values, so such inline literals are rare. A connection whose `modes` include `NO_BACKSLASH_ESCAPES` now
has its literals read that way.

### Low impact: more outbound path segments become `{id}`

Outbound request paths (`http.path`, and the span name `METHOD host/path`) now also replace random-looking letters
without digits, segments shorter than eight characters that mix letters and digits, and dates with `{id}`, and drop
`;` matrix parameters. Short names with one number (`v2`, `oauth2`, `i18n`) and camelCase method names are kept. The
same endpoint can group under a different name before and after the upgrade.

## Upgrading from 6.0.0

6.1.0 is a minor release, so an existing `^6.0` constraint picks it up with
`composer update tsitsishvili/elastic-audit`. No default or mapping changed, so no create-index or rollover run is
required.

### Optional: MCP server

The read-only MCP server is off by default and is not registered unless `laravel/mcp` is installed and
`ELASTIC_AUDIT_MCP_ENABLED=true`. Read [MCP.md](https://github.com/tsitsishvili/audit-core/blob/main/MCP.md) before turning it on: tool results are sent to the AI vendor
behind the assistant.

## Upgrading from 5.3.1

6.0.0 is a major release: it changes defaults and what is stored, so an existing `^5.0` constraint does not pick it
up. Require it once the items below are handled:

```bash
composer require tsitsishvili/elastic-audit:^6.0
```

No mapping changed, so no create-index or rollover run is required.

### High impact: the logs cluster defaults to `https`

`LOG_ELASTICSEARCH_SCHEME` now defaults to `https`, and a host entry without a `scheme` is treated as `https`. An
application that relied on the old default and reaches its cluster over plain HTTP stops connecting until it sets:

```dotenv
LOG_ELASTICSEARCH_SCHEME=http
```

`php artisan elastic-audit:health` notes when a username or API key is sent over plain HTTP.

### High impact: queued jobs are encrypted

`LogHttpRequestJob`, `LogHttpRequestBatchJob`, `LogActivityJob`, `LogActivityBatchJob`, `LogMetricBatchJob` and
`LogProfileJob` implement `ShouldBeEncrypted`.

- Every process that dispatches these jobs and every worker that runs them must use the same `APP_KEY`. A worker with
  a different key fails the job with a decryption error.
- Without an `APP_KEY` a job cannot be queued. The event is dropped and reported through `AuditOperationFailed`; the
  request or model operation that triggered it is not affected.
- Jobs queued by 5.x are stored in clear text and still run after the upgrade, and 5.x workers can run jobs queued by
  the new version, so applications and workers can be deployed in either order.

### High impact: payment bodies are not stored by default

`payment_body_mode` defaults to `metadata`: for providers listed in `payment_provider_values`, only method, URL, status
and redacted headers are stored. A missing or unknown value is also treated as `metadata`. To keep storing key-redacted
payment bodies:

```dotenv
HTTP_LOGS_PAYMENT_BODY_MODE=preview
```

### Medium impact: more header and body names are redacted

- Personal-data and card-data words match in any position of a key instead of only as the whole key: `email`, `phone`,
  `telephone`, `msisdn`, `iban`, `pan`, `cvv`, `cvc`, `otp`, `card_number`, `card_no`, `credit_card`, `cardholder`,
  `card_expiry`, `security_code`, `sms_code`, `verification_code`, `pin_code`, `personal_number`, `national_id`,
  `passport_number`, `mobile_number` and close variants. `customer_email`, `billingEmail`, `contact_phone` and
  `credit_card_number` are now redacted. A flag such as `email_verified` or `phone_confirmed` is redacted too.
- `pin` matches as the final word of a key (`new_pin`, `card_pin`); `pin_until` and `pin_type` stay visible.
- The whole keys `card`, `hash`, `checksum` and `sign` are redacted. A `card` object is replaced with `[REDACTED]`
  together with everything inside it, including non-secret fields such as `card.brand`.
- The headers `Authentication`, `X-Authentication`, `Sign`, `X-Sign` and any header containing the word `session`
  (`X-Session-Id`) are redacted.

The same key rules apply to activity `changes` and `metadata`. If a dashboard or external query relied on one of these
values being visible, add the name to `http_logs.redaction.headers.allow`, `http_logs.redaction.body.allow` or
`activity_logs.redaction.allow`. Documents indexed before the upgrade are not rewritten: values the old rules missed
remain in clear text in existing documents, so consider pruning those.

### Medium impact: `ActivityLoggable` masks hidden and encrypted attributes

Attributes listed in a model's `$hidden` and attributes with an encrypted cast are recorded as
`{old: "[REDACTED]", new: "[REDACTED]"}`. The event still shows that the attribute changed. To keep logging one, list
it in `$activityLogOnly`; an encrypted attribute is then logged as its stored ciphertext, as before.

### Medium impact: `deleted` and `force_deleted` events record the row

`changes` on these events was an empty list. It now holds `{field: {old: <stored value>, new: null}}` for every logged
attribute, so a deletion shows what was removed. Values are the raw stored ones, and `$activityLogOnly`,
`$activityLogExcept`, hidden / encrypted masking and key redaction apply. Activity documents for deletions grow by the
size of the row; exclude large columns with `$activityLogExcept`. Code that reads these events and expects an empty
`changes` needs updating.

### Medium impact: undecodable bodies store a keyed hash

A body that cannot be key-redacted (XML, plain text, scalar JSON) stores `body_hash` as `hmac-sha256:…`, keyed from
`APP_KEY`, instead of `sha256:…`. Do not compare hashes across the upgrade or across an `APP_KEY` rotation. No hash is
stored when `APP_KEY` is empty. Hashes of decoded, redacted bodies are unchanged.

### Low impact: dashboards refuse cross-site framing

Dashboard pages send `X-Frame-Options: SAMEORIGIN`. A dashboard embedded in a page on another origin stops loading
there. To allow it, add a middleware to `dashboard.middleware` that sets the header itself; a response that already
carries `X-Frame-Options` keeps its value.

## Upgrading from 5.3.0

5.3.1 is a patch release, so an existing `^5.0` constraint picks it up with
`composer update tsitsishvili/elastic-audit`. No mapping changed, so no create-index or rollover run is required.

### Medium impact: names written without separators are redacted

Incoming header names arrive lowercased, so `X-CSRFToken` reached the redactor as `x-csrftoken` and was stored in clear
text. Names without a word boundary are now matched too:

- `password`, `passwd`, `passphrase`, `passcode`, `signature`, `hmac`, `credential`, `authorization` and `secret`
  anywhere in a header name or body key, such as `x-secretkey` and `userpasswordhash`. `secretary` and `passwordless`
  stay visible;
- `token` at the end of a header name or body key, such as `x-csrftoken` and `csrfmiddlewaretoken`. `token_type` stays
  visible;
- a header ending in `auth` or `key`, such as `x-userauth` and `x-accesskey`;
- an exact body key written without separators, such as `cardnumber`, `dateofbirth` and `privatekey`.

The same key rules apply to activity `changes` and `metadata`. If a dashboard or external query relied on one of these
values being visible, add the name to `http_logs.redaction.headers.allow`, `http_logs.redaction.body.allow` or
`activity_logs.redaction.allow`. Documents indexed before the upgrade are not rewritten.

## Upgrading from 5.2.0

5.3.0 is a minor release, so an existing `^5.0` constraint picks it up with
`composer update tsitsishvili/elastic-audit`. No strict mapping changed, so no create-index or rollover run is
required. The items below are behavior changes to check.

### Medium impact: more header and body names are redacted

Redaction now also catches:

- any header whose name contains the word `auth`, such as `X-Auth-User`, plus the `php-auth-user`, `php-auth-pw` and
  `php-auth-digest` headers Symfony adds to a request that carries Basic or Digest credentials;
- acronym camelCase names such as `DBPassword`, `APISecret` and `X-CSRFToken`;
- numbered names such as `password1`, `cvv2` and `phone2`.

The same key rules apply to activity `changes` and `metadata`. If a dashboard or external query relied on one of these
values being visible, add the name to `http_logs.redaction.headers.allow`, `http_logs.redaction.body.allow` or
`activity_logs.redaction.allow`. Documents indexed before the upgrade are not rewritten: a webhook endpoint that
receives Basic or Digest credentials has them stored in clear text in its existing HTTP log documents, so consider
pruning those.

### Medium impact: stored HTTP bodies and `body_hash` values changed

- Redacted bodies are re-encoded without escaping non-ASCII text or slashes. `response.body_preview` now reads
  `{"url":"https://a.test/x"}` instead of `{"url":"https:\/\/a.test\/x"}`, and non-ASCII text no longer counts
  sixfold against `body_max_bytes`. Because the hash is taken from the re-encoded body, `body_hash` for a body containing
  either differs from the hash written before the upgrade. Do not compare hashes across it.
- Integers too large for PHP are stored as strings instead of rounded floats.
- A body sent with a form `Content-Type` is decoded as JSON when it is JSON. When it is neither JSON nor `key=value`
  pairs, or has more fields than PHP's `max_input_vars`, only its hash is stored, as for any other undecodable body.
  `HTTP_LOGS_UNDECODABLE_BODY_MODE=preview` still stores such bodies in clear text.

### Medium impact: Vapor applications must exclude `vapor:work` from command metrics

Only when metrics are enabled on Laravel Vapor and `config/elastic_audit_metrics.php` is published. `vapor:work` runs
once per queue message, so recording it queues a new metrics job for every metrics job it delivers. The package default
now excludes it; a published config keeps its own list, so add it there:

```php
'capture' => [
    'commands' => [
        'exclude' => [
            // ...
            'vapor:work',
        ],
    ],
],
```

### Low impact: activity `changes.*.old` holds the stored value

`ActivityLoggable` used to pass an updated attribute's old value through the model's casts while recording the new
value as stored. Both sides are now the stored value. For an `encrypted` attribute this stops the decrypted old value
from being written; for other casts it changes the old value's form, for example `2026-01-01 10:00:00` instead of
`2026-01-01T10:00:00.000000Z` for a `datetime`, or the JSON string instead of the decoded array for an `array` cast.

### Low impact: metrics values that change meaning

- A scheduled command that exits non-zero is recorded with `outcome` `failure`. It used to be `success`, so failure
  counts for scheduled tasks rise after the upgrade.
- Function timings sampled by Excimer count time blocked in a query, HTTP call or sleep in full. Functions that wait
  on I/O report longer `app.function.profiled` durations than before, which shows as a step on the function statistics
  page for windows that span the upgrade.
- Spans recorded outside any transaction, such as queries in a service provider's `boot()`, are queued as one job when
  the application terminates instead of one job each. They reach Elasticsearch slightly later.
- A job run on the `sync` queue has the span that dispatched it as its `trace.parent_span_id`.
- A request with a missing or invalid `traceparent` no longer forwards the caller's `tracestate`.

### Low impact: dashboard behavior

- Setting `HTTP_LOGS_DASHBOARD_ENABLED`, `ACTIVITY_LOGS_DASHBOARD_ENABLED` or `ELASTIC_AUDIT_METRICS_DASHBOARD_ENABLED`
  to `0` now turns the routes off. Before, only `false` did; `0` hid the navigation link and left the routes answering.
- An array-valued `range`, `interval` or `sort` query parameter returns 400 instead of 500.
- The HTTP and activity log lists stop at the 10,000 rows Elasticsearch can page through.

### Low impact: profiles commands print the shared messages

`elastic-audit:profiles:create-index`, `:rollover` and `:prune` now share their implementation with the other
subsystems' commands and print the same lines. A script that parsed the profiles prune output, such as
`Deleted 3 profile documents with retention_days=30.`, needs the shared form: `Deleted 3 documents.`

### Low impact: dashboard assets rebuilt

Dashboard assets are rebuilt with Tailwind CSS 4.3.5, Chart.js 4.6.2 and Vite 8.4.0. Dashboards serve the copy bundled
with the package, so no action is needed unless the application serves a published static copy; refresh it with:

```bash
php artisan vendor:publish --tag=elastic-audit-assets --force
```

### Optional: Elasticsearch connection options

The connection can now use an API key, a private CA bundle, and connection and response timeouts. All are off by
default. A published `config/log_elasticsearch.php` picks up the new keys through config merging; set the variables to
use them:

```dotenv
LOG_ELASTICSEARCH_API_KEY=
LOG_ELASTICSEARCH_CA_BUNDLE=
LOG_ELASTICSEARCH_SSL_VERIFY=true
LOG_ELASTICSEARCH_CONNECT_TIMEOUT=
LOG_ELASTICSEARCH_TIMEOUT=
```

An API key replaces the username and password. Prune commands wait for the whole delete to finish, so leave
`LOG_ELASTICSEARCH_TIMEOUT` unset, or generous, for the process that runs them. Setting a timeout, a CA bundle or
`LOG_ELASTICSEARCH_SSL_VERIFY=false` makes the client use Guzzle instead of the HTTP client it would otherwise discover.

## Upgrading from 5.1.1

5.2.0 is a minor release, so an existing `^5.0` constraint picks it up with
`composer update tsitsishvili/elastic-audit`. No strict mapping changed, so no create-index run is required.

### Low impact: run each rollover command once to tidy the write aliases

Earlier versions attached each write alias with an explicit `is_write_index: true`. With that flag, Elasticsearch's
rollover API keeps the alias on the previous index (flagged `false`) instead of moving it, so `<prefix>_*_write` gained
one stale entry per generation. Elasticsearch copies the flag to every new generation, so this continues until the
flag is cleared once. Writes were never affected. Run the rollover command for each subsystem you use:

```bash
php artisan http-logs:rollover                # if HTTP logs are enabled
php artisan activity-logs:rollover            # if activity logs are enabled
php artisan elastic-audit:metrics:rollover    # if metrics are enabled
php artisan elastic-audit:profiles:rollover   # if profiles are enabled
php artisan elastic-audit:health
```

Each rollover command only rolls over when the configured conditions match. Every run, though, removes the write alias
from old indexes and clears the flag in one atomic aliases request, then lists the indexes it removed. Re-running
`*:create-index` does the same after its rollover. Until one of them has run, `elastic-audit:health` shows a
non-failing notice that the write alias still lists old indexes or still has the flag. After that no scheduled cleanup
is needed. Fresh installations need nothing.

### Low impact: scheduled closures record a `schedule` origin

Audit logs and metrics written inside a scheduled closure or job callback now record `execution.type` `schedule` with
no `execution.name`. Before, they recorded `console` / `schedule:run`. Update saved dashboard filters or external
queries that matched that pair. A scheduled Artisan command runs in its own process and is still recorded as `console`
with its command name.

### Low impact: audit timestamps have milliseconds

New HTTP and activity audit documents store `@timestamp` with millisecond precision in UTC, such as
`2026-10-26T17:50:51.123Z`, so they sit on the same timeline as metrics spans. Documents indexed before the upgrade keep
second precision (`2026-10-26T17:50:51Z`) and have no trace link to a metrics trace. No reindex or mapping change is
needed: the `date` mapping accepts both formats.

### Low impact: trace pages show HTTP and activity rows

After upgrading, viewers of the performance dashboard see HTTP log and activity rows on trace pages whenever the HTTP
or activity dashboard is enabled, uses the same `dashboard.middleware` as the performance dashboard, and the viewer
passes the `Dashboard::auth(...)` callback for that dashboard's path. The sidebar search looks up request and event IDs
under the same rule. To keep audit data from performance-only viewers, give those dashboards stricter
`dashboard.middleware`.

## Upgrading from 4.2.0

Require the new major release:

```bash
composer require tsitsishvili/elastic-audit:^5.0
```

5.0 adds optional application performance monitoring. HTTP and activity document schemas are unchanged, so existing
indexes keep working without a rollover.

### Medium impact: `elastic-audit:health --all` checks metrics and profiles aliases

`--all` checks aliases even for disabled subsystems, and it now covers the metrics and profiles indexes too. A deployment
that runs `elastic-audit:health --all` fails after upgrading until those aliases exist. Either provision them, even if
metrics stay disabled:

```bash
php artisan elastic-audit:metrics:create-index
php artisan elastic-audit:profiles:create-index
php artisan elastic-audit:health --all
```

or drop `--all` so health only checks enabled subsystems.

### Low impact: optional application performance metrics

Application metrics are disabled by default. To adopt automatic endpoint, completed-query, queue-job, Artisan-command,
and outbound Laravel HTTP timing, publish `config/elastic_audit_metrics.php` (shipped by audit-core), enable the master
switch, and provision the dedicated indexes:

```bash
php artisan elastic-audit:lifecycle-policy
php artisan elastic-audit:metrics:create-index
php artisan elastic-audit:profiles:create-index
php artisan elastic-audit:health
```

Sampled PHP profiles live in a separate strict index and require `ext-excimer` (recommended for continuous production
sampling) or modern `ext-xhprof`. Keep workers running for `ELASTIC_AUDIT_METRICS_QUEUE` and
`ELASTIC_AUDIT_PROFILES_QUEUE`. Review sampling, minimum-duration thresholds, SQL statements, outbound paths, schedule
descriptions, and source-path capture before enabling all operations in production. See
[Application Performance Monitoring](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md).

### Low impact: dashboard assets rebuilt

Dashboard assets are now built with Tailwind CSS 4 and Vite 8. Dashboards serve the copy bundled with the package, so no
action is needed unless the application serves a published static copy; refresh it with:

```bash
php artisan vendor:publish --tag=elastic-audit-assets --force
```

## Upgrading from 4.1.0

### High impact: roll over strict mappings for application and execution source

HTTP and activity documents now snapshot indexed `service.*` and `execution.*` fields before queue dispatch. Configure
a stable, unique name in every application that writes to shared aliases:

```dotenv
APP_NAME=billing-api
APP_ENV=production
```

The package uses Laravel's existing `app.name` and `app.env` configuration, so no additional package configuration is
required. HTTP and activity schema versions are now 5 and 4. Because both mappings use `dynamic: strict`, update the
templates and roll over each enabled write alias before new code starts dispatching:

```bash
php artisan http-logs:create-index       # when HTTP logs are enabled
php artisan activity-logs:create-index   # when activity logs are enabled
php artisan elastic-audit:health
```

Existing documents remain on the read aliases without source fields. Queued DTOs created before the upgrade remain
indexable with null source values. Pause queue workers while installing the package and rolling over the mappings; then
resume them after health succeeds. Do not use `vendor:publish --force` unless overwriting the application's existing
published configuration is intentional.

### Low impact: raw database writes remain explicit

Activity auditing does not use `DB::listen()` or attempt to infer model diffs from SQL. `ActivityLoggable` continues to
capture Eloquent lifecycle events only. Call `ActivityLog::record()` after raw SQL/query-builder writes and provide
meaningful before/after values, preferably within the surrounding transaction. Optional performance metrics may time
completed queries, but those measurements are not an activity audit trail.

### Low impact: update the Guzzle runtime dependency

The minimum `guzzlehttp/guzzle` version is now `7.15.2`, excluding earlier releases affected by the noncanonical-host
and cookie-domain security advisories disclosed in August 2026. Update Composer dependencies when installing this
release; applications pinned to `7.15.1` must allow the patch upgrade.

## Upgrading from 4.0.0 to 4.1.0

### Low impact: audit failures are now observable

Complete capture/preparation/queue-dispatch failures and indexing jobs that exhaust their retries now write a sanitized
application error and dispatch `Tsitsishvili\ElasticAudit\Events\AuditOperationFailed`. The event contains no raw
exception or audit payload. Existing application/provider behavior remains non-blocking, and applications that do not
listen for the event require no change.

### Low impact: health validates mappings and supports JSON

The health command now checks the current write-index and index-template mappings when the built-in Elasticsearch
client is used. Run the relevant create-index command if health reports an incompatible write mapping or template:

```bash
php artisan http-logs:create-index
php artisan activity-logs:create-index
php artisan elastic-audit:health
```

New indexes/templates include Elastic Audit schema metadata. Existing structurally compatible v4 mappings without that
metadata continue to pass. `php artisan elastic-audit:health --json` is available for deployment automation.

## Upgrading from 3.2.0

### High impact: review HTTP body capture and redaction defaults

Bodies that do not decode to a JSON or form key/value structure (for example XML/SOAP, plain text, and scalar JSON)
are no longer stored as raw previews by default. Because the package cannot redact them by field name,
`HTTP_LOGS_UNDECODABLE_BODY_MODE=metadata` stores only redacted headers and a `sha256:` hash of the raw body. Set the
mode to `preview` only for providers whose undecodable bodies are known to contain no secrets; it restores clear-text
storage.

Capture is also bounded by `HTTP_LOGS_BODY_CAPTURE_MAX_BYTES` (default 1 MB). Larger bodies are captured headers-only
without being decoded or hashed in memory. Empty, binary, streamed, unreadable, and multipart bodies likewise remain
headers-only. UTF-8 previews and truncation no longer split a multibyte character.

**What you need to do:** publish or add both new settings, review integrations that depend on XML/plain-text previews,
and run the health command after deployment:

```dotenv
HTTP_LOGS_BODY_CAPTURE_MAX_BYTES=1048576
HTTP_LOGS_UNDECODABLE_BODY_MODE=metadata
```

### Medium impact: successful callback capture runs after the response

`IncomingHttpLogMiddleware` now queues successful callbacks from its `terminate()` method after the response is sent.
Failed callbacks are still captured inline so exception class, sanitized message, and Symfony HTTP status are
preserved. Logging failures cannot replace a successful callback response or the handler's original exception.

Laravel's HTTP kernel calls terminable middleware automatically. Direct middleware unit tests that previously expected
a job immediately after `handle()` must call `terminate($request, $response)` before asserting dispatch.

### Medium impact: activity events wait for database commit

Single and batch activity jobs now implement Laravel's after-commit queue contract. An event emitted inside a database
transaction is dispatched only when that transaction commits; a rollback intentionally produces no activity document.
If an application uses activity logs as attempted-operation records, emit an explicit failure event outside the rolled
back transaction instead.

`ActivityLoggable` also suppresses the ordinary deleted event during a force delete, so a force-deleted model produces
one `{entity}.force_deleted` record instead of two records. Exceptions from custom actor/entity/metadata hooks are
isolated and can no longer prevent model persistence.

### Medium impact: Elasticsearch document ids are now raw ULIDs

HTTP and activity indexers now use each DTO's `event_id` ULID directly as Elasticsearch `_id`, replacing its SHA-256
hash. Queue retries remain idempotent, and separate HTTP calls sharing one correlation `request_id` remain distinct.
Update external tools that construct a hashed `_id`; querying by `event_id` continues to work across old and new
documents. Before deploying this change, drain or pause workers running the old package version: an ambiguous job first
indexed with the old hashed `_id` and replayed after the upgrade can otherwise create a second document under the raw
ULID `_id`.

### Medium impact: canonical index names and safer topology defaults

Newly published subsystem configs leave `index_alias` and `index_alias_write` as `null`. Package registration derives
them from one canonical `log_elasticsearch.index_prefix`; the lifecycle policy name is derived the same way when null.
Existing published non-empty values remain explicit overrides. The `APP_NAME` fallback is now slugged (`Example App`
becomes `example_app`), while invalid derived or explicitly configured alias names are rejected by health and
create-index commands.

The default replica count changes from `0` to `1` for new configurations. Keep or set
`LOG_ELASTICSEARCH_REPLICAS=0` only for an intentional single-node cluster. Re-running a create-index command with an
existing write alias now uses Elasticsearch rollover instead of manually moving the alias.

**What you need to do:** compare published config with the new defaults. Set existing aliases/policy to `null` if they
should follow a changed shared prefix, choose the replica count for the actual cluster topology, then run:

```bash
php artisan elastic-audit:lifecycle-policy
php artisan http-logs:create-index       # when HTTP logs are enabled
php artisan activity-logs:create-index   # when activity logs are enabled
php artisan elastic-audit:health
```

The plain health command validates enabled subsystems. Use `--all` only when aliases for disabled subsystems have also
been provisioned and should be checked.

### Low impact: sanitization and retention failures are stricter

Stored URLs now remove userinfo, query, and fragment components. URL-valued response headers and exception messages are
sanitized for URL secrets and common credential key/value forms, and diagnostic messages are capped at 2048 bytes.
Sensitive activity changes keep their `{old, new}` structure with both values redacted; malformed legacy diffs render
defensively in the dashboard. Dashboard failures show a generic message while the real Elasticsearch exception goes to
the application log.

Prune commands now composite-page all retention values and fail on timed-out searches, failed shards, version
conflicts, or partial delete failures. Treat a new non-zero scheduler/deploy result as incomplete retention work that
needs investigation, not as an empty data set.

### Low impact: dependency and distribution metadata are stricter

The package now declares `guzzlehttp/promises` and `psr/http-message` directly, requires
`guzzlehttp/guzzle ^7.15.1`, and drops the unused direct `guzzlehttp/psr7` requirement. Publishable `App\Enums`
templates moved outside the package PSR-4 source tree; the `vendor:publish` destination is unchanged. If the consuming
application locks an older Guzzle release, update dependencies while installing v4. CI now validates optimized strict
PSR-4 loading, PHP syntax, runtime advisories, and real Elasticsearch 8/9 operations.

### High impact: user and actor ids now support strings and UUIDs

`HttpLogContext::$userId` and `ActivityLogContext::$actorId` now accept `int|string|null`. The corresponding data DTOs
preserve the supplied PHP value, including UUIDs and other string identifiers. `ActivityLoggable` also preserves string
values returned by `Auth::id()` or an `activityActor()` override instead of discarding them.

Elasticsearch stores HTTP `user_id` and activity `actor.id` as keyword strings. Their mappings changed from `long` to
`keyword`, which Elasticsearch cannot apply to an existing field in place. The HTTP and activity document schema
versions are now 4 and 3 respectively.

**What you need to do:** before resuming queue workers or emitting string/UUID ids, create a new physical index for
each enabled subsystem so its write alias targets the new mapping:

```bash
php artisan http-logs:create-index       # when HTTP logs are enabled
php artisan activity-logs:create-index   # when activity logs are enabled
php artisan elastic-audit:health
```

Run only the create-index commands for enabled subsystems. Existing physical indices remain attached to the read alias
and keep their old numeric mapping. Reindex old documents and detach the old indices when all queries must see one
uniform field type. In particular, an activity dashboard UUID `actor_id` filter can fail or return partial results while
the read alias spans both the old `long` mapping and the new `keyword` mapping.

### Medium impact: retention defaults are configurable and validated

`HttpLogContext::forEntity()` and `ActivityLogContext::forActor()` now read `http_logs.retention_days` and
`activity_logs.retention_days` when no explicit value is supplied. Both defaults remain `360`. Finite values are now
validated against the Elasticsearch `short` mapping range (`1`–`32767`) instead of accepting values that cannot be
indexed safely.

The new `HTTP_LOGS_RETAIN_FOREVER` and `ACTIVITY_LOGS_RETAIN_FOREVER` settings make new documents permanent by default.
Individual contexts can pass `retainForever: true`; an explicit `retentionDays` overrides a permanent subsystem default,
but passing both options on the same context is invalid. Permanent documents store a null `retention_days` and are
ignored by prune commands.

ILM retention is independent. To keep permanent documents after rollover, set
`LOG_ELASTICSEARCH_LIFECYCLE_DELETE_ENABLED=false` and rerun:

```bash
php artisan elastic-audit:lifecycle-policy
php artisan elastic-audit:health
```

Disabling only the delete phase preserves rollover. Existing documents are not rewritten; pause pruning and migrate
their numeric `retention_days` values if historical data must also become permanent.

### Low impact: dashboard assets use same-origin URLs

Package-served CSS and JavaScript URLs are now root-relative. This prevents mixed-content failures when Laravel runs
behind a TLS-terminating proxy that does not forward the original request scheme. No application change is required.

## Upgrading from 3.1.1

### Low impact: agent resources are available

No action is required. The package now ships Laravel Boost guidelines, an `elastic-audit-development` Agent Skill, and
a standalone `AGENTS.md` guide. Nothing is enabled automatically and no runtime behavior changes.

As of 7.0 these resources ship in `tsitsishvili/audit-core` (guidelines, the `elastic-audit-development` skill and
`AGENTS.md`; see its [AGENTS.md](https://github.com/tsitsishvili/audit-core/blob/main/AGENTS.md)), and this package adds
an Elasticsearch guideline. Applications using Laravel Boost can run `php artisan boost:update --discover` and select
`tsitsishvili/audit-core (guidelines, skills)`; Boost does not scan transitive dependencies, so require
`tsitsishvili/audit-core` directly if only a driver is in `composer.json`. Applications not using Boost can read
`vendor/tsitsishvili/audit-core/AGENTS.md` directly, or run:

```bash
php artisan vendor:publish --tag=elastic-audit-ai
```

If you publish that tag **and** use Laravel Boost, Boost treats the published `.ai/skills/elastic-audit-development`
copy as a user-owned skill and prefers it over the package's own copy. Refresh it with `--force` after upgrades, or
remove it and let Boost read the skill from the package.

## Upgrading from 3.1.0

### Low impact: dashboard asset publishing is optional

No action is required. Dashboard CSS and JavaScript are now served automatically from the Composer package through a
manifest-allowlisted route. Existing files under `public/vendor/elastic-audit` remain compatible and may be kept for
direct web-server or CDN delivery.

## Upgrading from 3.0.3

### Medium impact: dashboard assets are now local

The HTTP and activity dashboards no longer load Tailwind CSS, Alpine.js, or Chart.js from third-party CDNs. Current
package versions serve the bundled assets automatically, so publishing is not required. A static copy remains optional:

```bash
php artisan vendor:publish --tag=elastic-audit-assets --force
```

New installations that run `php artisan vendor:publish --tag=elastic-audit` also receive this static copy.

## Upgrading from 2.x to 3.x

### High impact: lifecycle is now the default retention path

Newly published `log_elasticsearch.php` configs default `LOG_ELASTICSEARCH_LIFECYCLE_ENABLED=true` and
`LOG_ELASTICSEARCH_LIFECYCLE_DELETE_AFTER=360d`. New indexes created with lifecycle enabled receive ILM rollover/delete
settings. The prune commands remain available when ILM is disabled, when you need per-document `retention_days`, or as
a manual cleanup fallback.

**What you need to do:** run `php artisan elastic-audit:lifecycle-policy` before creating new HTTP/activity indexes.
If your cluster does not support ILM or you intentionally rely on prune commands, set
`LOG_ELASTICSEARCH_LIFECYCLE_ENABLED=false` and continue scheduling `http-logs:prune` / `activity-logs:prune`.

### Medium impact: health checks are stricter

`elastic-audit:health` now fails when enabled HTTP logs have missing/invalid enum classes, when log job retry settings
are invalid, or when lifecycle is enabled without rollover/delete configuration.

**What you need to do:** add the health command to deploy checks after publishing config. Register valid
`http_logs.enums.*` classes if HTTP logging is enabled.

### Low impact: log job retry settings are configurable

HTTP and activity jobs now read attempts, backoff, timeout, and batch timeout from config. Defaults match previous
behavior: `tries=3`, `backoff=10,30,120`, single job timeout `30`, batch job timeout `60`.

**What you need to do:** usually nothing. Tune `HTTP_LOGS_JOB_*` or `ACTIVITY_LOGS_JOB_*` env values if your
Elasticsearch cluster needs longer indexing timeouts or different retry pacing.

### Low impact: HTTP enum contracts now use BackedEnum values directly

`ProviderContract`, `EventTypeContract`, and `EntityTypeContract` now extend PHP's `BackedEnum` and no longer require a
`getValue()` method. The package reads enum `->value` directly.

**What you need to do:** if your application enums already define `getValue()`, they can keep it. New enums only need
to be string-backed enums implementing the package contract. Non-enum classes can no longer implement these contracts.

### Medium impact: prune commands now fail loudly

`http-logs:prune` and `activity-logs:prune` now return a non-zero exit code when Elasticsearch cannot fetch
`retention_days` buckets or a `delete_by_query` operation fails. Previously those failures were logged but the command
could still exit successfully.

**What you need to do:** if these commands are scheduled in CI, cron, or a deploy pipeline, treat a failure as a real
retention problem and inspect the command output/application logs.

### Medium impact: HTTP log document IDs changed

HTTP log indexing now uses `event_id` as the Elasticsearch document id. This prevents separate provider calls with the
same correlation `request_id` from overwriting each other.

**What you need to do:** usually nothing. Existing documents remain unchanged. If you have external tooling that
derived Elasticsearch ids from `request_id|attempt`, update it to use `event_id`.

### Low impact: enum config defaults are now null

The default `http_logs.enums.*` config values are now `null`, matching the documentation. Missing or invalid enum
classes make incoming callback logging skip the event instead of throwing.

**What you need to do:** published configs should explicitly register your application enum classes if you use
`IncomingHttpLogMiddleware`.

### Low impact: lifecycle policy command works with Elasticsearch PHP v9

`elastic-audit:lifecycle-policy` now sends the ILM policy name using the Elasticsearch client's required `policy`
parameter. The command can be run while `LOG_ELASTICSEARCH_LIFECYCLE_ENABLED=false`; it will warn, but still creates or
updates the policy. New indexes only use the policy when lifecycle is enabled before index creation.

**What you need to do:** update the package in CI/tester repositories that failed with `The parameter policy is
required`, then rerun `php artisan elastic-audit:lifecycle-policy`.

## Upgrading from 1.0.0

### High impact: more data is redacted from logs

Redaction was expanded and made smarter. Fields that previously appeared in your logs may now
be stored as `[REDACTED]`:

- **Headers** are matched as whole words (after `camelCase`/`kebab-case` normalization) instead of
  an exact allow-list, so vendor-prefixed/suffixed headers are now redacted — e.g. `x-ads-signature`,
  `postman-token`, `x-csrf-token`, `x-client-secret`, `x-api-key`, `idempotency-key`.
- **Request/response bodies** now redact `username` and related credential keys (`user_name`, `login`,
  `pwd`, `passwd`, `passphrase`, `pin`, `otp`), plus compound keys via word matching such as
  `password_confirmation`, `webhook_secret`, `csrf_token`, and `webhook_signature`.
- **Activity logs** now redact the `changes` and `metadata` maps by key name. Previously these were
  stored verbatim, so a model's `password`/`email` attribute diffs reached Elasticsearch in clear text;
  they are now redacted.

**What you need to do:** usually nothing — this is a security improvement. Only **new** documents are
affected; existing indexed documents are untouched. If you depend on a specific field staying visible,
add it to the relevant `allow` list (see below).

> Word matching is precise: built-in words only match on word boundaries (`key` does not match `monkey`
> or `keyword`), and `token`/`key` match only as the final word (`access_token` is redacted, but the
> non-secret `token_type` is kept). See [Redaction Notes](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#redaction-notes).

### New, optional: configurable redaction

You can now tune redaction per surface without forking the package. New config keys:

- `http_logs.redaction.headers.allow` / `.block`
- `http_logs.redaction.body.allow` / `.block`
- `activity_logs.redaction.allow` / `.block` (single flat list — activity events have no headers)

`block` adds extra names to redact (matched as whole words, like the built-ins). `allow` exempts a
specific name from redaction even when a built-in or `block` rule matches (exact match, takes
precedence — anything listed is stored in clear text).

```php
// config/http_logs.php
'redaction' => [
    'headers' => ['block' => ['x-internal-trace'], 'allow' => []],
    'body'    => ['block' => ['customer_reference'], 'allow' => ['email']],
],
```

**What you need to do:** nothing to keep the defaults — the new keys default to empty and are merged
automatically. If you **published** the config files before upgrading, re-publish or add the new
`redaction` blocks to customize them:

```bash
php artisan vendor:publish --tag=elastic-audit --force
```

### Low impact: redactor and logger constructor signatures

Backward compatible — only relevant if you construct these services manually.

- `SensitiveDataRedactor::__construct()` now accepts two optional `RedactionRules` arguments
  (`headers:` and `body:`). `new SensitiveDataRedactor()` still works unchanged.
- `ActivityLogger::__construct()` now accepts an optional `SensitiveDataRedactor`.
  `new ActivityLogger()` still works unchanged.

In normal use both are resolved from the container, which injects instances built from your config, so
no action is required.
