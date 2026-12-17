<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The operations both database stores run on their table and that don't depend on the kind of record: upserts by
 * `event_id`, paged and sorted reads, lookup by event id, distinct values and pruning.
 *
 * The table has an auto-increment `id`, a unique `event_id`, `occurred_at` and `expires_at` in UTC to the millisecond,
 * a column for each field a filter or sort reads, and the whole record as JSON text in `document`, which is what reads
 * return. A store builds the rows and the filtered queries; this class runs them.
 */
final class DocumentTable
{
    private const MAX_PER_PAGE = 200;

    /** Rows per upsert statement. */
    private const WRITE_CHUNK_ROWS = 500;

    /** Encoded documents per upsert statement, kept well under MySQL's default max_allowed_packet. */
    private const WRITE_CHUNK_BYTES = 4 * 1024 * 1024;

    /** Rows deleted per prune statement, so no single delete holds its locks for long. */
    private const PRUNE_BATCH = 1000;

    /** The same encoding the Elasticsearch client sends documents with. */
    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * @param  array<string, string>  $sortColumns  sortable record fields and the columns they sort by
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table,
        private readonly array $sortColumns,
    ) {}

    /**
     * A record as the `document` column holds it.
     *
     * @param  array<string, mixed>  $record
     */
    public static function document(array $record): string
    {
        return json_encode($record, self::JSON_FLAGS);
    }

    /**
     * A time as the datetime columns hold it: UTC to the millisecond.
     */
    public static function datetime(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.v');
    }

    public function query(): Builder
    {
        return $this->connection->table($this->table);
    }

    /**
     * Writes rows, replacing any with the same `event_id`, in statements of at most WRITE_CHUNK_ROWS rows and
     * WRITE_CHUNK_BYTES of documents. Every row has the same columns, `event_id` and `document` among them.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function upsert(iterable $rows): void
    {
        $unique = [];

        foreach ($rows as $row) {
            // One statement can't upsert the same key twice; the last copy wins, as a re-index would.
            $unique[$row['event_id']] = $row;
        }

        foreach ($this->chunks(array_values($unique)) as $chunk) {
            $this->query()->upsert($chunk, ['event_id'], array_values(array_diff(array_keys($chunk[0]), ['event_id'])));
        }
    }

    /**
     * A page of the records a filtered query selects, sorted by a record field, and how many it selects in all.
     *
     * `perPage` is capped at MAX_PER_PAGE, as the Elasticsearch stores cap it. Ties are broken newest first.
     *
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function page(Builder $filtered, int $page, int $perPage, string $sortField, string $sortDir): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        // An unknown field falls back to newest first, whatever direction came with it.
        $known     = isset($this->sortColumns[$sortField]);
        $column    = $known ? $this->sortColumns[$sortField] : 'occurred_at';
        $direction = $known && in_array($sortDir, ['asc', 'desc'], true) ? $sortDir : 'desc';

        $query = clone $filtered;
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
        $hits = [];

        // In the sorted order. A row pruned since its id was read is left out.
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $hits[] = $this->hit($rows[$id]);
            }
        }

        return ['hits' => $hits, 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $eventId): ?array
    {
        $row = $this->query()->where('event_id', $eventId)->first(['event_id', 'document']);

        return $row === null ? null : $this->hit($row);
    }

    /**
     * Distinct values of a column for the filter dropdowns, in order, without nulls, at most $limit of them.
     *
     * @return list<string>
     */
    public function distinct(string $column, int $limit): array
    {
        $values = $this->connection instanceof Connection && $this->connection->getDriverName() === 'pgsql'
            ? $this->skipScan($column, $limit)
            : $this->query()->whereNotNull($column)->distinct()->orderBy($column)->limit($limit)->pluck($column)->all();

        return array_values(array_map(static fn (mixed $value): string => (string) $value, $values));
    }

    /**
     * Deletes the rows whose `expires_at` has passed, PRUNE_BATCH ids per statement, and returns how many it deleted.
     * Rows without an `expires_at` are kept forever.
     */
    public function prune(): int
    {
        $now   = self::datetime(CarbonImmutable::now('UTC'));
        $total = 0;

        do {
            $ids = $this->query()->where('expires_at', '<', $now)->limit(self::PRUNE_BATCH)->pluck('id')->all();

            if ($ids !== []) {
                $total += $this->query()->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::PRUNE_BATCH);

        return $total;
    }

    /**
     * The same values as the plain DISTINCT query, read with a recursive skip scan of the column's index: each step
     * jumps to the next larger value. PostgreSQL before 18 has no skip scan of its own, so its DISTINCT reads every
     * index entry; this reads one per distinct value, and the outer LIMIT stops the recursion early.
     *
     * @return list<mixed>
     */
    private function skipScan(string $column, int $limit): array
    {
        $grammar = $this->query()->getGrammar();
        $value   = $grammar->wrap($column);
        $table   = $grammar->wrapTable($this->table);

        $sql = 'with recursive skip_scan(value) as ('
            ."(select {$value} from {$table} where {$value} is not null order by {$value} limit 1)"
            .' union all'
            ." select (select {$value} from {$table} where {$value} > skip_scan.value order by {$value} limit 1)"
            .' from skip_scan where skip_scan.value is not null'
            .') select value from skip_scan where value is not null limit ?';

        return array_column($this->connection->select($sql, [$limit]), 'value');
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
}
