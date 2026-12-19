<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Console\ElasticAuditHealthCommand;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class HealthCheckDriversTest extends TestCase
{
    private FakeLogElasticsearchClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeLogElasticsearchClient;
        $this->app->instance(LogElasticsearchClientInterface::class, $this->client);

        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => new InMemoryHttpLogStore);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => new InMemoryActivityLogStore);

        config([
            'http_logs.enabled'             => true,
            'activity_logs.enabled'         => true,
            'elastic_audit_metrics.enabled' => false,
        ]);
    }

    public function test_the_command_description_names_no_storage_driver(): void
    {
        $description = (new ElasticAuditHealthCommand)->getDescription();

        $this->assertStringContainsString('each storage driver in use', $description);
        $this->assertStringNotContainsString('Elasticsearch', $description);
    }

    public function test_health_reports_an_unregistered_driver(): void
    {
        config(['http_logs.driver' => 'nope']);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('HTTP logs use the [nope] storage driver, which no installed package provides.')
            ->expectsOutputToContain('Activity logs: driver=elasticsearch.')
            ->assertExitCode(1);
    }

    public function test_health_skips_elasticsearch_when_nothing_uses_it(): void
    {
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('HTTP logs: driver=memory.')
            ->expectsOutputToContain('Activity logs: driver=memory.')
            ->doesntExpectOutputToContain('Elasticsearch cluster reachable.')
            ->assertSuccessful();

        $this->assertSame([], $this->client->calls, 'Elasticsearch must not be contacted, not even pinged.');
    }

    public function test_health_skips_elasticsearch_when_only_a_disabled_subsystem_keeps_its_default_driver(): void
    {
        // HTTP logs keep their default elasticsearch driver but are off; nothing else uses the cluster.
        config(['http_logs.enabled' => false, 'activity_logs.driver' => 'memory']);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Activity logs: driver=memory.')
            ->doesntExpectOutputToContain('Elasticsearch cluster')
            ->assertExitCode(0);

        $this->assertSame([], $this->client->calls, 'Elasticsearch must not be contacted, not even pinged.');
    }

    public function test_health_checks_each_subsystem_with_its_own_driver(): void
    {
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'elasticsearch']);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('HTTP logs: driver=memory.')
            ->expectsOutputToContain('HTTP logs: queue=default.')
            ->expectsOutputToContain('Activity logs: driver=elasticsearch.')
            ->expectsOutputToContain('Elasticsearch cluster reachable.')
            ->expectsOutputToContain('Activity logs: read alias exists: '.config('activity_logs.index_alias'))
            ->expectsOutputToContain('Activity logs: write alias exists: '.config('activity_logs.index_alias_write'))
            ->doesntExpectOutputToContain('HTTP logs: read alias')
            ->doesntExpectOutputToContain('HTTP logs: write alias')
            ->assertSuccessful();

        // Two alias lookups: the activity read and write aliases, never the HTTP ones.
        $this->assertSame(2, count(array_keys($this->client->calls, 'existsAlias', true)));
    }

    public function test_lifecycle_retain_forever_check_skips_subsystems_stored_elsewhere(): void
    {
        config([
            'log_elasticsearch.lifecycle.enabled'        => true,
            'log_elasticsearch.lifecycle.delete_enabled' => true,
            'elastic_audit_metrics.enabled'              => true,
            'elastic_audit_metrics.profiles.enabled'     => false,
            'http_logs.driver'                           => 'memory',
            'http_logs.retain_forever'                   => true,
            'activity_logs.driver'                       => 'memory',
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('HTTP logs: default document retention is forever.')
            ->expectsOutputToContain('Lifecycle index deletion enabled')
            ->doesntExpectOutputToContain('HTTP logs: retain_forever cannot guarantee')
            ->assertSuccessful();
    }

    public function test_lifecycle_retain_forever_check_still_covers_elasticsearch_subsystems(): void
    {
        config([
            'log_elasticsearch.lifecycle.enabled'        => true,
            'log_elasticsearch.lifecycle.delete_enabled' => true,
            'http_logs.driver'                           => 'elasticsearch',
            'http_logs.retain_forever'                   => true,
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('HTTP logs: retain_forever cannot guarantee permanent storage while lifecycle index deletion is enabled.')
            ->assertFailed();
    }

    public function test_health_runs_the_core_checks_when_the_cluster_is_unreachable(): void
    {
        $client = new class extends FakeLogElasticsearchClient
        {
            public function ping(): bool
            {
                $this->calls[] = __FUNCTION__;

                return false;
            }
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $client);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Service identity: name=')
            ->expectsOutputToContain('HTTP logs: driver=elasticsearch.')
            ->expectsOutputToContain('Activity logs: retention_days=')
            ->expectsOutputToContain('Elasticsearch cluster is not reachable.')
            ->doesntExpectOutputToContain('alias exists')
            ->assertExitCode(1);

        $this->assertSame(['ping'], $client->calls);
    }

    public function test_health_prints_no_database_lines_when_no_subsystem_uses_the_database(): void
    {
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        $this->artisan('elastic-audit:health', ['--all' => true])
            ->doesntExpectOutputToContain('Database connection')
            ->doesntExpectOutputToContain('database driver')
            ->assertSuccessful();
    }
}
