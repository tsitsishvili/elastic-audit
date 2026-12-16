<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\Database\Support\FilterRange;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;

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

    private const MAX_PER_PAGE = 200;

    /** Rows per upsert statement. */
    private const WRITE_CHUNK_ROWS = 500;

    /** Encoded documents per upsert statement, kept well under MySQL's default max_allowed_packet. */
    private const WRITE_CHUNK_BYTES = 4 * 1024 * 1024;

    /** Rows deleted per prune statement, so no single delete holds its locks for long. */
    private const PRUNE_BATCH = 1000;

    /** The same encoding the Elasticsearch client sends documents with. */
    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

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

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table,
    ) {}

    public function write(HttpLogData $data): void
    {
        $this->writeMany([$data]);
    }

    public function writeMany(iterable $items): void
    {
        $rows = [];

        foreach ($items as $data) {
            $row = $this->row($data);

            // One statement can't upsert the same key twice; the last copy wins, as a re-index would.
            $rows[$row['event_id']] = $row;
        }

        foreach ($this->chunks(array_values($rows)) as $chunk) {
            $this->query()->upsert($chunk, ['event_id'], array_values(array_diff(array_keys($chunk[0]), ['event_id'])));
        }
    }

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        $page    = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        // An unknown field falls back to newest first, whatever direction came with it.
        $known     = isset(self::SORT_COLUMNS[$sortField]);
        $column    = $known ? self::SORT_COLUMNS[$sortField] : 'occurred_at';
        $direction = $known && in_array($sortDir, ['asc', 'desc'], true) ? $sortDir : 'desc';

        $query = $this->filtered($filters);
        $total = (clone $query)->count();

        if ($column === 'occurred_at') {
            $query->orderBy('occurred_at', $direction);
        } else {
            // Rows without a value come last in both directions, as Elasticsearch sorts missing values.
            $query->orderByRaw($query->getGrammar()->wrap($column).' is null')
                ->orderBy($column, $direction)
                ->orderByDesc('occurred_at');
        }

        // The sort carries only ids, and the page's documents are read after it. Sorting rows with their documents
        // makes MySQL 8 fail with "Out of sort memory" once documents are large, and costs every database more.
        $ids = $query->orderByDesc('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->pluck('id')
            ->all();

        $rows = $ids === [] ? [] : $this->query()->whereIn('id', $ids)->get(['id', 'event_id', 'document'])->keyBy('id')->all();

        return [
            'hits'  => array_map(fn (int|string $id): array => $this->hit($rows[$id]), $ids),
            'total' => $total,
        ];
    }

    public function find(string $eventId): ?array
    {
        $row = $this->query()->where('event_id', $eventId)->first(['event_id', 'document']);

        return $row === null ? null : $this->hit($row);
    }

    public function overview(array $filters): HttpLogOverview
    {
        throw new LogicException('The database HTTP log store has no overview yet.');
    }

    public function filterOptions(): array
    {
        return [
            'providers'   => $this->distinct('provider', 50),
            'event_types' => $this->distinct('event_type', 100),
            'services'    => $this->distinct('service_name', 100),
            'executions'  => $this->distinct('execution_type', 10),
        ];
    }

    public function prune(): int
    {
        $now   = $this->datetime(CarbonImmutable::now('UTC'));
        $total = 0;

        do {
            $ids = $this->query()->where('expires_at', '<', $now)->limit(self::PRUNE_BATCH)->pluck('id')->all();

            if ($ids !== []) {
                $total += $this->query()->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::PRUNE_BATCH);

        return $total;
    }

    private function query(): Builder
    {
        return $this->connection->table($this->table);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filtered(array $filters): Builder
    {
        $query = $this->query();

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
            $query->where('occurred_at', '>=', $this->datetime($from));
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', $this->datetime($to));
        }

        return $query;
    }

    /**
     * The table row for a log, with every column taken from the record so the record stays the one source. String
     * columns hold copies cut to their width; the record in `document` keeps every value whole.
     *
     * @return array<string, mixed>
     */
    private function row(HttpLogData $data): array
    {
        $record        = HttpLogRecord::fromData($data);
        $occurredAt    = CarbonImmutable::parse((string) $record['@timestamp'], 'UTC')->utc();
        $retentionDays = $record['retention_days'];

        return ColumnWidth::fit([
            'event_id'          => $record['event_id'],
            'occurred_at'       => $this->datetime($occurredAt),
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
            'http_status_code'  => $record['http']['status_code'],
            'http_status_class' => $record['http']['status_class'],
            'http_latency_ms'   => $record['http']['latency_ms'],
            'http_timed_out'    => $record['http']['timed_out'],
            'entity_type'       => $record['entity']['type'],
            'entity_id'         => $record['entity']['id'],
            'external_id'       => $record['external']['id'],
            'success'           => $record['success'],
            'retention_days'    => $retentionDays,
            'expires_at'        => $retentionDays === null ? null : $this->datetime($occurredAt->addDays((int) $retentionDays)),
            'document'          => json_encode($record, self::JSON_FLAGS),
        ], self::COLUMN_WIDTHS);
    }

    /**
     * Splits rows into upsert statements of at most WRITE_CHUNK_ROWS rows and WRITE_CHUNK_BYTES of documents. A
     * document larger than the byte limit goes in a statement of its own.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return iterable<list<array<string, mixed>>>
     */
    private function chunks(array $rows): iterable
    {
        $chunk = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $size = strlen((string) $row['document']);

            if ($chunk !== [] && (count($chunk) >= self::WRITE_CHUNK_ROWS || $bytes + $size > self::WRITE_CHUNK_BYTES)) {
                yield $chunk;

                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $row;
            $bytes += $size;
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function hit(object $row): array
    {
        /** @var array<string, mixed> $document */
        $document = json_decode((string) $row->document, true, flags: JSON_THROW_ON_ERROR);

        return $document + ['_id' => $row->event_id];
    }

    /**
     * Distinct values of a column for the filter dropdowns, in order, capped as the Elasticsearch store caps them.
     *
     * @return list<string>
     */
    private function distinct(string $column, int $limit): array
    {
        return $this->query()
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->limit($limit)
            ->pluck($column)
            ->map(static fn (mixed $value): string => (string) $value)
            ->values()
            ->all();
    }

    private function datetime(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.v');
    }
}
