<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Database\DatabaseHttpLogStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Tests\Contracts\HttpLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs the HTTP log store contract on the database driver: in-memory SQLite by default, or the server that
 * AUDIT_TEST_DB names (see UsesAuditDatabase).
 */
final class DatabaseHttpLogStoreTest extends HttpLogStoreContractTest
{
    use UsesAuditDatabase;

    public function test_the_database_driver_resolves_the_database_store(): void
    {
        config()->set('http_logs.driver', 'database');

        $this->assertInstanceOf(DatabaseHttpLogStore::class, $this->app->make(HttpLogStore::class));
    }

    public function test_the_store_uses_the_configured_connection_and_table(): void
    {
        config()->set('audit_database.tables.http_logs', 'custom_http_logs');
        $this->migrateAuditDatabase(fresh: true);

        $data = LogDataFactory::http();

        $this->store()->write($data);

        $this->assertSame(1, $this->audit()->table('custom_http_logs')->where('event_id', $data->eventId)->count());
        $this->assertSame($data->eventId, $this->store()->find($data->eventId)['event_id'] ?? null);
    }

    public function test_app_timezone_does_not_shift_stored_times(): void
    {
        $defaultTimezone = date_default_timezone_get();

        config()->set('app.timezone', 'Asia/Tbilisi');
        date_default_timezone_set('Asia/Tbilisi');

        try {
            $data = LogDataFactory::http(['timestamp' => '2026-12-16T10:00:00.000Z', 'retentionDays' => 30]);

            $this->store()->write($data);

            $row = $this->audit()->table('audit_http_logs')->where('event_id', $data->eventId)->first();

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
        $path      = '/'.str_repeat($character, 1999);
        $requestId = str_repeat($character, 300);
        $long      = LogDataFactory::http(['httpPath' => $path, 'requestId' => $requestId]);
        $other     = LogDataFactory::http(['requestId' => 'req-other']);

        $this->store()->writeMany([$long, $other]);

        $found = $this->store()->find($long->eventId);

        $this->assertSame($path, $found['http']['path'] ?? null);
        $this->assertSame($requestId, $found['request_id'] ?? null);

        $byRequestId = $this->store()->search(['request_id' => $requestId]);

        $this->assertSame([$long->eventId], array_column($byRequestId['hits'], 'event_id'));
        $this->assertSame($requestId, $byRequestId['hits'][0]['request_id']);

        // The columns hold whole characters up to their width.
        $row = $this->audit()->table('audit_http_logs')->where('event_id', $long->eventId)->first();

        $this->assertNotNull($row);
        $this->assertSame(mb_substr($path, 0, 1024, 'UTF-8'), $row->http_path);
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

    public function test_nul_bytes_are_left_out_of_the_filter_columns_and_kept_in_the_record(): void
    {
        // PostgreSQL text can't hold NUL (PHP's driver ends the value there); the record's JSON escapes it as \u0000.
        $data = LogDataFactory::http(['entityId' => "ord\0er-1", 'requestId' => "req\0-nul", 'httpPath' => "/a\0b"]);

        $this->store()->write($data);

        $found = $this->store()->find($data->eventId);

        $this->assertSame("ord\0er-1", $found['entity']['id'] ?? null);
        $this->assertSame("req\0-nul", $found['request_id'] ?? null);
        $this->assertSame("/a\0b", $found['http']['path'] ?? null);
        $this->assertSame([$data->eventId], array_column($this->store()->search(['entity_id' => "ord\0er-1"])['hits'], 'event_id'));
        $this->assertSame([$data->eventId], array_column($this->store()->search(['request_id' => "req\0-nul"])['hits'], 'event_id'));

        $row = $this->audit()->table('audit_http_logs')->where('event_id', $data->eventId)->first();

        $this->assertNotNull($row);
        $this->assertSame('order-1', $row->entity_id);
        $this->assertSame('req-nul', $row->request_id);
        $this->assertSame('/ab', $row->http_path);
    }

    public function test_out_of_range_numbers_are_clamped_in_their_columns_and_kept_in_the_record(): void
    {
        $negative = LogDataFactory::http(['latencyMs' => -5, 'httpStatusCode' => -1, 'retentionDays' => -3]);
        $huge     = LogDataFactory::http(['latencyMs' => PHP_INT_MAX, 'httpStatusCode' => 70000, 'retentionDays' => 40000]);

        $this->store()->writeMany([$negative, $huge]);

        $this->assertSame(['latency_ms' => -5, 'status_code' => -1, 'retention_days' => -3], $this->numbers($this->store()->find($negative->eventId)));
        $this->assertSame(['latency_ms' => PHP_INT_MAX, 'status_code' => 70000, 'retention_days' => 40000], $this->numbers($this->store()->find($huge->eventId)));

        $rows = $this->audit()->table('audit_http_logs')->get()->keyBy('event_id');

        $this->assertSame([0, 0, 0], [(int) $rows[$negative->eventId]->http_latency_ms, (int) $rows[$negative->eventId]->http_status_code, (int) $rows[$negative->eventId]->retention_days]);
        $this->assertSame('2026-12-16 10:00:00.000', $this->utc($rows[$negative->eventId]->expires_at));
        $this->assertSame(
            [ColumnWidth::INTEGER_MAX, ColumnWidth::SMALL_INTEGER_MAX, ColumnWidth::SMALL_INTEGER_MAX],
            [(int) $rows[$huge->eventId]->http_latency_ms, (int) $rows[$huge->eventId]->http_status_code, (int) $rows[$huge->eventId]->retention_days],
        );
    }

    public function test_out_of_range_numbers_from_log_incoming_are_written(): void
    {
        HttpLog::logIncoming(
            request: Request::create('/webhooks/delivery', 'POST'),
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryStatusCallback,
            context: HttpLogContext::forEntity(entityType: TestEntityType::Order, entityId: '42'),
            latencyMs: -20,
            httpStatusCode: 99999,
        );

        $row = $this->audit()->table('audit_http_logs')->first();

        $this->assertNotNull($row);
        $this->assertSame([0, ColumnWidth::SMALL_INTEGER_MAX], [(int) $row->http_latency_ms, (int) $row->http_status_code]);
        $this->assertSame(['latency_ms' => -20, 'status_code' => 99999], array_slice($this->numbers($this->store()->find($row->event_id)), 0, 2));
    }

    public function test_column_widths_match_the_migration(): void
    {
        $columns = [];

        foreach (Schema::connection($this->auditConnection)->getColumns('audit_http_logs') as $column) {
            $columns[$column['name']] = $column;
        }

        // Every string column but the event id has a width in the map.
        $strings = array_keys(array_filter($columns, static fn (array $column): bool => $column['type_name'] === 'varchar'));

        $this->assertEqualsCanonicalizing(
            array_keys(DatabaseHttpLogStore::COLUMN_WIDTHS),
            array_values(array_diff($strings, ['event_id'])),
        );

        // SQLite keeps no varchar length; MySQL, MariaDB and PostgreSQL report it in the type, e.g. varchar(1024).
        foreach (DatabaseHttpLogStore::COLUMN_WIDTHS as $name => $width) {
            if (preg_match('/\((\d+)\)/', (string) $columns[$name]['type'], $length) === 1) {
                $this->assertSame($width, (int) $length[1], "Width of {$name}");
            }
        }
    }

    #[Group('overview')]
    public function test_a_row_in_the_last_second_of_an_hour_stays_in_that_hour(): void
    {
        // PostgreSQL rounds a fractional epoch when it casts it to an integer, which would move this row to 11:00.
        $this->store()->write(LogDataFactory::http(['timestamp' => '2026-12-16T10:59:59.700Z']));

        $overview = $this->store()->overview(['timezone' => 'UTC', 'interval' => '1h']);

        $this->assertSame(
            ['2026-12-16T10:00:00.000+00:00'],
            array_map(static fn (HttpLogOverviewBucket $bucket): string => $bucket->start, $overview->buckets),
        );
    }

    #[Group('overview')]
    public function test_overview_aggregates_in_the_database(): void
    {
        $start = CarbonImmutable::parse('2026-12-16T10:00:00Z');
        $rows  = [];

        for ($i = 1; $i <= 50; $i++) {
            $rows[] = LogDataFactory::http(['latencyMs' => $i, 'timestamp' => $start->addMinutes($i * 7)->format('Y-m-d\TH:i:s.v\Z')]);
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

        // Time buckets, directions, providers and the p95: each groups in SQL or reads one value, none reads rows.
        $this->assertCount(4, $queries);

        foreach ($queries as $query) {
            $this->assertStringNotContainsString('document', $query);
        }

        $this->assertSame(50, $overview->total);
        $this->assertCount(9, $overview->buckets);
        // Nearest rank: the 48th of the 50 latencies (ceil(0.95 * 50) = 48).
        $this->assertSame(48.0, $overview->latencyP95Ms);
    }

    #[Group('overview')]
    public function test_overview_memory_does_not_grow_with_the_slots_that_have_rows(): void
    {
        // Two years with a 2xx and a 5xx request in every 15 minutes, a quiet app that is never idle: 70,080 slots and
        // 140,160 rows. Held as PHP objects, a row per slot and status class costs about 600 bytes (some 90 MB in all),
        // and 16 MB leaves under 120 bytes a row, so only an overview that keeps nothing per slot stays under it. What
        // it does use is a fixed amount and, on MySQL, the driver's buffer of one row per slot (about 3 MB here).
        $first = CarbonImmutable::parse('2024-12-16T00:00:00Z');
        $slots = 2 * 365 * 96;

        $this->seedSlots($first, $slots, ['2xx', '5xx']);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $overview = $this->store()->overview(['timezone' => 'UTC', 'interval' => '1d']);

        $growth = memory_get_peak_usage() - $before;

        $this->assertSame(2 * $slots, $overview->total);
        $this->assertSame(['2xx' => $slots, '5xx' => $slots], $overview->statusClasses);
        $this->assertCount(730, $overview->buckets);
        $this->assertLessThan(16 * 1024 * 1024, $growth, sprintf('The overview grew memory by %.1f MB.', $growth / 1024 / 1024));
    }

    #[Group('overview')]
    public function test_overview_refuses_a_window_with_too_many_buckets_before_reading_rows(): void
    {
        $this->store()->write(LogDataFactory::http());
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
    public function test_overview_refuses_rows_spread_over_too_many_buckets(): void
    {
        // Eight years apart: about 70,000 hours, but fewer than 3,000 days.
        $this->store()->writeMany([
            LogDataFactory::http(['timestamp' => '2026-12-16T10:00:00.000Z']),
            LogDataFactory::http(['timestamp' => '2034-12-16T10:00:00.000Z']),
        ]);

        $this->assertCount(2923, $this->store()->overview(['timezone' => 'UTC', 'interval' => '1d'])->buckets);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('more than 65536 hourly buckets');

        $this->store()->overview(['timezone' => 'UTC', 'interval' => '1h']);
    }

    #[Group('overview')]
    public function test_overview_refuses_an_inverted_window_before_reading_rows(): void
    {
        // Elasticsearch refuses the same window: "extended_bounds.min cannot be greater than max".
        $this->store()->write(LogDataFactory::http());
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
    public function test_the_dashboard_shows_the_store_error_for_a_window_with_too_many_buckets(): void
    {
        Dashboard::auth(fn () => true);
        Log::spy();

        try {
            $this->get(route('http-logs.overview', [
                'range'    => 'custom',
                'interval' => '1h',
                'from'     => '0001-01-01T00:00',
                'to'       => '9999-12-31T23:59',
            ], false))
                ->assertOk()
                ->assertSee('Failed to query the audit log store. Check the application log for details.');
        } finally {
            Dashboard::auth(null);
        }

        Log::shouldHaveReceived('error')->withArgs(
            static fn (string $message, array $context): bool => str_contains((string) ($context['error'] ?? ''), 'more than 65536 hourly buckets'),
        );
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('http_logs.driver', 'database');
    }

    protected function store(): HttpLogStore
    {
        $store = $this->app->make(HttpLogStore::class);

        $this->assertInstanceOf(DatabaseHttpLogStore::class, $store);

        return $store;
    }

    /**
     * Inserts one row per status class in each of $slots consecutive 15-minute slots from $first, straight into the
     * table in large statements, which is far faster than writing logs through the store.
     *
     * @param  list<string>  $classes
     */
    private function seedSlots(CarbonImmutable $first, int $slots, array $classes): void
    {
        $rows = [];

        for ($slot = 0; $slot < $slots; $slot++) {
            $occurredAt = gmdate('Y-m-d H:i:s', $first->getTimestamp() + $slot * 900).'.000';

            foreach ($classes as $class) {
                $rows[] = [
                    'event_id'          => "slot-{$slot}-{$class}",
                    'occurred_at'       => $occurredAt,
                    'http_status_class' => $class,
                    'http_latency_ms'   => 100,
                    'success'           => $class === '2xx',
                    'http_timed_out'    => false,
                    'document'          => '{}',
                ];
            }

            if (count($rows) >= 1000) {
                $this->audit()->table('audit_http_logs')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            $this->audit()->table('audit_http_logs')->insert($rows);
        }
    }

    /**
     * @param  array<string, mixed>|null  $record
     * @return array{latency_ms: mixed, status_code: mixed, retention_days: mixed}
     */
    private function numbers(?array $record): array
    {
        return [
            'latency_ms'     => $record['http']['latency_ms'] ?? null,
            'status_code'    => $record['http']['status_code'] ?? null,
            'retention_days' => $record['retention_days'] ?? null,
        ];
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
