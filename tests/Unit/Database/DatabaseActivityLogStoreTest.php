<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Database\DatabaseActivityLogStore;
use Tsitsishvili\ElasticAudit\Tests\Contracts\ActivityLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs the activity log store contract on the database driver: in-memory SQLite by default, or the server that
 * AUDIT_TEST_DB names (see UsesAuditDatabase).
 */
final class DatabaseActivityLogStoreTest extends ActivityLogStoreContractTest
{
    use UsesAuditDatabase;

    public function test_the_database_driver_resolves_the_database_store(): void
    {
        config()->set('activity_logs.driver', 'database');

        $this->assertInstanceOf(DatabaseActivityLogStore::class, $this->app->make(ActivityLogStore::class));
    }

    public function test_the_store_uses_the_configured_connection_and_table(): void
    {
        config()->set('audit_database.tables.activity_logs', 'custom_activity_logs');
        $this->migrateAuditDatabase(fresh: true);

        $data = LogDataFactory::activity();

        $this->store()->write($data);

        $this->assertSame(1, $this->audit()->table('custom_activity_logs')->where('event_id', $data->eventId)->count());
        $this->assertSame($data->eventId, $this->store()->find($data->eventId)['event_id'] ?? null);
    }

    public function test_write_many_splits_large_batches(): void
    {
        $metadata = ['payload' => str_repeat('x', 900_000)];
        $rows     = [];

        for ($i = 0; $i < 10; $i++) {
            $rows[] = LogDataFactory::activity(['metadata' => $metadata]);
        }

        $this->audit()->enableQueryLog();

        try {
            $this->store()->writeMany($rows);

            $inserts = array_filter(
                $this->audit()->getQueryLog(),
                static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'insert'),
            );
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        $this->assertGreaterThanOrEqual(3, count($inserts));
        $this->assertSame(10, $this->store()->search([])['total']);

        foreach ($rows as $row) {
            $this->assertSame($metadata, $this->store()->find($row->eventId)['metadata'] ?? null);
        }
    }

    public function test_app_timezone_does_not_shift_stored_times(): void
    {
        $defaultTimezone = date_default_timezone_get();

        config()->set('app.timezone', 'Asia/Tbilisi');
        date_default_timezone_set('Asia/Tbilisi');

        try {
            $data = LogDataFactory::activity(['timestamp' => '2026-12-16T10:00:00.000Z', 'retentionDays' => 30]);

            $this->store()->write($data);

            $row = $this->audit()->table('audit_activity_logs')->where('event_id', $data->eventId)->first();

            $this->assertNotNull($row);
            $this->assertSame('2026-12-16 10:00:00.000', $this->utc($row->occurred_at));
            $this->assertSame('2027-01-15 10:00:00.000', $this->utc($row->expires_at));
            $this->assertSame('2026-12-16T10:00:00.000Z', $this->store()->find($data->eventId)['@timestamp'] ?? null);

            $found = $this->store()->search(['from' => '2026-12-16T10:00', 'to' => '2026-12-16T10:00', 'timezone' => 'UTC']);

            $this->assertSame([$data->eventId], array_column($found['hits'], 'event_id'));
        } finally {
            date_default_timezone_set($defaultTimezone);
        }
    }

