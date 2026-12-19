<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Database\DatabaseHealthCheck;
use Tsitsishvili\ElasticAudit\Support\HealthReport;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

class DatabaseHealthCheckTest extends TestCase
{
    use UsesAuditDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'http_logs.enabled'     => true,
            'http_logs.driver'      => 'database',
            'activity_logs.enabled' => true,
            'activity_logs.driver'  => 'database',
        ]);
    }

    public function test_it_reports_a_reachable_connection_and_the_expected_columns(): void
    {
        $this->assertSame([
            ['ok', 'Database connection [audit] reachable.'],
            ['ok', 'HTTP logs table [audit_http_logs] has the expected columns.'],
            ['info', 'HTTP logs use the database driver: schedule http-logs:prune daily, because a database has no lifecycle policy.'],
            ['ok', 'Activity logs table [audit_activity_logs] has the expected columns.'],
            ['info', 'Activity logs use the database driver: schedule activity-logs:prune daily, because a database has no lifecycle policy.'],
        ], $this->run_check());
    }

    public function test_the_expected_columns_equal_the_columns_the_migrations_create(): void
    {
        $schema = Schema::connection('audit');

        foreach ([
            'audit_http_logs'     => DatabaseHealthCheck::HTTP_LOG_COLUMNS,
            'audit_activity_logs' => DatabaseHealthCheck::ACTIVITY_LOG_COLUMNS,
        ] as $table => $expected) {
            $actual = $schema->getColumnListing($table);
            sort($actual);
            sort($expected);

            $this->assertSame($actual, $expected, "Columns of {$table} drifted from the health check.");
        }
    }

    public function test_it_reports_a_missing_table(): void
    {
        Schema::connection('audit')->drop('audit_http_logs');

        $checks = $this->run_check();

        $this->assertContains(['error', 'HTTP logs table [audit_http_logs] is missing. Run php artisan migrate.'], $checks);
        $this->assertContains(['ok', 'Activity logs table [audit_activity_logs] has the expected columns.'], $checks);
    }

    public function test_it_reports_missing_columns(): void
    {
        Schema::connection('audit')->table('audit_activity_logs', function ($table): void {
            // SQLite refuses to drop a column an index still names.
            $table->dropIndex(['execution_type', 'occurred_at']);
            $table->dropIndex(['execution_name', 'occurred_at']);
            $table->dropColumn(['execution_name', 'execution_type']);
        });

        $this->assertContains(
            ['error', 'Activity logs table [audit_activity_logs] is missing columns: execution_type, execution_name. Run php artisan migrate; to get a newer audit-database migration, re-run php artisan elastic-audit:install.'],
            $this->run_check(),
        );
    }

    public function test_an_unreachable_connection_skips_the_table_lines_and_leaks_no_details(): void
    {
        config(['database.connections.audit' => ['driver' => 'sqlite', 'database' => '/nonexistent-dir/secret-path/audit.sqlite', 'prefix' => '']]);
        $this->app['db']->purge('audit');

        $checks = $this->run_check();

        $this->assertSame(['error', 'Database connection [audit] is not reachable (SQLiteDatabaseDoesNotExistException).'], $checks[0]);
        $this->assertSame(
            [['error', 'Database connection [audit] is not reachable (SQLiteDatabaseDoesNotExistException).']],
            array_values(array_filter($checks, static fn (array $check): bool => str_contains($check[1], 'connection') || str_contains($check[1], 'table'))),
        );
        $this->assertStringNotContainsString('secret-path', json_encode($checks));
    }

    public function test_it_skips_a_subsystem_on_another_driver_even_with_all(): void
    {
        config(['http_logs.driver' => 'elasticsearch']);

        foreach ([false, true] as $all) {
            $messages = array_column($this->run_check($all), 1);

            $this->assertContains('Activity logs table [audit_activity_logs] has the expected columns.', $messages);
            $this->assertSame([], array_values(array_filter($messages, static fn (string $m): bool => str_contains($m, 'HTTP logs'))));
        }
    }

    public function test_it_reports_nothing_when_no_subsystem_uses_the_database(): void
    {
        config(['http_logs.driver' => 'elasticsearch', 'activity_logs.driver' => 'elasticsearch']);

        $this->assertSame([], $this->run_check());
        $this->assertSame([], $this->run_check(true));
    }

    public function test_it_skips_disabled_subsystems_unless_all(): void
    {
        config(['http_logs.enabled' => false]);

        $this->assertNotContains('HTTP logs table [audit_http_logs] has the expected columns.', array_column($this->run_check(), 1));
        $this->assertContains('HTTP logs table [audit_http_logs] has the expected columns.', array_column($this->run_check(true), 1));
    }

    public function test_it_names_each_distinct_connection_once(): void
    {
        $messages = array_column($this->run_check(), 1);

        $this->assertCount(1, array_filter($messages, static fn (string $m): bool => str_starts_with($m, 'Database connection')));
    }

    public function test_it_follows_the_configured_table_names(): void
    {
        config(['audit_database.tables.http_logs' => 'custom_http']);
        $this->migrateAuditDatabase(fresh: true);

        $this->assertContains(['ok', 'HTTP logs table [custom_http] has the expected columns.'], $this->run_check());
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function run_check(bool $all = false): array
    {
        $report = new HealthReport;

        $this->app->make(DatabaseHealthCheck::class)->run($report, $all);

        return array_map(static fn (array $c): array => [$c['status'], $c['message']], $report->checks());
    }
}
