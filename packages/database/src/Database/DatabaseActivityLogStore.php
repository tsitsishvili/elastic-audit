<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\LazyCollection;
use stdClass;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Database\Support\FilterRange;
use Tsitsishvili\ElasticAudit\Database\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;

/**
 * Activity logs in a database table: a column for each field the dashboard filters or sorts on, and the whole record
 * as JSON in `document`, which is what reads return. Times are stored in UTC to the millisecond.
 */
final class DatabaseActivityLogStore implements ActivityLogStore
{
    /**
     * The width in characters of each string column a filter or sort reads, as the migration creates them. Values are
     * cut to fit (the full value stays in `document`); change this map and the migration together.
     */
    public const COLUMN_WIDTHS = [
        'action'         => 255,
        'actor_type'     => 128,
        'actor_id'       => 255,
        'entity_type'    => 128,
        'entity_id'      => 255,
        'request_id'     => 128,
        'trace_id'       => 64,
        'service_name'   => 128,
        'execution_type' => 32,
        'execution_name' => 255,
    ];

    /** Actions in the overview, as many as the Elasticsearch store lists. */
    private const OVERVIEW_ACTIONS = 20;

    /** Actor types in the overview, as many as the Elasticsearch store lists. */
    private const OVERVIEW_ACTOR_TYPES = 10;

    /** A time bucket's counts before any slot is folded into it. */
    private const EMPTY_BUCKET = ['success' => 0, 'failure' => 0];

    /** Sortable record fields (the Elasticsearch store's list) and their columns. */
    private const SORT_COLUMNS = [
        '@timestamp'   => 'occurred_at',
        'service.name' => 'service_name',
        'actor.type'   => 'actor_type',
        'action'       => 'action',
        'entity.type'  => 'entity_type',
        'success'      => 'success',
    ];

