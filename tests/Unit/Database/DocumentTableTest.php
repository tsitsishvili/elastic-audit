<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs on in-memory SQLite, or on the server that AUDIT_TEST_DB names (see UsesAuditDatabase), against the activity
 * log table. The store contracts cover the rest of what both stores do through this class.
 */
final class DocumentTableTest extends TestCase
{
    use UsesAuditDatabase;

    private const TABLE = 'audit_activity_logs';

    public function test_upsert_keeps_a_statement_under_four_megabytes_of_documents(): void
    {
        // About 900 KB each, so four fit in a statement and a fifth would not.
        $payload = str_repeat('x', 900_000);
        $rows    = [];

        for ($i = 0; $i < 10; $i++) {
            $rows[] = $this->row("large-{$i}", record: ['payload' => $payload]);
        }

        $inserts = $this->inserts(fn () => $this->documents()->upsert($rows));

        $this->assertSame([4, 4, 2], array_map(static fn (array $insert): int => count($insert['bindings']) / 6, $inserts));

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame($payload, $this->documents()->find("large-{$i}")['payload'] ?? null);
        }
    }

    public function test_upsert_writes_at_most_500_rows_per_statement(): void
    {
        $rows = [];

        for ($i = 0; $i < 1001; $i++) {
            $rows[] = $this->row("small-{$i}");
        }

        $inserts = $this->inserts(fn () => $this->documents()->upsert($rows));

        $this->assertSame([500, 500, 1], array_map(static fn (array $insert): int => count($insert['bindings']) / 6, $inserts));
        $this->assertSame(1001, $this->audit()->table(self::TABLE)->count());
    }

    public function test_upsert_keeps_the_last_copy_of_an_event_id(): void
    {
        $this->documents()->upsert([$this->row('event', record: ['attempt' => 1])]);
        $this->documents()->upsert([
            $this->row('event', record: ['attempt' => 2]),
            $this->row('event', record: ['attempt' => 3]),
        ]);

        $this->assertSame(1, $this->audit()->table(self::TABLE)->count());
        $this->assertSame(['event_id' => 'event', 'attempt' => 3, '_id' => 'event'], $this->documents()->find('event'));
    }

    public function test_page_sorts_ids_and_reads_only_the_page_of_documents(): void
    {
        $this->documents()->upsert([
            $this->row('early', '2026-12-16 09:00:00.000', action: 'b'),
            $this->row('late', '2026-12-16 11:00:00.000', action: 'b'),
            $this->row('middle', '2026-12-16 10:00:00.000', action: 'a'),
        ]);

        $this->audit()->enableQueryLog();

        try {
            $result = $this->documents()->page($this->documents()->query(), 1, 2, 'action', 'desc');

            $queries = array_column($this->audit()->getQueryLog(), 'query');
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // Ties are broken newest first.
        $this->assertSame(['late', 'early'], array_column($result['hits'], 'event_id'));
        $this->assertSame(3, $result['total']);

        // The count, the sorted page of ids, then the documents of those ids alone.
        $this->assertCount(3, $queries);
        $this->assertStringNotContainsString('document', $queries[1]);
        $this->assertStringContainsString('document', $queries[2]);
    }

    public function test_page_skips_a_row_pruned_between_its_page_of_ids_and_their_documents(): void
    {
        $this->documents()->upsert([
            $this->row('newest', '2026-12-16 12:00:00.000'),
            $this->row('pruned', '2026-12-16 11:00:00.000'),
            $this->row('oldest', '2026-12-16 10:00:00.000'),
        ]);

        // As soon as the page of ids is read, a prune running alongside deletes one of its rows.
        $deleted = false;

        $this->audit()->listen(function (QueryExecuted $query) use (&$deleted): void {
            if (! $deleted && $query->connectionName === $this->auditConnection && str_contains($query->sql, ' limit ')) {
                $deleted = true;

                $this->audit()->table(self::TABLE)->where('event_id', 'pruned')->delete();
            }
        });

        $result = $this->documents()->page($this->documents()->query(), 1, 25, '@timestamp', 'desc');

        $this->assertTrue($deleted, 'No page of ids was read.');
        $this->assertSame(3, $result['total']);
        $this->assertSame(['newest', 'oldest'], array_column($result['hits'], 'event_id'));
    }

    public function test_prune_deletes_in_batches_until_none_are_left(): void
    {
        $past   = DocumentTable::datetime(CarbonImmutable::now('UTC')->subDay());
        $future = DocumentTable::datetime(CarbonImmutable::now('UTC')->addDay());
        $rows   = [];

        for ($i = 0; $i < 1001; $i++) {
            $rows[] = $this->row("expired-{$i}", expiresAt: $past);
        }

        $this->documents()->upsert([...$rows, $this->row('forever'), $this->row('not-yet', expiresAt: $future)]);
        $this->audit()->enableQueryLog();

        try {
            $this->assertSame(1001, $this->documents()->prune());

            $deletes = array_values(array_filter(
                $this->audit()->getQueryLog(),
                static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'delete'),
            ));
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // Each delete names at most 1,000 ids, so no single statement holds its locks for long.
        $this->assertSame([1000, 1], array_map(static fn (array $delete): int => count($delete['bindings']), $deletes));
        $this->assertEqualsCanonicalizing(['forever', 'not-yet'], $this->audit()->table(self::TABLE)->pluck('event_id')->all());
        $this->assertSame(0, $this->documents()->prune());
    }

    public function test_distinct_lists_values_in_order_without_nulls_up_to_the_limit(): void
    {
        $this->documents()->upsert([
            $this->row('1', action: 'c'),
            $this->row('2', action: 'a'),
            $this->row('3', action: 'c'),
            $this->row('4', action: 'b'),
            $this->row('5'),
        ]);

        $this->assertSame(['a', 'b', 'c'], $this->documents()->distinct('action', 10));
        $this->assertSame(['a', 'b'], $this->documents()->distinct('action', 2));
    }

    public function test_distinct_matches_the_plain_distinct_query_and_skip_scans_on_postgresql(): void
    {
        $actions = ['', 'Zeta', 'alpha', 'Alpha', 'beta', 'ünïcode', '日本', 'alpha', 'beta', 'beta', '10', '9'];
        $rows    = [];

        foreach ($actions as $i => $action) {
            $rows[] = $this->row((string) $i, action: $action);
        }

        $rows[] = $this->row('null', action: null);
        $this->documents()->upsert($rows);

        foreach ([3, 100] as $limit) {
            $plain = $this->audit()->table(self::TABLE)->whereNotNull('action')->distinct()->orderBy('action')->limit($limit)->pluck('action')
                ->map(static fn (mixed $value): string => (string) $value)->all();

            $this->audit()->flushQueryLog();
            $this->audit()->enableQueryLog();
            $values = $this->documents()->distinct('action', $limit);
            $this->audit()->disableQueryLog();

            // MySQL and MariaDB's default collation folds case, so "alpha" and "Alpha" are one value there.
            $this->assertSame($plain, $values);
            $this->assertGreaterThanOrEqual(min($limit, 8), count($values));
            $this->assertSame(
                $this->audit()->getDriverName() === 'pgsql',
                str_starts_with((string) ($this->audit()->getQueryLog()[0]['query'] ?? ''), 'with recursive'),
            );
        }
    }

    private function documents(): DocumentTable
    {
        return new DocumentTable($this->audit(), self::TABLE, ['@timestamp' => 'occurred_at', 'action' => 'action']);
    }

    /**
     * A row with the six columns every test writes.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function row(
        string $eventId,
        string $occurredAt = '2026-12-16 10:00:00.000',
        ?string $action = null,
        ?string $expiresAt = null,
        array $record = [],
    ): array {
        return [
            'event_id'       => $eventId,
            'occurred_at'    => $occurredAt,
            'action'         => $action,
            'retention_days' => $expiresAt === null ? null : 1,
            'expires_at'     => $expiresAt,
            'document'       => DocumentTable::document(['event_id' => $eventId] + $record),
        ];
    }

    /**
     * The insert statements $write sends.
     *
     * @return list<array{query: string, bindings: array<int, mixed>, time: float|null}>
     */
    private function inserts(callable $write): array
    {
        $this->audit()->enableQueryLog();

        try {
            $write();

            return array_values(array_filter(
                $this->audit()->getQueryLog(),
                static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'insert'),
            ));
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }
    }

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }
}
