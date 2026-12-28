# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Requires `tsitsishvili/audit-core` `^1.5`, where HTTP logs need no enums: providers, event types and entity types
  are plain strings or cases of any backed enum, the enum stubs are gone from `elastic-audit:install` and from the
  `elastic-audit` and `elastic-audit-http` publish tags, and `elastic-audit:health` no longer counts an unregistered
  enum as an error. Nothing changes in the Elasticsearch
  driver itself: the index mappings and the stored documents are the same. See the
  [audit-core changelog](https://github.com/tsitsishvili/audit-core/blob/main/CHANGELOG.md).

## [7.1.0] - 2026-12-24

### Added

- HTTP and activity log entries store which application and runtime wrote them: `source.app`, `source.runtime`
  (`http`, `queue`, `schedule` or `cli`) and `source.name`, such as `api:queue`, all mapped as `keyword`. Set the
  application with `ELASTIC_AUDIT_SOURCE_APP`.
- Both stores filter by `source`, `source_app` and `source_runtime`, list the stored values for the filter dropdowns,
  and count the top 20 sources in their overviews.
- `elastic-audit:health` names the create-index command to run when a write index or index template is behind the
  package's mapping.

### Changed

- The HTTP log schema version is 6 and the activity log schema version is 5. The mappings are strict, so roll the write
  indexes over with `http-logs:create-index` and `activity-logs:create-index` before the new code handles traffic or
  jobs. See the [Upgrade Guide](UPGRADE.md#upgrading-from-70-to-71).
- 7.1 requires `tsitsishvili/audit-core` ^1.4.

## [7.0.1] - 2026-12-24

No change to the package's PHP code or config.

### Added

- PHP 8.6 is supported and tested in CI. It needs Laravel 13: on PHP 8.6, Laravel 12 (through 12.78.0) fails as soon
  as a session starts, so CI leaves out the lowest-dependencies run there. The `^8.2` constraint already allowed
  PHP 8.6, and no code needed to change.

### Changed

- CI validates the active `v7.x` branch: it runs for pushes to it and for pull requests into it, as it did only for
  `main` and `dev`.
- The README, the upgrade guide and the contributor documents list the file driver (`tsitsishvili/audit-file`) next to
  the database driver, and link to the guide in audit-core for each feature.

### Fixed

- The security policy named `6.x` as the supported line; it is `7.x`.
- The upgrade guide said performance monitoring has no driver setting. `ELASTIC_AUDIT_METRICS_DRIVER` selects its
  store, and this package is the only one.
- The contributing guide's `composer.local.json` example gave audit-core a version that does not satisfy `^1.2`.

## [7.0.0] - 2026-12-22

HTTP logs and activity logs can now be stored in a database as well as in Elasticsearch, and the package is now the
Elasticsearch driver of a shared core. An application that keeps its logs in Elasticsearch upgrades without code or config changes; only
customized dashboard views need republishing. See the [Upgrade Guide](UPGRADE.md#upgrading-from-6x).

Requires `tsitsishvili/audit-core` ^1.2, whose installer can fetch this driver.

### Breaking

- The HTTP and activity overview views read summary objects from the storage driver instead of raw Elasticsearch
  aggregations. Views published from 6.x show zeros and empty charts on those pages; republish them with
  `php artisan vendor:publish --tag=elastic-audit-views --force`.
- `elastic-audit:install --mcp` on its own no longer creates the lifecycle policy or reports health. Storage setup
  runs only for activity logs, HTTP logs, metrics and profiles.

### Added

- A `database` storage driver for HTTP logs and activity logs, on MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ and SQLite
  3.35+. It supports the same dashboards, filters, overview charts, MCP tools, retention and pruning, health checks and
  installer as the Elasticsearch driver. Records are stored whole in a `document` column, with the filter fields copied
  into indexed columns. Writes stay queued and are idempotent by `event_id`. See
  [Database Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-storage), including how it differs from Elasticsearch.
- Storage is chosen per subsystem with `HTTP_LOGS_DRIVER` / `http_logs.driver` and `ACTIVITY_LOGS_DRIVER` /
  `activity_logs.driver` (`elasticsearch` or `database`, default `elasticsearch`).
- `config/audit_database.php`: `connection` (`AUDIT_DB_CONNECTION`, the default connection when unset) and the table
  names `tables.http_logs` (`audit_http_logs`) and `tables.activity_logs` (`audit_activity_logs`). Publish tags
  `elastic-audit-database` (config and migrations), `audit-database-config` and `audit-database-migrations`.
- Separate repositories with their own 1.x version line: `tsitsishvili/audit-core` (capture, redaction, queued jobs,
  dashboards, MCP server, installer, health command and the test kit) and `tsitsishvili/audit-database` (the database
  driver, without the Elasticsearch client). `tsitsishvili/elastic-audit` is now the Elasticsearch driver, with index
  management and performance monitoring, and requires `tsitsishvili/audit-core:^1.2`, which includes 6.1.3's security
  fixes. Every class keeps its name and namespace.
- `elastic-audit:install` asks where HTTP logs and activity logs should be stored when both drivers are installed, and
  takes `--http-driver=` and `--activity-driver=`. A non-interactive re-run keeps the configured driver. For the
  database it publishes the config and migrations, never twice, and asks before running `php artisan migrate`; a
  non-interactive run lists the command instead, and a failed migration exits 1 and still lists what is left. Metrics
  and profiles are offered only when the Elasticsearch driver is installed.
- `elastic-audit:health` checks each enabled subsystem's driver: that an installed package provides it, then the store.
  On the database driver it checks the connection, the tables and their columns, and reminds you to schedule pruning.
- Storage contracts `HttpLogStore` and `ActivityLogStore` and a driver registry (`AuditStores::extend()`), so another
  package can add a driver.

### Changed

- `http-logs:prune` and `activity-logs:prune` prune through the configured driver and print one `Deleted N records.`
  line. On the database driver they delete expired rows in batches of 1,000 and never touch rows kept forever.
- `http-logs:create-index`, `activity-logs:create-index`, `http-logs:rollover` and `activity-logs:rollover` print that
  there is no Elasticsearch index and exit 0 when their subsystem uses another driver. `elastic-audit:lifecycle-policy`
  does the same when no enabled subsystem stores logs in Elasticsearch and metrics are off.
- The HTTP and activity dashboards' error reads "Failed to query the audit log store. Check the application log for
  details." So does a trace page's notice for its HTTP or activity rows; the rest of the performance dashboard keeps its
  Elasticsearch wording. Every dashboard labels the notice "Storage error:" instead of "Elasticsearch error:".
- The MCP tools read through the configured drivers. `explain_trace` includes timed spans only when the Elasticsearch
  driver is installed and metrics are on, and otherwise answers from HTTP and activity rows.
- The trace page shows HTTP and activity rows from whichever driver stores them.
- Application performance monitoring moved to audit-core: capture, the `Performance` facade, the two queue jobs,
  `config/elastic_audit_metrics.php`, the Performance dashboard and trace search, the prune commands and the generic
  health checks. This package keeps the Elasticsearch metrics and profile stores, mappings, index and rollover
  commands, lifecycle and the Elasticsearch metrics health checks. Config keys, `.env` variables, commands, routes and
  job classes are unchanged; the one new key is `elastic_audit_metrics.driver` (`ELASTIC_AUDIT_METRICS_DRIVER`, default
  `elasticsearch`). The guide moved to audit-core's
  [METRICS.md](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md).
- Performance monitoring is available only when metrics are enabled and a store is registered for the metrics driver;
  otherwise it is off and `elastic-audit:health` reports an error. The Performance pages need APM to be available;
  trace search and the trace page stay available whenever the dashboard is enabled.
- The performance overview view receives `$overview` (a `MetricsOverview`) instead of `$data`; republish published
  metrics views with `elastic-audit-views`.

### Fixed

- A record nested deeper than JSON's default depth of 512 levels, which an HTTP body of 511 levels makes, was never
  sent, and neither were the records in the same bulk: the Elasticsearch client refused to encode it. A stored record
  with a body 506 to 510 levels deep made `find()` of it and every page of results it was on fail, because the client
  could not decode the search response. The package now encodes documents and decodes search responses itself, up to
  1,000 levels deep, which is the most Elasticsearch accepts. A record that still cannot be sent, because it is deeper
  than that or holds `INF` or `NAN`, is stored without those parts: what lies past 64 levels becomes a note and the
  numbers become their names. The records sent with it are stored whole.

## [6.1.3] - 2026-12-19

This patch release closes three ways performance monitoring could store a secret: in a query statement, a scheduled
task's fingerprint and an outbound request path. No default or mapping changes, but some stored metric values do; see
the [Upgrade Guide](UPGRADE.md#upgrading-from-612).

### Security

- Captured query statements no longer show a literal's contents on a MySQL connection with `NO_BACKSLASH_ESCAPES` in its
  `sql_mode` or a PostgreSQL server with `standard_conforming_strings` off. Capture reads a MySQL connection's `modes`
  (or `strict`, for which Laravel sets its own modes) to tell whether a backslash escapes. When that stays unknown
  (neither is configured, or a combination mode such as `ORACLE` is, and always on PostgreSQL) and a backslash before a
  quote makes the two readings differ, or when a quote or block comment never closes under the reading used, the
  statement keeps only its leading keyword, and its fingerprint is taken from that keyword. A backslash no longer
  escapes the closing backtick of an identifier.
- A scheduled task's fingerprint is now an HMAC of its description or command under a key derived from `APP_KEY`, not a
  plain SHA-256 that anyone reading the metrics could use to confirm a guess at a command holding a secret. Fingerprints
  stay stable while `APP_KEY` does and change when it is rotated. Without an application key no fingerprint is stored.
- Outbound HTTP paths now replace more token-like segments with `{id}`: random-looking letters without digits
  (`/reset/VjlceNaSrIVR`), segments shorter than eight characters that mix letters and digits (`/s/x9Kq2`), and dates.
  A short name with one number in it (`v2`, `oauth2`, `i18n`) and camelCase method names (`getChatId`) are kept. `;`
  matrix parameters (`;jsessionid=...`) are dropped from every segment.

## [6.1.2] - 2026-12-19

This patch release fixes the MCP route in applications without an `api` auth guard. No default of the audit logs,
stored value or mapping changes; see the [Upgrade Guide](UPGRADE.md#medium-impact-the-mcp-route-picks-its-auth-guard).

### Fixed

- The MCP route no longer fails with `Auth guard [api] is not defined.` in applications without an `api` guard, such as
  those that log in with Sanctum. The default `elastic_audit_mcp.middleware` is now
  `[AuthenticateMcp::class, 'throttle:60,1']`. `AuthenticateMcp` logs people in through the guard named by the new
  `ELASTIC_AUDIT_MCP_GUARD` setting, else `api` when the application defines it, else `sanctum`, and refuses every
  request with an error that says so when none of them is defined. Applications with an `api` guard keep using it. A
  config published with 6.1.0 or 6.1.1 still lists `auth:api`; see the
  [Upgrade Guide](UPGRADE.md#medium-impact-the-mcp-route-picks-its-auth-guard).
- `elastic-audit:health` reports an error when the MCP middleware names an auth guard that `config/auth.php` does not
  define, and names the guard the route uses. The installer lists the same under "What's left".

## [6.1.1] - 2026-12-11

No change to the package's PHP code, config, views or built dashboard assets.

### Changed

- CI uses `actions/setup-node` 7.2.0, and `package-lock.json` picks up newer versions of the asset build's dev
  dependencies.

## [6.1.0] - 2026-12-07

This minor release adds a guided installer and an optional MCP server. No default, stored value or mapping changes; see
the [Upgrade Guide](UPGRADE.md#upgrading-from-600).

### Added

- `php artisan elastic-audit:install`: a guided installer that publishes config, writes `.env` and creates the lifecycle
  policy and missing indexes for the chosen features. Per-feature publish tags `elastic-audit-elasticsearch`,
  `elastic-audit-activity`, `elastic-audit-http`, `elastic-audit-metrics` and `elastic-audit-mcp`; `elastic-audit` still
  publishes everything.
- Optional read-only MCP server (`laravel/mcp`, off by default) for Claude, ChatGPT and other assistants, with the tools
  `search_activity`, `search_http_logs`, `get_event`, `explain_trace` and `list_filter_values`; `search_activity` also
  filters by `request_id`. Access is decided per source by `ElasticAuditMcp::auth()`, separately from
  `Dashboard::auth()`, and is limited to the `local` environment until a callback is registered. Every tool call is
  audited as `elastic_audit.mcp.tool_called`, and `elastic-audit:health` checks the route. See [MCP.md](https://github.com/tsitsishvili/audit-core/blob/main/MCP.md).

## [6.0.0] - 2026-12-05

These changes close gaps in what the package stores and how it connects. Several defaults change, so this is a major
release; read the [Upgrade Guide](UPGRADE.md#upgrading-from-531) before deploying. Mappings are unchanged.

### Breaking

- Payment-provider bodies are no longer stored by default: `payment_body_mode` defaults to `metadata`, and a missing or
  unknown value is treated as `metadata`. Set `HTTP_LOGS_PAYMENT_BODY_MODE=preview` to keep storing key-redacted
  payment bodies.
- The logs cluster defaults to `https`: `LOG_ELASTICSEARCH_SCHEME` defaults to `https`, and a host without a `scheme`
  is treated as `https`. Clusters served over plain HTTP must set `LOG_ELASTICSEARCH_SCHEME=http`.
- The six queued jobs implement `ShouldBeEncrypted`. Processes that dispatch them and workers that run them must share
  `APP_KEY`; without an `APP_KEY` a job cannot be queued and the event is dropped and reported through
  `AuditOperationFailed`. Jobs queued by 5.x still run.
- Redaction covers more names (see Security), so values 5.x stored now read `[REDACTED]` in HTTP bodies and headers
  and in activity `changes` and `metadata`. Restore a field with `http_logs.redaction.*.allow` or
  `activity_logs.redaction.allow`.
- `ActivityLoggable` records `$hidden` and encrypted-cast attributes as `[REDACTED]` unless they are listed in
  `$activityLogOnly`.
- `ActivityLoggable` records the deleted row on `deleted` and `force_deleted` events: `changes` holds
  `{field: {old: <stored value>, new: null}}` for every logged attribute instead of an empty list. Values are the raw
  stored ones (`getRawOriginal()`), and `$activityLogOnly`, `$activityLogExcept`, `$hidden` / encrypted-cast masking
  and key redaction apply. `restored` events are unchanged.
- Undecodable bodies (XML, plain text, scalar JSON) store `body_hash` as `hmac-sha256:…` keyed from `APP_KEY` instead
  of `sha256:…`. Old and new hashes do not match, and no hash is stored when `APP_KEY` is empty.
- Dashboard pages send `X-Frame-Options: SAMEORIGIN`, so a dashboard framed by another origin stops loading there. A
  response that already carries the header keeps its value, and the package sets no `Content-Security-Policy`.

### Security

- Personal-data and card-data keys are matched as whole words in any position instead of as exact names, so variants
  such as `customer_email`, `billingEmail`, `contact_phone`, `telephone`, `msisdn`, `card_no`, `credit_card_number`,
  `cardholder_name`, `card_expiry`, `pin_code`, `security_code`, `otp_code`, `sms_code`, `verification_code`,
  `personal_number`, `passport_no` and `mobile_no` are redacted.
- `pin` is redacted as the final word of a key, so `new_pin`, `card_pin` and `payment_pin` are covered while
  `pin_until` and `pin_type` stay visible.
- Whole `card` objects are redacted, including the form field `card[number]`, which decodes to `card` → `number`, as
  are the payment-gateway signature keys `hash`, `checksum` and `sign`.
- The headers `Authentication`, `X-Authentication`, `Sign`, `X-Sign` and any header containing the word `session` are
  redacted.
- `ActivityLoggable` no longer stores the values of `$hidden` attributes or of encrypted-cast attributes (`encrypted`,
  `encrypted:array`, …, `AsEncryptedArrayObject`, `AsEncryptedCollection`); the event still shows that they changed.
  5.x stored a hidden attribute's value whenever its name was not a redacted one, and stored encrypted attributes as
  ciphertext. An opted-in encrypted attribute is still logged as its stored ciphertext.
- Undecodable bodies are hashed with a key derived from `APP_KEY`, so a log reader cannot brute-force a short body such
  as an OTP from its hash.
- Queued job payloads, which hold redacted request and response data, are encrypted in the queue store and in
  `failed_jobs`.

### Added

- `elastic-audit:health` notes when credentials or an API key are configured over plain `http`, and fails when
  `ssl.ca_bundle` is set but not readable. Both are checked before the cluster is pinged.
- Dashboard selects are a styled list instead of the browser's own control, in light and dark mode. Filters whose
  values come from the data (provider, event type, application, execution type, action, actor type, transaction type
  and service) have a search box above the options. The list works from the keyboard (arrows, Home, End, Enter,
  Escape, and typing to jump to an option), opens upward when there is no room below, and is not cut off by a table
  card. Without JavaScript the native select stays in use.

### Changed

- Text fields, date fields and selects on every dashboard share one look: the same border, corner radius, hover state
  and focus ring. Applications that published the views with `--tag=elastic-audit-views` keep their copies;
  republish to pick this up.

### Fixed

- A filter value that is not among the listed options, such as one set from a link, stays selected in its dropdown on
  the HTTP and activity log lists. The dropdown showed "All" while the filter was applied.

## [5.3.1] - 2026-11-27

### Security

- Header names and body keys written without separators are redacted: `X-CSRFToken`, `x-secretkey`, `x-accesskey`,
  `csrfmiddlewaretoken`, `userpasswordhash`, `cardnumber`. 5.3.0 split such names on their capitals, but Symfony
  lowercases incoming header names first, so an `X-CSRFToken` value was still stored in clear text. See the
  [Upgrade Guide](UPGRADE.md#upgrading-from-530) for the rules and how to keep a name visible.

### Fixed

- The dashboard stylesheet is built only from the classes in `resources/views`. Tailwind scanned the whole package
  before, so a word such as `lowercase` in a PHP comment or a Markdown file added a rule to the built CSS and failed
  the asset build check. Twelve utilities that no view uses are gone from the stylesheet: `absolute`, `blur`,
  `collapse`, `container`, `contents`, `inline`, `invisible`, `isolate`, `resize`, `rounded`, `transform` and
  `visible`. Published views that are customised to use one of them need their own CSS for it.

## [5.3.0] - 2026-11-27

Several fixes in this release stop secrets from being stored in clear text; upgrading is recommended. See the
[Upgrade Guide](UPGRADE.md#upgrading-from-520) for the behavior changes.

### Added

- The Elasticsearch connection accepts an API key (`LOG_ELASTICSEARCH_API_KEY`), a private CA bundle
  (`LOG_ELASTICSEARCH_CA_BUNDLE`), disabled certificate verification (`LOG_ELASTICSEARCH_SSL_VERIFY=false`), and
  connection and response timeouts (`LOG_ELASTICSEARCH_CONNECT_TIMEOUT`, `LOG_ELASTICSEARCH_TIMEOUT`). All are off by
  default. Setting a timeout, CA bundle or disabled verification makes the client use Guzzle.

### Security

- Incoming Basic and Digest credentials are no longer stored in clear text. Symfony copies them into `php-auth-user`,
  `php-auth-pw` and `php-auth-digest` headers; header names containing the word `auth` are now redacted.
- A JSON body sent with a form `Content-Type` (curl's default for `-d`) is redacted as JSON. A body that is neither JSON
  nor `key=value` pairs is stored as a hash only instead of in full.
- Key redaction now catches acronym camelCase and numbered names such as `DBPassword`, `X-CSRFToken`, `password1` and
  `cvv2`.
- `ActivityLoggable` records the stored form of an updated attribute's old value. It used to apply the model's casts,
  which wrote the decrypted value of an `encrypted` attribute into `changes.*.old`.
- "Back to logs" on the log detail pages only follows a referer from the same site.
- Profile frame names no longer keep part of an absolute path that contains a space. SQL literals with backslash
  escapes are stripped correctly on the `singlestore` driver, and Oracle `q'[...]'` literals are stripped whole.
- A request with a missing or invalid `traceparent` starts a fresh trace without forwarding the caller's `tracestate`.

### Changed

- Spans recorded outside any transaction, such as queries in a service provider's `boot()`, are sent as one queue job
  when the application terminates instead of one job each.
- The profiles create-index, rollover and prune commands print the same messages as the other subsystems' commands.
- Dashboard assets are rebuilt with Tailwind CSS 4.3.5, Chart.js 4.6.2 and Vite 8.4.0. The dashboards keep serving the
  copy bundled with the package.
- Redacted bodies are re-encoded without escaping non-ASCII text or slashes, so such text no longer counts sixfold
  against `body_max_bytes` and stays readable in the preview. `body_hash` values for bodies containing either differ
  from those written by earlier releases. Integers too large for PHP are kept as strings instead of rounded floats.

### Fixed

- A callback that throws is logged with its `error.class` and `error.message` when Laravel's exception handler renders
  the response, which is the normal production path.
- A form body with more fields than `max_input_vars` is stored as a hash instead of dropping the whole log entry.
- Setting a `*_DASHBOARD_ENABLED` variable to `0` now turns the dashboard's routes off, not only its navigation link.
- The HTTP and activity log lists stop paging at the 10,000 rows Elasticsearch can serve instead of repeating the last
  page under later page numbers.
- An array-valued query parameter on a dashboard page returns 400, or is ignored for filters, instead of a 500.
- The trace page says when a trace has more performance records than the 1,000 it shows.
- The function statistics page no longer compares an open-ended custom range against itself and calls every function
  stable.
- The activity list keeps the Result filter selected when opened from an overview card, and the overview's distinct
  action count is no longer capped at 10.
- Key redaction of large JSON bodies is several times faster; the patterns were rebuilt for every key.
- Sampled function timings from Excimer use each sample's weight, so time spent blocked in a query, HTTP call or sleep
  is no longer counted as a single sampling period.
- A scheduled command that exits non-zero is recorded with outcome `failure` instead of `success`.
- A `Performance::beginMeasure()` block that is never ended no longer swallows the transaction around it and every
  later one in the same process.
- Spans recorded inside a measured block shorter than `functions.min_duration_ms` are kept with their transaction.
- Under Octane, a request whose terminate phase is cut short by another middleware's exception no longer leaves its
  transaction open in the worker, where every later request joined its trace and was never recorded. Trace state is
  cleared when Octane receives each request.
- Normalizing a very large SQL statement no longer takes time quadratic in its length.
- Queue trace propagation works in every test of a host application's suite, not only the first. The payload hook was
  registered once per process, and Laravel's test teardown removes it.
- A job run on the `sync` queue, or dispatched with `queue_publish` capture off, is attached to the span that dispatched
  it. Its `parent_span_id` used to name a publish span that was never stored.
- `vapor:work` is excluded from command metrics by default; it runs once per queue message and would otherwise queue a
  new metrics job for every metrics job it delivers. Add it to a published `capture.commands.exclude` list.

## [5.2.0] - 2026-11-01

### Added

- The trace page is now a merged timeline of performance spans, queue jobs, HTTP logs and activity events, with filter
  chips, expandable audit rows linking to the full log, and a notice when audit data is hidden, capped or failed.
- HTTP and activity audit logs written inside a metrics trace now carry its `trace.id` and `trace.span_id` when no
  explicit id or inbound `traceparent` supplies one.
- Every column in the performance transaction list is now sortable from its header, and the All functions table
  re-ranks by calls, average, p95, self, or total time from its header.
- Transactions can be searched by a case-insensitive fragment of their name and narrowed to those slower than a given
  number of milliseconds. Type and service are picked from the values actually recorded.
- The function statistics page has a name search that narrows the cards, movement lists, and table alike.
- On wide screens the dashboard sidebar can be hidden from its header and brought back with a button at the top left.
  The choice is remembered in the browser.
- The performance sidebar has a search box that takes a trace ID, `traceparent`, request ID or event ID and opens the
  matching trace or log, searching only the dashboards the viewer can open.

### Changed

- HTTP and activity log lists, detail pages, trace pages and the trace search treat a missing index or alias as empty
  instead of a query failure, so an application with that log type turned off no longer sees errors there.
- The performance transaction list matches the HTTP and activity log lists: a header with the result count, Live,
  Copy link, and filter toggles, removable filter chips, and a rows-per-page footer.
- A collapsed function row shows the figure the list is ranked by instead of always showing self time, and an
  unchanged function's delta is no longer coloured as an improvement.
- Browse transactions on the performance overview opens the full transaction list instead of one filtered to the
  overview's time range. The stat cards and transaction types still open filtered to that range.
- HTTP and activity audit documents record `@timestamp` with millisecond precision in UTC. Documents written before this
  release keep second precision.
- Audit logs and metrics written by a scheduled closure or job callback record `execution.type` `schedule` instead of
  `console` / `schedule:run`. The task is not named, because descriptions and commands can contain secrets. A
  scheduled Artisan command runs in its own process and is still recorded as `console` with its command name. See the
  [Upgrade Guide](UPGRADE.md#upgrading-from-511).
- `guzzlehttp/guzzle` 8 is now allowed alongside 7 (`^7.15.2 || ^8.0.1`), and `guzzlehttp/promises` 3 alongside 2.
  Guzzle 8.0.0 is excluded because it is affected by the same noncanonical-host and cookie-domain advisories as
  7.15.1 and earlier.

### Fixed

- Text fields, selects, and date fields on every dashboard have a visible border and inner padding again.
- Changing the range or interval on the function statistics page keeps the chosen sort and search.
- Write aliases no longer pile up old index generations. All four create-index commands attached the write alias
  with an explicit `is_write_index: true`. Elasticsearch's rollover API only removes an alias from the old index when
  the alias has no such flag, so every rollover, ILM-driven ones included, left `<prefix>_*_write` on the old index
  with the flag set to `false`. Writes were never affected. The alias is now attached without the flag, so
  Elasticsearch moves it on each rollover. The `*:create-index` and `*:rollover` commands remove the alias from old
  indexes on existing deployments and clear the flag. `elastic-audit:health` shows a non-failing notice until that has
  run. See the [Upgrade Guide](UPGRADE.md#upgrading-from-511).

## [5.1.1] - 2026-10-24

### Changed

- The activity log list and event detail pages now match the HTTP log pages: a page header with the result count,
  Live, Copy link, and filter toggles, a filter panel with From/To fields, removable filter chips, and a rows-per-page
  footer.
- The dashboard header groups the dashboard switcher, page tabs, and theme toggle on the right.

### Fixed

- Charts on the HTTP, activity, and performance dashboards no longer sit in a white box in dark mode. The chart
  surface, gridlines, and PNG exports follow the theme and redraw when it is toggled.
- The activity log list and detail pages no longer show an Elasticsearch error twice, and changing an activity filter
  keeps the From/To window set by an overview link.
- Entity ids in the HTTP log list stay on one line.

## [5.1.0] - 2026-10-24

### Added

- Every column in the HTTP and activity log lists is now sortable from its header. Non-time sorts break ties newest
  first, and sorting on a field missing from older indexes behind the read alias no longer fails the search.

## [5.0.0] - 2026-10-24

### Added

- Added opt-in application performance monitoring with explicit transaction/span documents for inbound HTTP, completed
  SQL, queue publication/execution, Artisan commands, scheduled tasks, outbound Laravel HTTP, Redis, cache, mail, and
  notifications. W3C trace context propagates across inbound/outbound HTTP and Laravel queues, while trace state is
  isolated per Fiber/Swoole coroutine.
- Added Excimer-first sampled PHP profiles with optional modern XHProf, a separate profiles index/queue/retention and
  create/prune/rollover operations. Profiles link back to their transaction and expose bounded Speedscope or call-edge
  payloads plus indexed hot-frame summaries.
- Trace waterfalls give each kind of work its own colour and row shape, with a legend of the types present. A query
  leads with its statement and carries operation/connection underneath; a measured function reads as a label; outbound
  calls, cache, Redis, queue, mail, and notification spans each show their own metadata.
- Added an authorized performance dashboard with average/p50/p95/p99 latency and failure summaries, a throughput
  chart with PNG export, transaction browsing with type/outcome/service/window filters, trace waterfalls, and linked
  profile views showing per-frame sample share. It shares the range, interval, custom-window, and live-refresh
  controls with the HTTP and activity dashboards, and every summary drills through to the same window.
- The function statistics page ranks by total time, self time, average, p95, or call count, and each row expands to a
  p75 trend chart across the window with a sparkline in the collapsed row.
- Added a function statistics page ranking application functions by cumulative and per-call cost and comparing each
  against the preceding window of equal length, surfacing regressions, improvements, and functions that appeared or
  stopped running. A movement is only reported past a 10% change with at least three calls in both windows.
- Added automatic function timing. With `capture.functions.automatic`, the application's own frames are read out of
  each captured profile and indexed as `app.function.profiled` spans carrying real `Class::method` names, so no code
  has to be wrapped and no list of targets maintained. Coverage is `profiles.sample_rate` and sampling drivers report
  estimates, so these stay a distinct type, are ranked rather than placed on the trace timeline, and are labelled as
  estimates on the dashboard. Frames are matched against `capture.functions.namespaces`, defaulting to the
  application's own namespace.
- Added `Performance::measure()` for timing application code. Each call becomes an `app.function` span nested in the
  surrounding transaction, so unlike sampled profiles it aggregates by name across every request. Calls nest, the
  callback's return value and exceptions pass through untouched, and the new `capture.functions` category makes the
  timing sampleable and disableable. The performance dashboard ranks measured code by total time spent.
- Added `capture.http.exclude_paths` and `capture.jobs.exclude` so applications can name request paths and job classes
  that must never be observed. Both suppress the whole unit of work, so an excluded request or job also stops
  contributing query, cache, and outgoing-call spans.
- Function spans carry `code.self_ms`: a function's exclusive time, with the cost of everything it called removed,
  alongside the inclusive `duration_ms`.
- Application performance monitoring never observes its own delivery path. The package's audit and telemetry jobs,
  every enabled dashboard, and the dashboard asset route are excluded unconditionally, and `capture.commands.exclude`
  covers long-running and interactive commands (`queue:work`, `horizon:work`, `octane:start` and its server commands,
  `serve`, `pail`, `tinker`, `test`, `dusk`, and others) by default, so daemons, REPL sessions, and test runs do not
  dominate latency percentiles. Jobs and scheduled tasks inside an excluded daemon remain observable as independent
  transactions.
- `max_spans` (default 1000) caps the spans buffered per transaction, so a long command or job cannot exhaust memory.
- Metric documents never carry SQL bindings, HTTP bodies, headers, or query strings. Inline SQL literals are normalized
  with driver-aware rules, fingerprints are computed before preview truncation, unmatched inbound requests use a
  constant route label instead of the user-controlled path, outgoing path segments carrying ids, emails, or embedded
  tokens are replaced with `{id}`, and profile frame names follow `profiles.include_paths` so absolute filesystem paths
  are not stored when it is disabled.

### Changed

- `elastic-audit:health --all` now also checks the metrics and profiles aliases and their strict mappings, even while
  metrics are disabled. Deployments that run `--all` must provision both indexes or stop passing `--all`; see the
  [Upgrade Guide](UPGRADE.md#upgrading-from-420).
- `AuditOperationFailed` can now report `subsystem=metrics` for metric capture and indexing failures.
- Dashboard assets are built with Tailwind CSS 4 and Vite 8. The dashboards keep serving the copy bundled with the
  package; only applications that serve a published static copy need to re-publish it.

### Fixed

- Dashboard pagination is clamped to `index.max_result_window`. Paging beyond roughly ten thousand documents raised an
  Elasticsearch result-window error that surfaced as a generic query failure on all three dashboards.

## [4.2.0] - 2026-08-12

### Added

- Added indexed application identity and execution origin to both HTTP and activity documents. Sources are snapshotted
  before queue dispatch, support route/controller, queue job, Artisan command, and explicit manual origins, and are
  visible/filterable in both dashboards. Application identity comes from Laravel's existing `app.name` and `app.env`
  configuration. Outgoing-request origins are resolved per request, so a reused audited client attributes each call to
  the context that issued it. `elastic-audit:health` reports the resolved identity and flags an unchanged default
  `app.name`.

### Changed

- HTTP and activity document schema versions are now 5 and 4. Existing installations must roll over enabled write
  aliases to install the new strict mappings.
- Documented explicit `ActivityLog::record()` usage for raw SQL/query-builder writes; the package intentionally does not
  install `DB::listen()`.
- Raised the `guzzlehttp/guzzle` runtime floor to `^7.15.2` to exclude releases affected by the noncanonical-host and
  cookie-domain security advisories disclosed in August 2026.

### Fixed

- Composer distribution archives no longer include local agent and static-analysis output directories.

## [4.1.0] - 2026-07-23

### Added

- Added sanitized, non-blocking `AuditOperationFailed` Laravel events for complete HTTP/activity capture loss and jobs
  that exhaust their indexing retries. Failure context is shallow and excludes raw exceptions, headers, payloads,
  model changes, and arbitrary metadata.
- Added `elastic-audit:health --json` for deployment automation and schema-aware health checks for current write-index
  and index-template mappings. New mappings carry subsystem/schema metadata; structurally compatible v4 mappings
  created before that metadata remain valid.
- Added Larastan static analysis, Pint formatting, CI quality gates, and a security policy with an explicit threat
  model.

### Changed

- Documented a releasable-`main`, short-lived-topic-branch workflow and local dependency resolution for the active PHP
  runtime.

## [4.0.0] - 2026-07-22

### Added

- Permanent document and index retention. HTTP and activity logs can default to `retain_forever`, individual contexts
  accept `retainForever: true`, and `log_elasticsearch.lifecycle.delete_enabled=false` keeps ILM rollover without a
  delete phase. Health checks reject permanent subsystem defaults that conflict with whole-index deletion.
- Bounded HTTP body capture through `body_capture_max_bytes` / `HTTP_LOGS_BODY_CAPTURE_MAX_BYTES` (default 1 MB), plus
  `undecodable_body_mode` / `HTTP_LOGS_UNDECODABLE_BODY_MODE` for choosing hash-only metadata (default) or an explicitly
  reviewed clear-text preview for XML, plain text, scalar JSON, and other bodies that cannot be key-redacted.
- Release CI now includes runtime dependency auditing, SemVer tag triggers, and real Elasticsearch 8/9 lifecycle,
  indexing, rollover, health, and pruning smoke tests.

### Changed

- HTTP `userId` and activity `actorId` now accept `int|string|null`, including UUIDs and other string identifiers.
  `ActivityLoggable` preserves string ids returned by `Auth::id()` and custom `activityActor()` implementations.
- Elasticsearch maps HTTP `user_id` and activity `actor.id` as `keyword` and indexes every non-null id as a string.
  HTTP and activity schema versions are now 4 and 3. Existing installations must run the relevant create-index command
  before logging string ids; see the [Upgrade Guide](UPGRADE.md#upgrading-from-320).
- Context factories now read validated default retention from `http_logs.retention_days` and
  `activity_logs.retention_days`. Finite values must be between `1` and `32767`.
- Successful incoming callbacks are now captured from terminable middleware after the response is sent. Exception
  paths remain inline so their sanitized failure details and HTTP status are preserved.
- Activity single and batch jobs dispatch after the surrounding database transaction commits. Rolled-back model changes
  no longer leave activity documents claiming that they persisted.
- HTTP and activity Elasticsearch `_id` values are now the raw `event_id` ULID rather than its SHA-256 hash. Queue
  retries remain idempotent while operational tooling can address a document by its visible event id.
- Subsystem aliases and the default lifecycle policy are derived from one canonical index prefix when their config is
  `null`. `APP_NAME` fallbacks are slugged, explicit invalid Elasticsearch names are rejected, and new configurations
  default to one replica instead of zero.
- Composer now declares the Promise and PSR HTTP interfaces used by the middleware directly, requires the patched
  `guzzlehttp/guzzle ^7.15.1` floor, and removes the unused direct PSR-7 implementation requirement. Publishable
  application enum templates moved outside the package's PSR-4 source tree, and CI validates strict optimized
  autoloading plus PHP syntax on `v4.x`.

### Fixed

- Dashboard CSS and JavaScript assets now use same-origin relative URLs, preventing mixed-content failures when Laravel
  runs behind a TLS-terminating reverse proxy.
- Stored URLs, URL-valued headers, and exception messages now remove userinfo, query/fragment secrets, authorization
  values, and common credential-shaped values. Diagnostic messages are UTF-8-safe and capped at 2048 bytes.
- Incoming and outgoing payment capture now use one provider-redactor resolver; integer, string, and backed-enum config
  values resolve consistently. One audited pending request also keeps one sampling decision across Laravel retries.
- Callback capture safely accepts configured enum instances, rejects arbitrary values without throwing, preserves
  Symfony HTTP exception status codes, and cannot replace the response or original handler exception.
- HTTP request/response reads are memory-bounded, restore seekable streams, skip multipart/binary/oversized bodies, and
  truncate UTF-8 previews without splitting multibyte characters.
- Activity capture preserves sensitive `{old, new}` diff shape, sanitizes activity errors, renders malformed legacy
  diffs defensively, prevents force-delete duplicate events, and isolates custom activity hooks from model persistence.
- Prune commands composite-page every retention value and detect timeouts, shard failures, version conflicts, and
  partial deletion failures.
- Re-running a create-index command with an existing write alias uses Elasticsearch rollover instead of manually
  swapping the alias, preserving lifecycle progression for the previous generation.
- Dashboard controllers log the real Elasticsearch exception server-side while returning only a generic error to the
  browser.
- `elastic-audit:health --all` can verify aliases for disabled subsystems without rejecting their intentionally unused
  enum, queue, retention, or capture configuration.
- Malformed retry and timeout configuration now falls back safely instead of coercing fractional/non-scalar values;
  failed HTTP job diagnostics include the unique `event_id`.

## [3.2.0] - 2026-07-16

### Added

- Added package-owned Laravel Boost resources for consuming applications: concise guidelines and an
  `elastic-audit-development` Agent Skill covering HTTP auditing, activity capture, redaction, queues, Elasticsearch
  operations, and testing. Laravel Boost remains an optional development dependency of the consuming application.
- Added `AGENTS.md`, a standalone agent guide shipped in the Composer distribution, so applications that do not use
  Laravel Boost can point a coding agent at `vendor/tsitsishvili/elastic-audit/AGENTS.md` with no extra tooling.
- Added the `elastic-audit-ai` publish tag, which copies the Agent Skill to `.ai/skills/elastic-audit-development` and
  the standalone guide to `AGENTS.elastic-audit.md` for applications that do not use Laravel Boost.

### Changed

- Expanded `.gitattributes` with explicit text/binary handling, generated-asset metadata, and Composer archive rules.
  Distribution archives now exclude development dependencies, tests, CI/editor files, caches, and frontend build
  sources while retaining runtime assets, package guides, and Laravel Boost resources.
- Indexed the agent guide from the README and both subsystem guides so it is discoverable from any entry point.

### Fixed

- Fixed links to `CONTRIBUTING.md` and `CODING_STANDARDS.md` resolving to missing files in the Composer distribution,
  where both documents are intentionally excluded. The README and both subsystem guides now link to them on GitHub, so
  every link in a published package resolves.

## [3.1.1] - 2026-07-16

### Fixed

- Fixed HTTP and activity dashboards failing to load their CSS and JavaScript until assets were manually published.
  Manifest-listed assets are now served directly from the Composer package with immutable cache headers; publishing
  `elastic-audit-assets` remains available as an optional static-delivery optimization.

## [3.1.0] - 2026-07-16

### Added

- Dashboard CSS and JavaScript are now built into versioned package assets and can be published with
  `php artisan vendor:publish --tag=elastic-audit-assets --force`; the main `elastic-audit` publish tag also includes
  them for new installations.

### Changed

- Dashboard pages now use compiled Tailwind CSS and locally bundled Alpine.js/Chart.js instead of runtime CDN assets,
  removing the production dependency on third-party asset hosts.
- CI now validates the active `v3.x` branch, tests PHP 8.5, and verifies that committed dashboard assets match their
  sources.

### Fixed

- Restored highest-dependency test compatibility with Laravel 13.19 and later, whose Testbench base class now exposes
  a public `query()` request helper.

## [3.0.3] - 2026-07-06

### Changed

- Refactored the HTTP and activity dashboards to share one layout, overview controls, and stat-card components while
  preserving their existing routes and query behavior.
- Changed Composer package metadata from proprietary to MIT and added maintainer metadata, matching the repository
  license.

## [3.0.2] - 2026-07-06

### Fixed

- `http-logs:create-index` and `activity-logs:create-index` now create the next available rollover-compatible physical
  index (`-000002`, `-000003`, etc.) when the initial `-000001` index already exists, instead of repeatedly targeting
  the first generation.
- Create-index commands now install matching Elasticsearch index templates so ILM-created rollover indexes inherit the
  package mappings, lifecycle settings, replica settings, and read aliases.

## [3.0.1] - 2026-07-05

### Fixed

- Create HTTP/activity log indexes with rollover-compatible `-000001` names, and allow rollover commands to migrate
  legacy timestamp-named write indexes by explicitly naming the next rollover index.

## [3.0.0] - 2026-07-04

### Changed

- HTTP log documents are now indexed by `event_id` instead of `request_id|queue_attempt`, preventing multiple provider
  calls that share one correlation request id from overwriting each other.
- New published configs default Elasticsearch lifecycle management to enabled with a `360d` delete phase; prune
  commands remain available for per-document retention or manual fallback cleanup.
- HTTP and activity log jobs now read attempts, retry backoff, single-job timeout, and batch-job timeout from config.
- HTTP enum contracts now extend PHP's `BackedEnum` and no longer require application enums to implement `getValue()`.
- `http_logs.enums.provider`, `.event_type`, and `.entity_type` now default to `null`. Missing or invalid enum classes
  are treated as not configured and cause incoming callback logging to be skipped instead of throwing.
- `http-logs:prune` and `activity-logs:prune` now return a failure exit code when Elasticsearch search/delete
  operations fail, so schedulers and CI can detect retention failures.
- `elastic-audit:health` now validates HTTP enum classes, job retry settings, lifecycle delete configuration, and
  rollover conditions in addition to cluster reachability and aliases.

### Fixed

- Fixed `elastic-audit:lifecycle-policy` for Elasticsearch PHP client v9 by sending the required ILM `policy`
  parameter instead of `name`.
- Fixed a sensitive-data leak where incoming `application/x-www-form-urlencoded` bodies could be stored in
  `body_preview` before redaction.
- Incoming callback middleware now records a failed log entry with sanitized exception details when the callback
  handler throws, then rethrows the original exception.
- Elasticsearch bulk indexing now treats per-item failures as job failures even when Elasticsearch returns HTTP 200.

## [2.5.0] - 2026-07-01

### Added

- Outgoing HTTP logging now captures and redacts request headers, bringing outgoing logs to parity with incoming
  callback logs.
- HTTP and activity documents now include optional W3C trace context (`trace.id`, `trace.span_id`, and stored
  `trace.traceparent`) parsed from `traceparent` headers or passed explicitly on the log context. Dashboard filters
  accept `trace_id`.
- Elasticsearch operations now include `elastic-audit:health`, `elastic-audit:lifecycle-policy`,
  `http-logs:rollover`, and `activity-logs:rollover`. New indexes can opt into ILM settings through
  `log_elasticsearch.lifecycle`.
- Bulk replay support via `HttpLogIndexer::bulk(...)`, `ActivityLogIndexer::bulk(...)`, `LogHttpRequestBatchJob`, and
  `LogActivityBatchJob`.
- `ActivityLoggable` now logs `restored` and `force_deleted` events for SoftDeletes models and exposes
  `activityActor()` / `activityEntityId()` hooks for model-specific context.

### Changed

- **Activity logs no longer depend on `EntityTypeContract`.** `ActivityLogContext::forActor()` now accepts a plain `string $entityType` instead of an `EntityTypeContract` instance — the activity subsystem already stored and indexed `entityType` as a free string (the `ActivityLoggable` trait never used the contract). The `EntityTypeContract` contract and its config-driven resolution remain in use by the HTTP logger; only the activity surface is decoupled. **Potentially breaking** for callers that passed an enum to `forActor()` — pass `$enum->value` (or a literal string) instead. No document-shape or mapping change.
- Documentation examples now use the current `^2.5` package line and the actual default HTTP dashboard path
  `/logger/http-logs`.

## [2.4.0] - 2026-06-30

### Added

- The `ActivityLoggable` trait now supports an overridable `activityMetadata(string $event, array $changes): array` hook, letting models attach arbitrary extra data (arrays, tags, request IP, tenant, etc.) to auto-logged `created`/`updated`/`deleted` events. It defaults to `[]`, is redacted by key name like `changes`, and populates the existing `metadata` map (stored but not indexed) — the same field already available via the `metadata:` argument of `ActivityLog::record()`. No document-shape or mapping change.

## [2.3.0] - 2026-06-27

### Changed

- **Dashboard visual refresh** (presentation only — no routes, query params, config keys, or indexed document shapes change; affects the publishable `elastic-audit-views` assets). The shared nav/layout chrome and the HTTP dashboard views were restyled around a small set of shared design tokens (light/dark palettes, a panel surface, keyboard focus rings) for cleaner, more legible output.
  - **Top navigation**: now sticky and light-themed (was solid dark slate), with an "Elastic Audit" wordmark, pill-style dashboard switcher and page tabs, and responsive stacking on small screens.
  - **HTTP log list** (`http-logs.logs.index`): heading renamed "Logs" → "HTTP log stream"; status/direction as pill badges, method as a chip, success/failure as labeled "ok"/"fail" badges; responsive header and pagination.
  - **HTTP log detail** (`http-logs.logs.show`): header regrouped into a panel; the Headers and Body preview blocks gain a copy button and a scrollable max-height area.
  - **HTTP overview** (`http-logs.overview`): heading renamed "Overview" → "Third-party HTTP traffic"; charts render on a card backdrop so they stay legible in dark mode.

> **Upgrading:** apps that previously published the views (`vendor:publish --tag=elastic-audit-views`) keep their own copies and must re-publish to pick up this refresh.

## [2.2.0] - 2026-06-25

### Added

- **Activity overview charts**: the activity dashboard overview (`activity-logs.overview`) now renders an "Activity over time" stacked bar chart (successful vs failed events per bucket), fed by the existing `over_time` date-histogram aggregation. Adds an **interval** selector (per hour / per day) alongside the range pills, a **Success Rate** stat card, and renders Top Actions / By Actor Type as proportional bar rows. Mirrors the HTTP overview interactions: click a bar to open matching logs for that bucket, drag across to zoom into a sub-range, and export each chart to PNG.
- HTTP overview charts support **drag-to-zoom**: dragging horizontally across any chart re-opens the overview scoped to that sub-range (`range=custom` with the corresponding `from`/`to`). A single click still opens the matching logs for one bucket.
- **Live** auto-refresh toggle on both log list views (`http-logs.logs.index` and `activity-logs.logs.index`): reloads the list every 10s, with the on/off state persisted in `localStorage` (`tphl_live_logs` / `tphl_live_activity`). Off by default. Mirrors the existing Live toggle on the HTTP overview.

### Changed

- HTTP overview dashboard: the Volume / Latency / Error-rate charts now render one per row at a larger height (was a cramped three-up grid), so trends are easier to read.

### Security

- Dashboard CDN assets are now **version-pinned**, and the jsDelivr-hosted scripts (Chart.js `4.4.7`, Alpine.js `3.14.8`) carry Subresource Integrity (`integrity` + `crossorigin="anonymous"`) so a compromised CDN cannot inject altered code. The Tailwind Play CDN is pinned to `3.4.16` but intentionally left without SRI: it serves no CORS header, so `integrity`+`crossorigin` would cause the browser to block it.

### Fixed

- HTTP overview "Custom range": the From/To `datetime-local` inputs now populate after a chart drag-to-zoom. The drag writes ISO `...Z` `from`/`to` params, which a `datetime-local` input rejects; the inputs now normalize incoming values to the app timezone (`Y-m-d\TH:i`), matching the log list view.

## [2.1.0] - 2026-06-24

### Added

- `IncomingHttpLogMiddleware` now records the optional `external.id` and `user_id` fields for incoming callbacks from the server-set request attributes `third_party_external_id` (string) and `third_party_user_id` (int) — read only from `$request->attributes`, never URL segments or request input. An empty `third_party_external_id` and a non-numeric `third_party_user_id` are both treated as null. Brings incoming logging to parity with outgoing calls, which already populate these via `HttpLogContext`.
- `http_logs.redaction` config with `allow` and `block` lists so consuming apps can tune redaction without forking the package, kept separate per surface under `redaction.headers` and `redaction.body`. `block` adds extra names to redact (word-matched, like the built-ins); `allow` exempts specific names even when a built-in or `block` rule matches (exact match, takes precedence). `SensitiveDataRedactor`/`PaymentRedactor` accept a `RedactionRules` value object per surface and are bound as singletons that read the config.
- Activity logging now redacts the `changes` and `metadata` maps at capture using the same rules as the HTTP logger (so model attribute diffs like `password`/`email` no longer reach Elasticsearch in clear text). Tunable via the new `activity_logs.redaction` `allow`/`block` config. `ActivityLogger` accepts a `SensitiveDataRedactor` and is bound with one built from the activity config.

### Changed

- `SensitiveDataRedactor` now redacts credential body keys `username`, `user_name`, `login`, `pwd`, `passwd`, `passphrase`, `pin`, and `otp` (in addition to the existing `password`).
- Header and body redaction now match secret **words** instead of exact names or raw substrings. Names are normalized (camelCase, kebab-case, dotted and spaced variants all fold to `snake_case`) and matched on word boundaries, so `accessToken`/`access-token`/`access_token` are all redacted while embedded matches like `key` in `monkey`/`keyword` are not.
  - Headers redact these words in any position — `authorization`, `cookie`, `signature`, `hmac`, `secret`, `password`, `passcode`, `credential`, `apikey` — and `token`/`key` only as the final word (so `x-api-key`, `postman-token`, `idempotency-key` are redacted but `x-token-type` is not). This catches vendor variants such as `x-asd-signature` and `x-functions-key`.
  - Body redacts `password`, `passwd`, `passphrase`, `passcode`, `secret`, `signature`, `hmac`, `authorization`, `credential` in any position (so `password_confirmation`, `webhook_secret`, `webhook_signature` are caught), and `token` only as the final word (so `access_token`/`csrf_token` are redacted but the non-secret `token_type`/`token_expires_in` stay visible). Short or ambiguous keys (`pin`, `pan`, `bin`, `cvv`, `key`, …) remain exact-match to avoid false positives like `shipping` or `keyword`.

## [1.0.0] - 2026-06-24

Initial stable release. Provides two independent subsystems on a shared Elasticsearch connection: HTTP traffic logging (outgoing third-party requests and incoming callbacks) and actor/model activity logging, with redaction at capture, queued indexing, sampling, pruning commands, and optional dashboards.

### Added

- GitHub Actions CI workflow running the test suite across PHP 8.2, 8.3, and 8.4 on both the lowest and highest supported dependency versions.
- Dependabot configuration for GitHub Actions and Composer dev dependencies.
- `composer test` script.

### Changed

- Raised the minimum `elasticsearch/elasticsearch` constraint to `^8.5`, the first release where `Client` implements the `ClientInterface` the package type-hints; earlier 8.x versions failed at container resolution.
- Added an explicit `guzzlehttp/psr7: ^2.0` requirement to guarantee the PSR-17 factory used by the Elasticsearch transport is present.

[Unreleased]: https://github.com/tsitsishvili/elastic-audit/compare/v7.1.0...HEAD
[7.1.0]: https://github.com/tsitsishvili/elastic-audit/compare/v7.0.1...v7.1.0
[7.0.1]: https://github.com/tsitsishvili/elastic-audit/compare/v7.0.0...v7.0.1
[7.0.0]: https://github.com/tsitsishvili/elastic-audit/compare/v6.1.3...v7.0.0
[6.1.3]: https://github.com/tsitsishvili/elastic-audit/compare/v6.1.2...v6.1.3
[6.1.2]: https://github.com/tsitsishvili/elastic-audit/compare/v6.1.1...v6.1.2
[6.1.1]: https://github.com/tsitsishvili/elastic-audit/compare/v6.1.0...v6.1.1
[6.1.0]: https://github.com/tsitsishvili/elastic-audit/compare/v6.0.0...v6.1.0
[6.0.0]: https://github.com/tsitsishvili/elastic-audit/compare/v5.3.1...v6.0.0
[5.3.1]: https://github.com/tsitsishvili/elastic-audit/compare/v5.3.0...v5.3.1
[5.3.0]: https://github.com/tsitsishvili/elastic-audit/compare/v5.2.0...v5.3.0
[5.2.0]: https://github.com/tsitsishvili/elastic-audit/compare/v5.1.1...v5.2.0
[5.1.1]: https://github.com/tsitsishvili/elastic-audit/compare/v5.1.0...v5.1.1
[5.1.0]: https://github.com/tsitsishvili/elastic-audit/compare/v5.0.0...v5.1.0
[5.0.0]: https://github.com/tsitsishvili/elastic-audit/compare/v4.2.0...v5.0.0
[4.2.0]: https://github.com/tsitsishvili/elastic-audit/compare/v4.1.0...v4.2.0
[4.1.0]: https://github.com/tsitsishvili/elastic-audit/compare/v4.0.0...v4.1.0
[4.0.0]: https://github.com/tsitsishvili/elastic-audit/compare/v3.2.0...v4.0.0
[3.2.0]: https://github.com/tsitsishvili/elastic-audit/compare/v.3.1.1...v3.2.0
[3.1.1]: https://github.com/tsitsishvili/elastic-audit/compare/v3.1.0...v.3.1.1
[3.1.0]: https://github.com/tsitsishvili/elastic-audit/compare/v3.0.3...v3.1.0
[3.0.3]: https://github.com/tsitsishvili/elastic-audit/compare/v3.0.2...v3.0.3
[3.0.2]: https://github.com/tsitsishvili/elastic-audit/compare/v3.0.1...v3.0.2
[3.0.1]: https://github.com/tsitsishvili/elastic-audit/compare/v3.0.0...v3.0.1
[3.0.0]: https://github.com/tsitsishvili/elastic-audit/compare/v2.5.0...v3.0.0
[2.5.0]: https://github.com/tsitsishvili/elastic-audit/compare/v2.4.0...v2.5.0
[2.4.0]: https://github.com/tsitsishvili/elastic-audit/compare/v2.3.0...v2.4.0
[2.3.0]: https://github.com/tsitsishvili/elastic-audit/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/tsitsishvili/elastic-audit/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/tsitsishvili/elastic-audit/compare/v1.0.0...v2.1.0
[1.0.0]: https://github.com/tsitsishvili/elastic-audit/releases/tag/v1.0.0
