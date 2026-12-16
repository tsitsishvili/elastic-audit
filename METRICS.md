# Application Performance Monitoring

Elastic Audit can capture how a Laravel application executes using a Sentry-style transaction, span, and profile model.
It is independent from the audit loggers, disabled by default, and writes to two dedicated Elasticsearch index families:

- `<index_prefix>_metrics` contains searchable transactions and spans;
- `<index_prefix>_profiles` contains sampled PHP call stacks linked to their transaction.

The package observes inbound HTTP requests, completed SQL queries, queue publishing and execution, Artisan commands,
scheduled tasks, outbound Laravel HTTP calls, Redis commands, cache operations, mail sends, and notification sends.
It suppresses its own queue delivery and Elasticsearch indexing so the telemetry describes the consuming application.

Performance monitoring is part of the Elasticsearch driver (`tsitsishvili/audit-elasticsearch`, included in
`tsitsishvili/elastic-audit`) and stores only in Elasticsearch. It has no driver setting and records metrics and
profiles whichever driver the HTTP and activity logs use, but its trace page reads HTTP and activity rows from
Elasticsearch only (see [Trace explorer](#trace-explorer)). An application with only the database driver installed has
no metrics, profiles, performance dashboard or trace page, and its logs carry a trace ID only when an incoming
`traceparent` header or the log context supplies one.

## Enable and provision

Install Excimer in web and worker runtimes for production profiling. Profiling is optional; transaction/span collection
continues without it.

```bash
php artisan vendor:publish --tag=elastic-audit
php artisan elastic-audit:lifecycle-policy
php artisan elastic-audit:metrics:create-index
php artisan elastic-audit:profiles:create-index
php artisan elastic-audit:health
php artisan queue:work --queue=elastic-audit-metrics
```

```dotenv
ELASTIC_AUDIT_METRICS_ENABLED=true
ELASTIC_AUDIT_METRICS_QUEUE=elastic-audit-metrics
ELASTIC_AUDIT_METRICS_RETENTION_DAYS=30

ELASTIC_AUDIT_PROFILES_ENABLED=true
ELASTIC_AUDIT_PROFILES_DRIVER=auto
ELASTIC_AUDIT_PROFILES_SAMPLE_RATE=0.01
ELASTIC_AUDIT_PROFILES_QUEUE=elastic-audit-metrics
ELASTIC_AUDIT_PROFILES_RETENTION_DAYS=7
```

Both index families use the Elasticsearch connection in `config/log_elasticsearch.php`. Run the metrics create-index
command again after upgrading from metrics schema v2; it updates the template and rolls over the strict write mapping.

## Transaction and span model

Root operations are `kind=transaction` documents. Work performed inside a root is stored as individual `kind=span`
documents. Every document has `trace.id`, `trace.span_id`, `trace.parent_span_id`, `transaction.id`, `type`, `name`,
`outcome`, `duration_ms`, `service.*`, `execution.*`, and `retention_days`.

| Operation | Type | Kind |
| --- | --- | --- |
| Inbound route | `http.server` | transaction |
| Measured application code | `app.function` | span |
| Profiled application code | `app.function.profiled` | span |
| Queue job execution | `queue.job` | transaction |
| Artisan command | `console.command` | transaction |
| Scheduled task | `scheduled.task` | transaction |
| Completed SQL | `db.query` | span |
| Outbound Laravel HTTP | `http.client` | span |
| Queue publication | `queue.publish` | span |
| Redis command | `redis.command` | span |
| Cache operation | `cache.operation` | span |
| Mail send | `mail.send` | span |
| Notification send | `notification.send` | span |

Transactions record `transaction.span_count` and, when profiling succeeded, `transaction.profile_id`. Each category
has an independent `enabled`, `sample_rate`, and `min_duration_ms` configuration. Sampling a root off keeps only the
minimal in-memory context required to propagate its W3C sampled flag; it does not enqueue its transactions or spans.

Spans are buffered in memory until their transaction finishes. `max_spans` (`ELASTIC_AUDIT_METRICS_MAX_SPANS`, default
1000) caps that buffer per transaction; later spans are dropped, so a long import command or job cannot exhaust memory.
`span_count` counts the spans that were kept.

## Timing application code

There are two sources of function timing, and they answer different questions.

### Automatic, from the profiler

With `capture.functions.automatic=true`, the application's own frames are read
out of every captured profile and indexed as `app.function.profiled` spans. No
code is wrapped and no list is maintained: the profiler already saw every method
that ran, so the spans carry real `Class::method` names and the inclusive time
each accounted for.

```dotenv
ELASTIC_AUDIT_METRICS_FUNCTIONS_AUTOMATIC=true
ELASTIC_AUDIT_METRICS_FUNCTIONS_AUTOMATIC_LIMIT=20
ELASTIC_AUDIT_METRICS_FUNCTIONS_AUTOMATIC_MIN_DURATION_MS=1.0
```

Two properties follow from the source and are worth stating plainly. Coverage is
`profiles.sample_rate`, because only profiled transactions have frames to read.
And with the Excimer sampling driver the durations are estimates — a frame's
sample count times the sampling period — not measurements; XHProf's
instrumentation mode reports exact per-edge wall time instead. That is why these
spans carry their own type, are ranked rather than placed on the trace timeline,
and are marked `est` on the dashboard.

Frames are matched against `capture.functions.namespaces`, which defaults to the
namespace Laravel resolves for the application, so vendor and framework frames
stay out. The times are inclusive, so a caller's total contains its callees.

### Self time versus total time

Every function span records `duration_ms` (inclusive: the function and
everything it called) and `code.self_ms` (exclusive: what it spent itself).
The distinction is what separates "this function is slow" from "this function
calls something slow" — a controller action usually has a large total and almost
no self time. The dashboard can rank by either.

Self time arrives with metrics schema v4, so run
`php artisan elastic-audit:metrics:create-index` after upgrading; documents
written before the roll have no self time and sort as zero.

### Comparing windows

`/logger/metrics/functions` ranks functions by cumulative and per-call cost and
compares each against the window of equal length immediately before the selected
one, so a number becomes a direction. Functions are reported as regressed or
improved only when the average moved by more than 10% and the function ran at
least three times in *both* windows; anything thinner is left unjudged rather
than dressed up as a trend. Functions with no comparable history show as new,
and ones that stopped running show as gone.

### Explicit, from your code

`Performance::measure()` records every call exactly, whether or not the
transaction was profiled.

```php
use Tsitsishvili\ElasticAudit\Facades\Performance;

$totals = Performance::measure(
    'checkout.totals',
    fn (): Totals => $this->calculator->totals($cart),
);
```

The callback's return value passes through and its exceptions are rethrown
unchanged, so wrapping a call cannot alter behaviour; a throwing block is
recorded with `outcome=failure`. Calls nest, so an inner block is a span of the
outer one, and any query or outbound call made inside is attributed to the block
that made it. When the start and end genuinely cannot share a scope, use
`beginMeasure()`/`endMeasure()` instead.

Blocks measured outside any transaction are still recorded, with their own trace.
Timing is governed by `capture.functions`, so it can be sampled, thresholded, or
turned off like any other category. Names become an Elasticsearch `keyword`:
use a bounded label such as `checkout.totals`, never one built from user input or
a record id.

## Distributed trace context

Inbound `traceparent` and `tracestate` headers are validated and continued. The package automatically injects a child
`traceparent` into requests made with Laravel's HTTP client and adds trace context to Laravel queue payloads. A worker
continues the producer trace while creating a new queue-job transaction. Disable these independently with
`trace.propagate_http` and `trace.propagate_queue`; `trace.honor_incoming_sampled` controls whether an upstream sampled
flag of `00` suppresses local capture.

HTTP and activity audit documents written inside a trace carry its `trace.id` and `trace.span_id`, unless an explicit id
or an inbound `traceparent` already names one.

Trace stacks and suppression guards are isolated by Swoole coroutine or PHP Fiber identity, so interleaved Octane and
concurrent execution cannot merge request data into another trace. Native profiler drivers remain process-global and
refuse overlapping runs.

## PHP profiles: Excimer and XHProf

`profiles.driver=auto` prefers Excimer and falls back to modern PECL XHProf:

- Excimer is the recommended continuous-production driver. It samples wall-clock stacks at `period_ms` (10.1 ms by
  default), produces a Speedscope-compatible payload, and avoids intercepting every PHP function call.
- XHProf is an optional instrumentation driver for deeper, deliberately sampled investigations. It stores aggregated
  caller/callee edges and can include CPU and memory counters. The archived Tideways XHProf fork is not supported.

Profile sampling is evaluated after transaction sampling and defaults to 1%. `max_depth`, `max_samples`, and
`max_payload_bytes` bound collection. Source paths are omitted by default; enabling `include_paths` stores paths
relative to the application root when possible and basenames otherwise. Raw profile payloads are retrievable but are
not indexed by Elasticsearch. The dashboard uses the separately indexed `hot_frames` summary.

Profile documents have independent aliases, queue, retry options, seven-day default retention, and these commands:

```bash
php artisan elastic-audit:profiles:create-index
php artisan elastic-audit:profiles:prune
php artisan elastic-audit:profiles:rollover
```

## What is never observed

The package excludes its own work unconditionally, because measuring the
observability pipeline describes the pipeline rather than the application — and
on the `database` queue and cache drivers a job that records its own delivery
makes the metrics queue feed itself:

- its audit and telemetry delivery jobs (`LogHttpRequestJob`, `LogActivityJob`,
  `LogMetricBatchJob`, `LogProfileJob`, and their batch variants), including the
  queries they run and their publish spans;
- every enabled dashboard and the dashboard asset route, under whatever prefix
  the application mounted them on;
- the bookkeeping a long-running daemon performs between units of work. While a
  command matched by `capture.commands.exclude` owns the process, work that
  belongs to no transaction is dropped. Jobs and scheduled tasks running inside
  that daemon still produce their own root transactions.

`capture.commands.exclude` ships with two groups of Laravel commands whose
duration measures something other than application work: processes that run for
their whole lifetime (`queue:work`, `queue:listen`, `schedule:work`, `horizon`,
`horizon:supervisor`, `horizon:work`, `vapor:work`, `octane:start` and the `octane:frankenphp`, `octane:roadrunner`, and
`octane:swoole` servers it runs, `reverb:start`, `pulse:check`, `pulse:work`, `serve`, `pail`) and development
entrypoints (`tinker`, `test`, `dusk`). `php artisan test` would otherwise record
an entire suite run as one transaction and dominate the latency percentiles.

Applications exclude their own noise on top of that:

```php
'capture' => [
    // Suppressed entirely: an excluded request records no transaction and no
    // spans for the queries and outgoing calls it makes.
    'http' => ['exclude_paths' => ['up', 'health/*']],

    // Suppressed for the whole run, including the job's own queries and its
    // publish span.
    'jobs' => ['exclude' => ['App\\Jobs\\NoisyBroadcast*']],

    'outgoing_http' => ['exclude_hosts' => ['metrics.internal.example']],
    'commands'      => ['exclude' => ['queue:work', 'schedule:work']],
],
```

Paths are matched without a leading slash. All four lists are `fnmatch()`
patterns evaluated with `FNM_NOESCAPE`, so a namespaced class name is written
with ordinary backslashes.

## Privacy and cardinality

- SQL bindings are never stored. Inline string, numeric, hex, binary, and PostgreSQL dollar-quoted literals are
  normalized before the optional statement is indexed. The fingerprint is computed before statement truncation.
- HTTP bodies, headers, query strings, URL credentials, exception messages, audit identifiers, mail subjects,
  recipients, notification payloads, cache keys, Redis arguments, and scheduled command text are not captured.
- Resolved route templates/names are captured; unmatched requests use the constant `unmatched` label.
- Outbound paths normalize common dynamic identifiers. Disable `capture.outgoing_http.include_path` when static path
  segments can still contain sensitive application data.
- Scheduled task descriptions/commands are hashed by default. `scheduled_tasks.include_description=true` is an
  explicit data-storage decision and should be security-reviewed.
- Laravel only emits `QueryExecuted` for completed queries. Failed SQL is therefore not observed by this integration.
- Only Laravel's HTTP client is automatically instrumented; arbitrary Guzzle/cURL traffic is outside this package.

## Dashboard

When `dashboard.enabled=true`, the performance UI is served at `/logger/metrics` by default. It provides throughput,
average and percentile latency, failure rate, type/slow-transaction groups, a transaction list, trace waterfall, and
linked profile hot frames/raw payload. It uses the same `Dashboard::auth(...)` authorization callback as the audit
dashboards and is local-only until the application overrides that callback.
HTTP and activity audit rows appear on a trace page only when that dashboard is enabled and uses the same
`dashboard.middleware` as the performance dashboard. Rows from a disabled dashboard are left out; when it is enabled
but uses different middleware, its rows are withheld and the page says some audit data is hidden.
For this check the `Dashboard::auth(...)` callback is evaluated against each dashboard's own path (for example
`logger/http-logs`), so a callback that branches on `$request->is(...)` gives the same answer it gives when that
dashboard is opened directly. Per-dashboard restrictions are best placed in each dashboard's `dashboard.middleware`
rather than in path checks inside the shared callback.

### Trace explorer

A trace page (`/logger/metrics/traces/{traceId}`) is one timeline of everything the trace touched: spans and queue jobs
from the performance index, plus the HTTP logs and activity events written inside it, ordered by start time and
positioned against the first span. Filter chips hide a kind of row, a row can be opened to show the stored request and
response previews or an activity's before/after changes, with a link to the full log, and a queue job folds its spans
away until it is opened. A trace with no performance data still renders from its audit rows alone, with absolute times.

The page reads HTTP and activity rows from their Elasticsearch read aliases only. When HTTP or activity logs use the
database driver, a trace page shows the trace's spans and no rows from the database (rows written to Elasticsearch
before the switch still appear). A trace with neither spans nor Elasticsearch rows shows a not-found page. Find those
rows with the `trace_id` and `request_id` filters on the HTTP and activity lists, or with the MCP `explain_trace` tool,
which reads every driver.

