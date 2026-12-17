<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\LazyCollection;
use stdClass;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Database\Support\FilterRange;
use Tsitsishvili\ElasticAudit\Database\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;

/**
 * HTTP logs in a database table: a column for each field the dashboard filters or sorts on, and the whole record as
 * JSON in `document`, which is what reads return. Times are stored in UTC to the millisecond.
 */
final class DatabaseHttpLogStore implements HttpLogStore
{
    /**
     * The width in characters of each string column a filter or sort reads, as the migration creates them. Values are
     * cut to fit (the full value stays in `document`); change this map and the migration together.
     */
    public const COLUMN_WIDTHS = [
        'provider'          => 64,
        'event_type'        => 128,
        'direction'         => 16,
        'request_id'        => 128,
        'trace_id'          => 64,
        'service_name'      => 128,
        'execution_type'    => 32,
        'execution_name'    => 255,
        'http_method'       => 16,
        'http_path'         => 1024,
        'http_status_class' => 8,
        'entity_type'       => 128,
        'entity_id'         => 255,
        'external_id'       => 255,
    ];

    /** Providers in the overview, as many as the Elasticsearch store lists. */
    private const OVERVIEW_PROVIDERS = 20;

    /** Status classes in the overview, as many as the Elasticsearch store lists. */
    private const OVERVIEW_STATUS_CLASSES = 10;

    /** A time bucket's totals before any slot is folded into it. */
    private const EMPTY_BUCKET = ['count' => 0, 'status_classes' => [], 'latency_sum' => 0, 'latency_count' => 0];

    /** Sortable record fields (the Elasticsearch store's list) and their columns. */
    private const SORT_COLUMNS = [
        '@timestamp'       => 'occurred_at',
        'service.name'     => 'service_name',
        'provider'         => 'provider',
        'event_type'       => 'event_type',
        'direction'        => 'direction',
        'http.method'      => 'http_method',
        'http.path'        => 'http_path',
        'http.status_code' => 'http_status_code',
        'http.latency_ms'  => 'http_latency_ms',
        'entity.type'      => 'entity_type',
        'success'          => 'success',
    ];

    /** Filters that match a column exactly. */
    private const TERM_FILTERS = [
        'provider'       => 'provider',
        'event_type'     => 'event_type',
        'direction'      => 'direction',
        'status_class'   => 'http_status_class',
        'entity_id'      => 'entity_id',
        'request_id'     => 'request_id',
        'external_id'    => 'external_id',
        'trace_id'       => 'trace_id',
        'service'        => 'service_name',
        'execution_type' => 'execution_type',
        'execution_name' => 'execution_name',
    ];

    private readonly DocumentTable $documents;

    public function __construct(
        private readonly ConnectionInterface $connection,
        string $table,
    ) {
        $this->documents = new DocumentTable($connection, $table, self::SORT_COLUMNS);
    }

    public function write(HttpLogData $data): void
    {
        $this->writeMany([$data]);
    }

