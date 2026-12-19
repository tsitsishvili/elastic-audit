<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

class MigrationsTest extends TestCase
{
    use UsesAuditDatabase;

    public function test_migrations_create_both_tables_with_the_expected_columns(): void
    {
        $schema = Schema::connection('audit');

        $this->assertTrue($schema->hasColumns('audit_http_logs', [
            'id', 'event_id', 'occurred_at', 'provider', 'event_type', 'direction', 'request_id', 'trace_id',
            'service_name', 'execution_type', 'execution_name', 'http_method', 'http_path', 'http_status_code',
            'http_status_class', 'http_latency_ms', 'http_timed_out', 'entity_type', 'entity_id', 'external_id',
            'success', 'retention_days', 'expires_at', 'document',
        ]));
        $this->assertTrue($schema->hasColumns('audit_activity_logs', [
            'id', 'event_id', 'occurred_at', 'action', 'actor_type', 'actor_id', 'entity_type', 'entity_id',
            'request_id', 'trace_id', 'service_name', 'execution_type', 'execution_name', 'success',
            'retention_days', 'expires_at', 'document',
        ]));
    }

    public function test_migrations_create_the_indexes_the_queries_use(): void
    {
        $this->assertSame([
            'event_id (unique)',
            'direction,occurred_at',
            'entity_id,occurred_at',
            'event_type,occurred_at',
            'execution_name,occurred_at',
            'execution_type,occurred_at',
            'expires_at',
            'external_id',
            'http_status_class,occurred_at',
            'http_timed_out,occurred_at',
            'occurred_at',
            'provider,occurred_at',
            'request_id',
            'service_name,occurred_at',
            'success,occurred_at',
            'trace_id',
        ], $this->indexes('audit_http_logs'));

        $this->assertSame([
            'event_id (unique)',
            'action,occurred_at',
            'actor_id,occurred_at',
            'actor_type,occurred_at',
            'entity_id,occurred_at',
            'entity_type,occurred_at',
            'execution_name,occurred_at',
            'execution_type,occurred_at',
            'expires_at',
            'occurred_at',
            'request_id',
            'service_name,occurred_at',
            'success,occurred_at',
            'trace_id',
        ], $this->indexes('audit_activity_logs'));
    }

    public function test_table_names_come_from_config(): void
    {
        config()->set('audit_database.tables.http_logs', 'custom_http');
        config()->set('audit_database.tables.activity_logs', 'custom_activity');

        $this->migrateAuditDatabase(fresh: true);

        $schema = Schema::connection('audit');
        $this->assertTrue($schema->hasTable('custom_http'));
        $this->assertTrue($schema->hasTable('custom_activity'));
        $this->assertFalse($schema->hasTable('audit_http_logs'));
    }

    public function test_migrations_run_on_the_configured_connection(): void
    {
        $this->assertTrue(Schema::connection('audit')->hasTable('audit_http_logs'));
        $this->assertFalse(Schema::connection('testing')->hasTable('audit_http_logs'));
        $this->assertFalse(Schema::connection('testing')->hasTable('audit_activity_logs'));
    }

    public function test_the_provider_merges_its_config(): void
    {
        $this->assertSame('audit_http_logs', config('audit_database.tables.http_logs'));
        $this->assertSame('audit_activity_logs', config('audit_database.tables.activity_logs'));
    }

    /**
     * The table's indexes other than the primary key, as their columns in order, unique ones first.
     *
     * @return list<string>
     */
    private function indexes(string $table): array
    {
        $indexes = [];

        foreach (Schema::connection('audit')->getIndexes($table) as $index) {
            if (! $index['primary']) {
                $indexes[] = implode(',', $index['columns']).($index['unique'] ? ' (unique)' : '');
            }
        }

        usort($indexes, static fn (string $a, string $b): int => [! str_ends_with($a, '(unique)'), $a] <=> [! str_ends_with($b, '(unique)'), $b]);

        return $indexes;
    }
}