Each audit source contributes at most 200 rows, with a notice giving the real total when there are more. A source that
fails to load shows a notice while the rest of the page renders.

The sidebar search box (`/logger/metrics/find?id=…`) takes a trace ID, a pasted `traceparent` header, a request ID or an
event ID and opens the right page: the trace page when the match carries a trace ID, otherwise the single matching log or
the log list filtered by that request ID. It searches only the HTTP and activity dashboards the viewer could open
themselves, and shows a not-found page when nothing matches. It looks request and event IDs up through each subsystem's
configured driver, so it finds rows stored in a database. A match that carries a trace ID still opens the trace page,
which shows only what Elasticsearch holds for that trace.

## Operations and testing

```bash
php artisan elastic-audit:metrics:prune
php artisan elastic-audit:metrics:rollover
php artisan elastic-audit:profiles:prune
php artisan elastic-audit:profiles:rollover
php artisan elastic-audit:health
```

Use `Bus::fake()` in application tests and assert `LogMetricBatchJob` for transactions/spans or `LogProfileJob` for a
sampled profile. Delivery is best-effort and cannot change application behavior. Terminal delivery failures emit the
sanitized `AuditOperationFailed` event with subsystem `metrics`. External monitoring is still necessary if visibility
must survive loss of the shared Elasticsearch cluster.
