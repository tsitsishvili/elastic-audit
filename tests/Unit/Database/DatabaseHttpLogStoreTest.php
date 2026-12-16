<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseHttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Tests\Contracts\HttpLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs the HTTP log store contract on the database driver: in-memory SQLite by default, or the server that
 * AUDIT_TEST_DB names (see UsesAuditDatabase).
 */
final class DatabaseHttpLogStoreTest extends HttpLogStoreContractTest
{
    use UsesAuditDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The database overview is not built yet; its contract tests switch on together with it.
        if (in_array('overview', $this->groups(), true)) {
            $this->markTestSkipped('The database HTTP log store has no overview yet.');
        }
    }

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

    public function test_write_many_splits_large_batches(): void
    {
        $body = ['data' => str_repeat('x', 900_000)];
        $rows = [];

        for ($i = 0; $i < 10; $i++) {
            $rows[] = LogDataFactory::http(['request' => new RedactedHttpPayload([], $body, null, null, false)]);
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
            $this->assertSame($body, $this->store()->find($row->eventId)['request']['body'] ?? null);
        }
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

    public function test_prune_deletes_in_batches_until_none_are_left(): void
    {
        $twoDaysAgo = CarbonImmutable::now('UTC')->subDays(2)->format('Y-m-d\TH:i:s.v\Z');
        $rows       = [];

        for ($i = 0; $i < 1001; $i++) {
            $rows[] = LogDataFactory::http(['retentionDays' => 1, 'timestamp' => $twoDaysAgo]);
        }

        $forever = LogDataFactory::http(['retentionDays' => null, 'timestamp' => $twoDaysAgo]);

        $this->store()->writeMany([...$rows, $forever]);

        $this->assertSame(1001, $this->store()->prune());
        $this->assertSame([$forever->eventId], array_column($this->store()->search([])['hits'], 'event_id'));
        $this->assertSame(0, $this->store()->prune());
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
