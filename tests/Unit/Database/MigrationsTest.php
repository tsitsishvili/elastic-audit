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
}