    /** Filters that match a column exactly. */
    private const TERM_FILTERS = [
        'action'         => 'action',
        'actor_type'     => 'actor_type',
        'actor_id'       => 'actor_id',
        'entity_type'    => 'entity_type',
        'entity_id'      => 'entity_id',
        'request_id'     => 'request_id',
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

    public function write(ActivityLogData $data): void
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

    public function overview(array $filters): ActivityLogOverview
    {
        // A from–to window that can't be charted is refused here, before any row is read; one that rows widen, by fill().
        $window = OverviewBuckets::fromFilters($filters);

        $total  = $successCount = $failureCount = 0;
        $totals = [];

        // Each slot's row is folded as it streams in, so nothing is kept per slot.
        foreach ($this->slots($filters) as $slot) {
            $start     = $window->bucketOf((int) $slot->slot_start);
            $bucket    = $totals[$start] ?? self::EMPTY_BUCKET;
            $successes = (int) $slot->successes;
            $failures  = (int) $slot->failures;

            $total += (int) $slot->hits;
            $successCount += $successes;
            $failureCount += $failures;

            $bucket['success'] += $successes;
            $bucket['failure'] += $failures;

            $totals[$start] = $bucket;
        }

        $buckets = [];

        foreach ($window->fill($totals, self::EMPTY_BUCKET) as $start => $bucket) {
            $buckets[] = new ActivityLogOverviewBucket(
                start: (string) $start,
                successCount: $bucket['success'],
                failureCount: $bucket['failure'],
            );
        }

        return new ActivityLogOverview(
            total: $total,
            successCount: $successCount,
            failureCount: $failureCount,
            actions: $this->actions($filters),
            distinctActions: $this->filtered($filters)->distinct()->count('action'),
            actorTypes: $this->actorTypes($filters),
            buckets: $buckets,
        );
    }

    public function filterOptions(): array
    {
        // Capped as the Elasticsearch store caps them.
        return [
            'actions'      => $this->documents->distinct('action', 100),
            'actor_types'  => $this->documents->distinct('actor_type', 10),
            'entity_types' => $this->documents->distinct('entity_type', 50),
            'services'     => $this->documents->distinct('service_name', 100),
            'executions'   => $this->documents->distinct('execution_type', 10),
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

        if (isset($filters['exclude_action_prefix']) && $filters['exclude_action_prefix'] !== '') {
            // Cut like the stored copy too, so a prefix longer than the column still excludes the rows it names.
            $prefix = ColumnWidth::cut((string) $filters['exclude_action_prefix'], self::COLUMN_WIDTHS['action']);

            $query->whereRaw($query->getGrammar()->wrap('action')." not like ? escape '!'", [self::startsWith($prefix)]);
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
     * A LIKE pattern for values that start with $prefix. LIKE's wildcards in it, and `!`, the escape character the
     * pattern is used with, are escaped, so every character matches itself on all four databases.
     */
    private static function startsWith(string $prefix): string
    {
        return strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    /**
     * The filtered rows counted per 15-minute UTC slot, with their success and failure counts. The overview's totals
     * and time buckets are folded from these in PHP, so one scan serves them all and only counts leave the database.
     *
     * Each slot is one row, and the rows are streamed, because there is one for every slot with rows: some 35,000 for
     * each year an app is never idle. Held in memory, they would cost memory in step with the span of the data. Only
     * MySQL's driver still buffers the result, at about 50 bytes a slot.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, stdClass>
     */
    private function slots(array $filters): LazyCollection
    {
        $slot = OverviewBuckets::slotExpression($this->connection, 'occurred_at');

        return $this->filtered($filters)
            ->selectRaw("{$slot} as slot_start, count(*) as hits")
            ->selectRaw('sum(case when success then 1 else 0 end) as successes')
            ->selectRaw('sum(case when not success then 1 else 0 end) as failures')
            ->groupByRaw($slot)
            ->cursor();
    }

    /**
     * The most frequent actions with their counts, ties in name order as Elasticsearch's terms aggregation breaks them.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{action: string, count: int}>
     */
    private function actions(array $filters): array
    {
        return $this->filtered($filters)
            ->whereNotNull('action')
            ->selectRaw('action, count(*) as hits')
            ->groupBy('action')
            ->orderByDesc('hits')
            ->orderBy('action')
            ->limit(self::OVERVIEW_ACTIONS)
            ->get()
            ->map(static fn (object $row): array => ['action' => (string) $row->action, 'count' => (int) $row->hits])
            ->values()
            ->all();
    }

    /**
     * Records per actor type, the most frequent first, ties in name order.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    private function actorTypes(array $filters): array
    {
        $types = [];

        $rows = $this->filtered($filters)
            ->whereNotNull('actor_type')
            ->selectRaw('actor_type, count(*) as hits')
            ->groupBy('actor_type')
            ->orderByDesc('hits')
            ->orderBy('actor_type')
            ->limit(self::OVERVIEW_ACTOR_TYPES)
            ->get();

        foreach ($rows as $row) {
            $types[(string) $row->actor_type] = (int) $row->hits;
        }

        return $types;
    }

    /**
     * The table row for a log, with every column taken from the record so the record stays the one source. String
     * columns hold copies cut to their width and numbers clamped to their column's range; the record in `document`
     * keeps every value whole.
     *
     * @return array<string, mixed>
     */
    private function row(ActivityLogData $data): array
    {
        $record        = ActivityLogRecord::fromData($data);
        $occurredAt    = CarbonImmutable::parse((string) $record['@timestamp'], 'UTC')->utc();
        $retentionDays = ColumnWidth::clamp($record['retention_days'], ColumnWidth::SMALL_INTEGER_MAX);

        return ColumnWidth::fit([
            'event_id'       => $record['event_id'],
            'occurred_at'    => DocumentTable::datetime($occurredAt),
            'action'         => $record['action'],
            'actor_type'     => $record['actor']['type'],
            'actor_id'       => $record['actor']['id'],
            'entity_type'    => $record['entity']['type'],
            'entity_id'      => $record['entity']['id'],
            'request_id'     => $record['request_id'],
            'trace_id'       => $record['trace']['id'],
            'service_name'   => $record['service']['name'],
            'execution_type' => $record['execution']['type'],
            'execution_name' => $record['execution']['name'],
            'success'        => $record['success'],
            'retention_days' => $retentionDays,
            'expires_at'     => $retentionDays === null ? null : DocumentTable::datetime($occurredAt->addDays($retentionDays)),
            'document'       => DocumentTable::document($record),
        ], self::COLUMN_WIDTHS);
    }
}
