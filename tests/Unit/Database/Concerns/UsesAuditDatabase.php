<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns;

use Illuminate\Support\Facades\Artisan;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * Gives a Testbench test case an audit database connection with the package's migrations applied.
 *
 * Testbench calls setUpUsesAuditDatabase() after the application boots, so a class only has to `use` the trait.
 * The connection is named "audit" and `audit_database.connection` points at it. It is an in-memory SQLite database
 * by default. To run against a real server, set AUDIT_TEST_DB to `mysql`, `mariadb` or `pgsql` and describe the
 * server with:
 *
 *   AUDIT_TEST_DB_HOST, AUDIT_TEST_DB_PORT, AUDIT_TEST_DB_DATABASE, AUDIT_TEST_DB_USERNAME, AUDIT_TEST_DB_PASSWORD
 *
 * The audit tables are dropped and recreated before every test. Nothing else in that database is touched, apart
 * from the package's own rows in the migrations table.
 *
 * @mixin TestCase
 */
trait UsesAuditDatabase
{
    protected string $auditConnection = 'audit';

    protected function setUpUsesAuditDatabase(): void
    {
        $this->configureAuditDatabase();
        $this->migrateAuditDatabase(fresh: true);
    }

    protected function configureAuditDatabase(): void
    {
        $driver = (string) (getenv('AUDIT_TEST_DB') ?: 'sqlite');

        $connection = match ($driver) {
            'mysql', 'mariadb', 'pgsql' => [
                'driver'   => $driver,
                'host'     => getenv('AUDIT_TEST_DB_HOST') ?: '127.0.0.1',
                'port'     => getenv('AUDIT_TEST_DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
                'database' => getenv('AUDIT_TEST_DB_DATABASE') ?: 'audit_test',
                'username' => getenv('AUDIT_TEST_DB_USERNAME') ?: ($driver === 'pgsql' ? 'postgres' : 'root'),
                'password' => getenv('AUDIT_TEST_DB_PASSWORD') ?: '',
                'charset'  => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
                'prefix'   => '',
            ],
            default => [
                'driver'                  => 'sqlite',
                'database'                => ':memory:',
                'prefix'                  => '',
                'foreign_key_constraints' => true,
            ],
        };

        config()->set("database.connections.{$this->auditConnection}", $connection);
        config()->set('audit_database.connection', $this->auditConnection);
        $this->app['db']->purge($this->auditConnection);
    }

    /**
     * Runs the package's migrations on the audit connection. With $fresh, the audit tables from an earlier run are
     * dropped first, which matters on a real server and when a test changes the table names.
     */
    protected function migrateAuditDatabase(bool $fresh = false): void
    {
        if ($fresh) {
            $this->dropAuditTables();
        }

        $exitCode = Artisan::call('migrate', [
            '--database' => $this->auditConnection,
            '--path'     => $this->auditMigrationsPath(),
            '--realpath' => true,
        ]);

        $this->assertSame(0, $exitCode, "The audit migrations failed:\n".Artisan::output());
    }

    /**
     * Drops the audit tables under their default and their configured names and deletes the package's rows from the
     * migrations table, so the next migrate creates them again. Other tables and rows are left alone.
     */
    private function dropAuditTables(): void
    {
        $connection = $this->app['db']->connection($this->auditConnection);
        $schema     = $connection->getSchemaBuilder();

        $tables = array_unique([
            'audit_http_logs',
            'audit_activity_logs',
            (string) config('audit_database.tables.http_logs'),
            (string) config('audit_database.tables.activity_logs'),
        ]);

        foreach (array_filter($tables) as $table) {
            $schema->dropIfExists($table);
        }

        $migrations = config('database.migrations');
        $migrations = (string) (is_array($migrations) ? ($migrations['table'] ?? 'migrations') : ($migrations ?: 'migrations'));

        if ($schema->hasTable($migrations)) {
            $names = array_map(
                static fn (string $file): string => basename($file, '.php'),
                glob($this->auditMigrationsPath().'/*.php') ?: [],
            );

            $connection->table($migrations)->whereIn('migration', $names)->delete();
        }
    }

    private function auditMigrationsPath(): string
    {
        $path = realpath(__DIR__.'/../../../../packages/database/database/migrations');

        if ($path === false) {
            $this->fail('The database package migrations directory is missing.');
        }

        return $path;
    }
}