    public function writeMany(iterable $items): void
    {
        $rows = [];

        foreach ($items as $data) {
            $rows[] = $this->row($data);
        }

        $this->documents->upsert($rows);
    }

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return $this->documents->page($this->filtered($filters), $page, $perPage, $sortField, $sortDir);
    }

    public function find(string $eventId): ?array
    {
        return $this->documents->find($eventId);
    }

    public function overview(array $filters): HttpLogOverview
    {
        // A from–to window that can't be charted is refused here, before any row is read; one that rows widen, by fill().
        $window = OverviewBuckets::fromFilters($filters);

        [$statusClasses, $directions] = $this->classesAndDirections($filters);

        $classes = array_map(strval(...), array_keys($statusClasses));
        $total   = $successCount = $timeoutCount = $latencySum = $latencyCount = 0;
        $totals  = [];

        // Each slot's row is folded as it streams in, so nothing is kept per slot.
        foreach ($this->slots($filters, $classes) as $slot) {
            $start     = $window->bucketOf((int) $slot->slot_start);
            $bucket    = $totals[$start] ?? self::EMPTY_BUCKET;
            $hits      = (int) $slot->hits;
            $latency   = (int) $slot->latency_sum;
            $latencies = (int) $slot->latency_count;

            $total += $hits;
            $successCount += (int) $slot->successes;
            $timeoutCount += (int) $slot->timeouts;
            $latencySum += $latency;
            $latencyCount += $latencies;

            $bucket['count'] += $hits;
            $bucket['latency_sum'] += $latency;
            $bucket['latency_count'] += $latencies;

            // A request without a status (one that timed out) counts in its bucket but in no status class.
            foreach ($classes as $i => $class) {
                $classHits = (int) $slot->{"class_{$i}"};

                if ($classHits > 0) {
                    $bucket['status_classes'][$class] = ($bucket['status_classes'][$class] ?? 0) + $classHits;
                }
            }

            $totals[$start] = $bucket;
        }

        return new HttpLogOverview(
            total: $total,
            statusClasses: $statusClasses,
            successCount: $successCount,
            timeoutCount: $timeoutCount,
            directions: $directions,
            latencyAvgMs: self::average($latencySum, $latencyCount),
            latencyP95Ms: $this->latencyP95($filters, $latencyCount),
            providers: $this->providers($filters),
            buckets: $this->buckets($window->fill($totals, self::EMPTY_BUCKET)),
        );
    }

    public function filterOptions(): array
    {
        // Capped as the Elasticsearch store caps them.
        return [
            'providers'   => $this->documents->distinct('provider', 50),
            'event_types' => $this->documents->distinct('event_type', 100),
            'services'    => $this->documents->distinct('service_name', 100),
            'executions'  => $this->documents->distinct('execution_type', 10),
        ];
    }

    public function prune(): int
    {
        return $this->documents->prune();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filtered(array $filters): Builder
    {
        $query = $this->documents->query();

        foreach (self::TERM_FILTERS as $key => $column) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                // Cut like the stored copy, so a value longer than the column still finds its row.
                $query->where($column, ColumnWidth::cut((string) $filters[$key], self::COLUMN_WIDTHS[$column]));
            }
        }

        if (isset($filters['success']) && $filters['success'] !== '') {
            $query->where('success', filter_var($filters['success'], FILTER_VALIDATE_BOOL));
        }

        // Timeout only narrows: a false or empty value leaves the results unfiltered.
        if (isset($filters['timeout']) && filter_var($filters['timeout'], FILTER_VALIDATE_BOOL)) {
            $query->where('http_timed_out', true);
        }

        [$from, $to] = FilterRange::fromFilters($filters);

        if ($from !== null) {
            $query->where('occurred_at', '>=', DocumentTable::datetime($from));
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', DocumentTable::datetime($to));
        }

        return $query;
    }

    /**
     * Requests per status class (the top ten) and per direction, each most first, from one scan grouped by both. The
     * classes found are the ones the slot query counts.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private function classesAndDirections(array $filters): array
    {
        $classes = $directions = [];

        // At most one row per pair of values, a handful in all.
        $rows = $this->filtered($filters)
            ->selectRaw('http_status_class, direction, count(*) as hits')
            ->groupBy('http_status_class', 'direction')
            ->get();

        foreach ($rows as $row) {
            $class     = $row->http_status_class === null ? null : (string) $row->http_status_class;
            $direction = $row->direction === null ? null : (string) $row->direction;

            if ($class !== null) {
                $classes[$class] = ($classes[$class] ?? 0) + (int) $row->hits;
            }

            if ($direction !== null) {
                $directions[$direction] = ($directions[$direction] ?? 0) + (int) $row->hits;
            }
        }

        return [array_slice(self::ranked($classes), 0, self::OVERVIEW_STATUS_CLASSES, true), self::ranked($directions)];
    }

    /**
     * The filtered rows counted per 15-minute UTC slot, with their latency sums and counts, their success and timeout
     * counts, and a count for each of $classes (`class_0`, `class_1`...). The overview's totals and time buckets are
     * folded from these in PHP, so one scan serves them all and only counts and sums leave the database. Averages are
     * taken from sums, because MySQL's AVG() of an integer column keeps only four decimals.
     *
     * Each slot is one row, and the rows are streamed, because there is one for every slot with rows: some 35,000 for
     * each year an app is never idle. Held in memory, they would cost memory in step with the span of the data. Only
     * MySQL's driver still buffers the result, at about 50 bytes a slot (some 1.7 MB for each such year).
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $classes
     * @return LazyCollection<int, stdClass>
     */
    private function slots(array $filters, array $classes): LazyCollection
    {
        $slot  = OverviewBuckets::slotExpression($this->connection, 'occurred_at');
        $query = $this->filtered($filters)
            ->selectRaw("{$slot} as slot_start, count(*) as hits")
            ->selectRaw('sum(http_latency_ms) as latency_sum, count(http_latency_ms) as latency_count')
            ->selectRaw('sum(case when success then 1 else 0 end) as successes')
            ->selectRaw('sum(case when http_timed_out then 1 else 0 end) as timeouts');

        foreach ($classes as $i => $class) {
            $query->selectRaw("sum(case when http_status_class = ? then 1 else 0 end) as class_{$i}", [$class]);
        }

        return $query->groupByRaw($slot)->cursor();
    }

    /**
     * The top providers by request count, ties in name order as Elasticsearch's terms aggregation breaks them, each
     * with its average latency.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{provider: string, count: int, latency_avg_ms: ?float}>
     */
    private function providers(array $filters): array
    {
        return $this->filtered($filters)
            ->whereNotNull('provider')
            ->selectRaw('provider, count(*) as hits, sum(http_latency_ms) as latency_sum, count(http_latency_ms) as latency_count')
            ->groupBy('provider')
            ->orderByDesc('hits')
            ->orderBy('provider')
            ->limit(self::OVERVIEW_PROVIDERS)
            ->get()
            ->map(static fn (object $row): array => [
                'provider'       => (string) $row->provider,
                'count'          => (int) $row->hits,
                'latency_avg_ms' => self::average((int) $row->latency_sum, (int) $row->latency_count),
            ])
            ->values()
            ->all();
    }

    /**
     * The 95th percentile latency by nearest rank: the value at rank ceil(0.95 * n) among the n latencies in
     * ascending order, read with one ordered query that skips to it.
     *
     * @param  array<string, mixed>  $filters
     */
    private function latencyP95(array $filters, int $latencyCount): ?float
    {
        if ($latencyCount === 0) {
            return null;
        }

        $rank  = intdiv(95 * $latencyCount + 99, 100);
        $value = $this->filtered($filters)
            ->whereNotNull('http_latency_ms')
            ->orderBy('http_latency_ms')
            ->offset($rank - 1)
            ->value('http_latency_ms');

        return $value === null ? null : (float) $value;
    }

    /**
     * The overview's time buckets, from the totals of every bucket in the window.
     *
     * @param  array<string, array{count: int, status_classes: array<string, int>, latency_sum: int, latency_count: int}>  $totals  by bucket start, in order
     * @return list<HttpLogOverviewBucket>
     */
    private function buckets(array $totals): array
    {
        $buckets = [];

        foreach ($totals as $start => $bucket) {
            $buckets[] = new HttpLogOverviewBucket(
                start: (string) $start,
                count: $bucket['count'],
                statusClasses: self::ranked($bucket['status_classes']),
                latencyAvgMs: self::average($bucket['latency_sum'], $bucket['latency_count']),
                // A percentile per bucket would take a query per bucket; the latency chart hides the line when null.
                latencyP95Ms: null,
            );
        }

        return $buckets;
    }

    /**
     * Counts most first, ties in key order, as Elasticsearch's terms aggregation orders its buckets.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private static function ranked(array $counts): array
    {
        uksort($counts, static fn (int|string $a, int|string $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        return $counts;
    }

    private static function average(int $sum, int $count): ?float
    {
        return $count === 0 ? null : $sum / $count;
    }

    /**
     * The table row for a log, with every column taken from the record so the record stays the one source. String
     * columns hold copies cut to their width and numbers clamped to their column's range; the record in `document`
     * keeps every value whole.
     *
     * @return array<string, mixed>
     */
    private function row(HttpLogData $data): array
    {
        $record        = HttpLogRecord::fromData($data);
        $occurredAt    = CarbonImmutable::parse((string) $record['@timestamp'], 'UTC')->utc();
        $retentionDays = ColumnWidth::clamp($record['retention_days'], ColumnWidth::SMALL_INTEGER_MAX);

        return ColumnWidth::fit([
            'event_id'          => $record['event_id'],
            'occurred_at'       => DocumentTable::datetime($occurredAt),
            'provider'          => $record['provider'],
            'event_type'        => $record['event_type'],
            'direction'         => $record['direction'],
            'request_id'        => $record['request_id'],
            'trace_id'          => $record['trace']['id'],
            'service_name'      => $record['service']['name'],
            'execution_type'    => $record['execution']['type'],
            'execution_name'    => $record['execution']['name'],
            'http_method'       => $record['http']['method'],
            'http_path'         => $record['http']['path'],
            'http_status_code'  => ColumnWidth::clamp($record['http']['status_code'], ColumnWidth::SMALL_INTEGER_MAX),
            'http_status_class' => $record['http']['status_class'],
            'http_latency_ms'   => ColumnWidth::clamp($record['http']['latency_ms'], ColumnWidth::INTEGER_MAX),
            'http_timed_out'    => $record['http']['timed_out'],
            'entity_type'       => $record['entity']['type'],
            'entity_id'         => $record['entity']['id'],
            'external_id'       => $record['external']['id'],
            'success'           => $record['success'],
            'retention_days'    => $retentionDays,
            'expires_at'        => $retentionDays === null ? null : DocumentTable::datetime($occurredAt->addDays($retentionDays)),
            'document'          => DocumentTable::document($record),
        ], self::COLUMN_WIDTHS);
    }
}
