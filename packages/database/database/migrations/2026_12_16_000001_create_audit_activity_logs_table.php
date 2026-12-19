<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('audit_database.connection');
    }

    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            // DatabaseActivityLogStore::COLUMN_WIDTHS mirrors these string widths and cuts values to fit them. A width
            // changed here must change there too (DatabaseActivityLogStoreTest checks that they match).
            $table->id();
            $table->string('event_id', 36)->unique();
            $table->dateTime('occurred_at', precision: 3);
            $table->string('action', 255)->nullable();
            $table->string('actor_type', 128)->nullable();
            $table->string('actor_id', 255)->nullable();
            $table->string('entity_type', 128)->nullable();
            $table->string('entity_id', 255)->nullable();
            $table->string('request_id', 128)->nullable();
            $table->string('trace_id', 64)->nullable();
            $table->string('service_name', 128)->nullable();
            $table->string('execution_type', 32)->nullable();
            $table->string('execution_name', 255)->nullable();
            $table->boolean('success')->nullable();
            $table->unsignedSmallInteger('retention_days')->nullable();
            $table->dateTime('expires_at', precision: 3)->nullable();
            // Text, not JSON: MySQL's JSON type re-sorts object keys, and a record must read back exactly as written.
            $table->longText('document');

            // Checked with EXPLAIN on MySQL 8.0 and PostgreSQL 16 against the dashboard's and the MCP tools' queries.
            // A filter that can match many rows pairs with occurred_at, so its page is read in time order from the
            // index and its total counts index entries instead of scanning the table. The actor type, entity type and
            // execution type indexes also serve the filter dropdowns' DISTINCT, run on every list page; a type
            // filtered together with its id uses the id's index.
            $table->index('occurred_at');
            $table->index(['action', 'occurred_at']);
            $table->index(['service_name', 'occurred_at']);
            $table->index(['execution_type', 'occurred_at']);
            $table->index(['execution_name', 'occurred_at']);
            $table->index(['actor_type', 'occurred_at']);
            $table->index(['actor_id', 'occurred_at']);
            $table->index(['entity_type', 'occurred_at']);
            $table->index(['entity_id', 'occurred_at']);
            $table->index(['success', 'occurred_at']);
            $table->index('request_id');
            $table->index('trace_id');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('audit_database.tables.activity_logs', 'audit_activity_logs');
    }
};
