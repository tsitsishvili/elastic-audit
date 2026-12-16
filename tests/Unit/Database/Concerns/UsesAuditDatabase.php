<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns;

use Illuminate\Support\Facades\Schema;

/**
 * Gives a Testbench test case an audit database connection with the package's migrations applied.
 *
 * Testbench calls setUpUsesAuditDatabase() after the application boots, so a class only has to `use` the trait.
 * The connection is named "audit" and `audit_database.connection` points at it. It is an in-memory SQLite database
 * by default. To run against a real server, set AUDIT_TEST_DB to `mysql` or `pgsql` and describe the server with:
 *
 *   AUDIT_TEST_DB_HOST, AUDIT_TEST_DB_PORT, AUDIT_TEST_DB_DATABASE, AUDIT_TEST_DB_USERNAME, AUDIT_TEST_DB_PASSWORD
 *
 * The tables are dropped and recreated before every test.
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
            'mysql', 'pgsql' => [
                'driver'   => $driver,
                'host'     => getenv('AUDIT_TEST_DB_HOST') ?: '127.0.0.1',
                'port'     => getenv('AUDIT_TEST_DB_PORT') ?: ($driver === 'mysql' ? '3306' : '5432'),
                'database' => getenv('AUDIT_TEST_DB_DATABASE') ?: 'audit_test',
                'username' => getenv('AUDIT_TEST_DB_USERNAME') ?: ($driver === 'mysql' ? 'root' : 'postgres'),
                'password' => getenv('AUDIT_TEST_DB_PASSWORD') ?: '',
                'charset'  => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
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
     * Runs the package's migrations on the audit connection. With $fresh, the tables from an earlier run are dropped
     * first, which matters on a real server and when a test changes the table names.
     */
    protected function migrateAuditDatabase(bool $fresh = false): void
    {
        if ($fresh) {
            Schema::connection($this->auditConnection)->dropAllTables();
        }

        $this->artisan('migrate', [
            '--database' => $this->auditConnection,
            '--path'     => realpath(__DIR__.'/../../../../packages/database/database/migrations'),
            '--realpath' => true,
        ])->run();
    }
}
