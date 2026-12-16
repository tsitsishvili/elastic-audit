<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class StorageDriverCommandsTest extends TestCase
{
    private FakeLogElasticsearchClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeLogElasticsearchClient;
        $this->app->instance(LogElasticsearchClientInterface::class, $this->client);
    }

    public function test_prune_uses_the_configured_store(): void
    {
        $http                  = new InMemoryHttpLogStore;
        $http->pruneResult     = 5;
        $activity              = new InMemoryActivityLogStore;
        $activity->pruneResult = 7;

        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $http);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => $activity);
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        $this->artisan('http-logs:prune')->expectsOutput('Deleted 5 records.')->assertExitCode(0);
        $this->artisan('activity-logs:prune')->expectsOutput('Deleted 7 records.')->assertExitCode(0);

        $this->assertSame([], $this->client->calls);
    }

    public function test_prune_reports_store_failure(): void
    {
        $stub = new class implements HttpLogStore
        {
            public function write(HttpLogData $data): void {}

            public function writeMany(iterable $items): void {}

            public function search(array $filters, int $page = 1, int $perPage = 25, string $sortField = '@timestamp', string $sortDir = 'desc'): array
            {
                return ['hits' => [], 'total' => 0];
            }

            public function find(string $eventId): ?array
            {
                return null;
            }

            public function overview(array $filters): HttpLogOverview
            {
                return HttpLogOverview::empty();
            }

            public function filterOptions(): array
            {
                return [];
            }

            public function prune(): int
            {
                throw new RuntimeException('boom');
            }
        };

        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'broken', fn () => $stub);
        config(['http_logs.driver' => 'broken']);

        $this->artisan('http-logs:prune')
            ->expectsOutput('Failed to prune HTTP logs: boom')
            ->assertExitCode(1);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function subsystems(): array
    {
        return [
            'http'     => ['http-logs', 'http_logs', 'HTTP logs'],
            'activity' => ['activity-logs', 'activity_logs', 'Activity logs'],
        ];
    }

    #[DataProvider('subsystems')]
    public function test_create_index_skips_other_drivers(string $prefix, string $config, string $label): void
    {
        config(["{$config}.driver" => 'database']);

        $this->artisan("{$prefix}:create-index")
            ->expectsOutput("{$label} are stored with the [database] driver, so there is no Elasticsearch index to create.")
            ->assertExitCode(0);

        $this->assertSame([], $this->client->calls);
    }

    #[DataProvider('subsystems')]
    public function test_rollover_skips_other_drivers(string $prefix, string $config, string $label): void
    {
        config(["{$config}.driver" => 'database']);

        $this->artisan("{$prefix}:rollover")
            ->expectsOutput("{$label} are stored with the [database] driver, so there is no Elasticsearch index to roll over.")
            ->assertExitCode(0);

        $this->assertSame([], $this->client->calls);
    }

    public function test_lifecycle_policy_skips_when_nothing_uses_elasticsearch(): void
    {
        config([
            'http_logs.driver'              => 'database',
            'activity_logs.driver'          => 'database',
            'elastic_audit_metrics.enabled' => false,
        ]);

        $this->artisan('elastic-audit:lifecycle-policy')
            ->expectsOutput('No subsystem stores logs in Elasticsearch, so there is no lifecycle policy to create.')
            ->assertExitCode(0);

        $this->assertSame([], $this->client->calls);
    }

    public function test_lifecycle_policy_skips_when_only_a_disabled_subsystem_keeps_the_elasticsearch_driver(): void
    {
        // HTTP logs keep their default elasticsearch driver but are off.
        config([
            'http_logs.enabled'             => false,
            'activity_logs.driver'          => 'memory',
            'elastic_audit_metrics.enabled' => false,
        ]);

        $this->artisan('elastic-audit:lifecycle-policy')
            ->expectsOutput('No subsystem stores logs in Elasticsearch, so there is no lifecycle policy to create.')
            ->assertExitCode(0);

        $this->assertSame([], $this->client->calls);
    }

    public function test_lifecycle_policy_runs_when_metrics_are_on(): void
    {
        config([
            'http_logs.driver'              => 'database',
            'activity_logs.driver'          => 'database',
            'elastic_audit_metrics.enabled' => true,
        ]);

        $this->artisan('elastic-audit:lifecycle-policy')->assertExitCode(0);

        $this->assertSame(['putLifecyclePolicy'], $this->client->calls);
    }

    public function test_lifecycle_policy_runs_when_one_subsystem_uses_elasticsearch(): void
    {
        config([
            'http_logs.driver'              => 'database',
            'activity_logs.driver'          => 'elasticsearch',
            'elastic_audit_metrics.enabled' => false,
        ]);

        $this->artisan('elastic-audit:lifecycle-policy')->assertExitCode(0);

        $this->assertSame(['putLifecyclePolicy'], $this->client->calls);
    }
}