    #[DataProvider('overLongCharacters')]
    public function test_over_long_values_are_written_and_read_back_whole(string $character): void
    {
        $action    = str_repeat($character, 300);
        $requestId = str_repeat($character, 300);
        $long      = LogDataFactory::activity(['action' => $action, 'requestId' => $requestId]);
        $other     = LogDataFactory::activity(['action' => 'order.updated', 'requestId' => 'req-other']);

        $this->store()->writeMany([$long, $other]);

        $found = $this->store()->find($long->eventId);

        $this->assertSame($action, $found['action'] ?? null);
        $this->assertSame($requestId, $found['request_id'] ?? null);

        foreach ([['action' => $action], ['request_id' => $requestId]] as $filters) {
            $result = $this->store()->search($filters);

            $this->assertSame([$long->eventId], array_column($result['hits'], 'event_id'));
            $this->assertSame($action, $result['hits'][0]['action']);
        }

        // A prefix longer than the column is cut like the stored copy, so it still excludes the row it names.
        $excluded = $this->store()->search(['exclude_action_prefix' => str_repeat($character, 280)]);

        $this->assertSame([$other->eventId], array_column($excluded['hits'], 'event_id'));

        // The columns hold whole characters up to their width.
        $row = $this->audit()->table('audit_activity_logs')->where('event_id', $long->eventId)->first();

        $this->assertNotNull($row);
        $this->assertSame(mb_substr($action, 0, 255, 'UTF-8'), $row->action);
        $this->assertSame(mb_substr($requestId, 0, 128, 'UTF-8'), $row->request_id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function overLongCharacters(): iterable
    {
        yield 'ASCII' => ['a'];

        yield 'two-byte' => ['ü'];

        yield 'four-byte' => ['😀'];
    }

    public function test_exclude_action_prefix_matches_the_escape_character_and_backslashes_literally(): void
    {
        $bang      = LogDataFactory::activity(['action' => 'a!b.x']);
        $backslash = LogDataFactory::activity(['action' => 'a\\b.x']);
        $plain     = LogDataFactory::activity(['action' => 'ab.x']);

        $this->store()->writeMany([$bang, $backslash, $plain]);

        $this->assertEqualsCanonicalizing(
            [$backslash->eventId, $plain->eventId],
            array_column($this->store()->search(['exclude_action_prefix' => 'a!b'])['hits'], 'event_id'),
        );
        $this->assertEqualsCanonicalizing(
            [$bang->eventId, $plain->eventId],
            array_column($this->store()->search(['exclude_action_prefix' => 'a\\b'])['hits'], 'event_id'),
        );
    }

    public function test_column_widths_match_the_migration(): void
    {
        $columns = [];

        foreach (Schema::connection($this->auditConnection)->getColumns('audit_activity_logs') as $column) {
            $columns[$column['name']] = $column;
        }

        // Every string column but the event id has a width in the map.
        $strings = array_keys(array_filter($columns, static fn (array $column): bool => $column['type_name'] === 'varchar'));

        $this->assertEqualsCanonicalizing(
            array_keys(DatabaseActivityLogStore::COLUMN_WIDTHS),
            array_values(array_diff($strings, ['event_id'])),
        );

        // SQLite keeps no varchar length; MySQL, MariaDB and PostgreSQL report it in the type, e.g. varchar(255).
        foreach (DatabaseActivityLogStore::COLUMN_WIDTHS as $name => $width) {
            if (preg_match('/\((\d+)\)/', (string) $columns[$name]['type'], $length) === 1) {
                $this->assertSame($width, (int) $length[1], "Width of {$name}");
            }
        }
    }

    public function test_filter_options_are_capped_as_elasticsearch_caps_them(): void
    {
        $rows = [];

        for ($i = 0; $i < 101; $i++) {
            $rows[] = LogDataFactory::activity([
                'action'     => sprintf('action.%03d', $i),
                'actorType'  => sprintf('actor-%03d', $i),
                'entityType' => sprintf('entity-%03d', $i),
                'source'     => LogDataFactory::source(serviceName: sprintf('service-%03d', $i), executionType: sprintf('exec-%03d', $i)),
            ]);
        }

        $this->store()->writeMany($rows);

        $options = $this->store()->filterOptions();

        $this->assertCount(100, $options['actions']);
        $this->assertCount(10, $options['actor_types']);
        $this->assertCount(50, $options['entity_types']);
        $this->assertCount(100, $options['services']);
        $this->assertCount(10, $options['executions']);
    }

    public function test_prune_deletes_in_batches_until_none_are_left(): void
    {
        $twoDaysAgo = CarbonImmutable::now('UTC')->subDays(2)->format('Y-m-d\TH:i:s.v\Z');
        $rows       = [];

        for ($i = 0; $i < 1001; $i++) {
            $rows[] = LogDataFactory::activity(['retentionDays' => 1, 'timestamp' => $twoDaysAgo]);
        }

        $forever = LogDataFactory::activity(['retentionDays' => null, 'timestamp' => $twoDaysAgo]);

        $this->store()->writeMany([...$rows, $forever]);
        $this->audit()->enableQueryLog();

        try {
            $this->assertSame(1001, $this->store()->prune());

            $deletes = array_values(array_filter(
                $this->audit()->getQueryLog(),
                static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'delete'),
            ));
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // Each delete names at most 1,000 ids, so no single statement holds its locks for long.
        $this->assertGreaterThanOrEqual(2, count($deletes));

        foreach ($deletes as $delete) {
            $this->assertLessThanOrEqual(1000, count($delete['bindings']));
        }

        $this->assertSame(1001, array_sum(array_map(static fn (array $delete): int => count($delete['bindings']), $deletes)));
        $this->assertSame([$forever->eventId], array_column($this->store()->search([])['hits'], 'event_id'));
        $this->assertSame(0, $this->store()->prune());
    }

    public function test_search_skips_a_row_pruned_between_its_page_of_ids_and_their_documents(): void
    {
        $newest = LogDataFactory::activity(['timestamp' => '2026-12-16T12:00:00.000Z']);
        $pruned = LogDataFactory::activity(['timestamp' => '2026-12-16T11:00:00.000Z']);
        $oldest = LogDataFactory::activity(['timestamp' => '2026-12-16T10:00:00.000Z']);

        $this->store()->writeMany([$newest, $pruned, $oldest]);

        // As soon as the page of ids is read, a prune running alongside deletes one of its rows.
        $deleted = false;

        $this->audit()->listen(function (QueryExecuted $query) use (&$deleted, $pruned): void {
            if (! $deleted && $query->connectionName === $this->auditConnection && str_contains($query->sql, ' limit ')) {
                $deleted = true;

                $this->audit()->table('audit_activity_logs')->where('event_id', $pruned->eventId)->delete();
            }
        });

        $result = $this->store()->search([]);

        $this->assertTrue($deleted, 'No page of ids was read.');
        $this->assertSame(3, $result['total']);
        $this->assertSame([$newest->eventId, $oldest->eventId], array_column($result['hits'], 'event_id'));
    }

    #[Group('overview')]
    public function test_overview_lists_the_top_actions_and_actor_types(): void
    {
        // 25 actions and 12 actor types: action.NN and actor-NN appear NN + 1 times, so the most frequent are the last.
        $rows = [];

        for ($i = 0; $i < 25; $i++) {
            for ($n = 0; $n <= $i; $n++) {
                $rows[] = LogDataFactory::activity([
                    'action'    => sprintf('action.%02d', $i),
                    'actorType' => sprintf('actor-%02d', min($i, 11)),
                ]);
            }
        }

        $this->store()->writeMany($rows);

        $overview = $this->store()->overview([]);

        $this->assertSame(325, $overview->total);
        $this->assertSame(25, $overview->distinctActions);
        $this->assertSame(
            array_map(static fn (int $i): array => ['action' => sprintf('action.%02d', $i), 'count' => $i + 1], range(24, 5)),
            $overview->actions,
        );

        // actor-11 holds actions 11 to 24: 12 + 13 + ... + 25 rows.
        $actorTypes = ['actor-11' => array_sum(range(12, 25))];

        foreach (range(10, 2) as $i) {
            $actorTypes[sprintf('actor-%02d', $i)] = $i + 1;
        }

        $this->assertSame($actorTypes, $overview->actorTypes);
    }

    #[Group('overview')]
    public function test_overview_aggregates_in_the_database(): void
    {
        $start = CarbonImmutable::parse('2026-12-16T10:00:00Z');
        $rows  = [];

        for ($i = 1; $i <= 50; $i++) {
            $rows[] = LogDataFactory::activity([
                'success'   => $i % 5 !== 0,
                'timestamp' => $start->addMinutes($i * 7)->format('Y-m-d\TH:i:s.v\Z'),
            ]);
        }

        $this->store()->writeMany($rows);
        $this->audit()->enableQueryLog();

        try {
            $overview = $this->store()->overview([
                'from'     => '2026-12-16T10:00',
                'to'       => '2026-12-16T18:00',
                'timezone' => 'Europe/Berlin',
                'interval' => '1h',
            ]);

            $queries = array_column($this->audit()->getQueryLog(), 'query');
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // Time buckets, top actions, distinct actions and actor types: each groups or counts in SQL, none reads rows.
        $this->assertCount(4, $queries);

        foreach ($queries as $query) {
            $this->assertStringNotContainsString('document', $query);
        }

        $this->assertSame(50, $overview->total);
        $this->assertSame([40, 10], [$overview->successCount, $overview->failureCount]);
        $this->assertCount(9, $overview->buckets);
        $this->assertSame(
            [40, 10],
            [
                array_sum(array_map(static fn ($bucket): int => $bucket->successCount, $overview->buckets)),
                array_sum(array_map(static fn ($bucket): int => $bucket->failureCount, $overview->buckets)),
            ],
        );
    }

    #[Group('overview')]
    public function test_overview_memory_does_not_grow_with_the_slots_that_have_rows(): void
    {
        // Two years with a record in every 15 minutes, a quiet app that is never idle: 70,080 slots and rows. Held as
        // PHP objects, a row per slot costs about 500 bytes (some 35 MB in all), so only an overview that keeps nothing
        // per slot stays under 16 MB. What it does use is a fixed amount and, on MySQL, the driver's buffer of one row
        // per slot (about 3 MB here).
        $first = CarbonImmutable::parse('2024-12-16T00:00:00Z');
        $slots = 2 * 365 * 96;

        $this->seedSlots($first, $slots);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $overview = $this->store()->overview(['timezone' => 'UTC', 'interval' => '1d']);

        $growth = memory_get_peak_usage() - $before;

        $this->assertSame($slots, $overview->total);
        $this->assertSame([$slots / 2, $slots / 2], [$overview->successCount, $overview->failureCount]);
        $this->assertCount(730, $overview->buckets);
        $this->assertLessThan(16 * 1024 * 1024, $growth, sprintf('The overview grew memory by %.1f MB.', $growth / 1024 / 1024));
    }

    #[Group('overview')]
    public function test_overview_refuses_a_window_with_too_many_buckets_before_reading_rows(): void
    {
        $this->store()->write(LogDataFactory::activity());
        $this->audit()->enableQueryLog();

        try {
            $this->store()->overview(['from' => '0001-01-01', 'to' => '9999-12-31', 'timezone' => 'UTC', 'interval' => '1h']);

            $this->fail('The overview listed a window of 87 million hours.');
        } catch (RuntimeException $e) {
            $this->assertSame('The overview window spans more than 65536 hourly buckets; narrow the date range.', $e->getMessage());
            $this->assertSame([], $this->audit()->getQueryLog());
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }
    }

    #[Group('overview')]
    public function test_overview_refuses_an_inverted_window_before_reading_rows(): void
    {
        // Elasticsearch refuses the same window: "extended_bounds.min cannot be greater than max".
        $this->store()->write(LogDataFactory::activity());
        $this->audit()->enableQueryLog();

        try {
            $this->store()->overview(['from' => '2026-12-16T12:00', 'to' => '2026-12-16T10:00', 'timezone' => 'UTC', 'interval' => '1h']);

            $this->fail('The overview listed a window that ends before it starts.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringStartsWith('The overview window ends before it starts', $e->getMessage());
            $this->assertSame([], $this->audit()->getQueryLog());
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }
    }

    #[Group('overview')]
    public function test_the_dashboard_shows_the_store_error_for_an_inverted_window(): void
    {
        Dashboard::auth(fn () => true);
        Log::spy();

        try {
            $this->get(route('activity-logs.overview', [
                'range'    => 'custom',
                'interval' => '1h',
                'from'     => '2026-12-16T12:00',
                'to'       => '2026-12-16T10:00',
            ], false))
                ->assertOk()
                ->assertSee('Failed to query the audit log store. Check the application log for details.');
        } finally {
            Dashboard::auth(null);
        }

        Log::shouldHaveReceived('error')->withArgs(
            static fn (string $message, array $context): bool => str_contains((string) ($context['error'] ?? ''), 'ends before it starts'),
        );
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('activity_logs.driver', 'database');
    }

    protected function store(): ActivityLogStore
    {
        $store = $this->app->make(ActivityLogStore::class);

        $this->assertInstanceOf(DatabaseActivityLogStore::class, $store);

        return $store;
    }

    /**
     * Inserts one row in each of $slots consecutive 15-minute slots from $first, succeeding and failing in turn,
     * straight into the table in large statements, which is far faster than writing logs through the store.
     */
    private function seedSlots(CarbonImmutable $first, int $slots): void
    {
        $rows = [];

        for ($slot = 0; $slot < $slots; $slot++) {
            $rows[] = [
                'event_id'    => "slot-{$slot}",
                'occurred_at' => gmdate('Y-m-d H:i:s', $first->getTimestamp() + $slot * 900).'.000',
                'action'      => 'order.updated',
                'success'     => $slot % 2 === 0,
                'document'    => '{}',
            ];

            if (count($rows) >= 1000) {
                $this->audit()->table('audit_activity_logs')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            $this->audit()->table('audit_activity_logs')->insert($rows);
        }
    }

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }

    /**
     * A stored datetime as `Y-m-d H:i:s.v`. PostgreSQL leaves out a zero fraction, MySQL and SQLite keep it.
     */
    private function utc(mixed $stored): string
    {
        return CarbonImmutable::parse((string) $stored, 'UTC')->format('Y-m-d H:i:s.v');
    }
}
