<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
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
