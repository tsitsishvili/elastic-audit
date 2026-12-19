<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/** The core provider on its own, as an application without the Elasticsearch package runs it. */
class CoreProviderTest extends TestCase
{
    private InMemoryHttpLogStore $http;

    protected function setUp(): void
    {
        parent::setUp();

        Dashboard::auth(fn () => true);

        $this->http = new InMemoryHttpLogStore;
        $activity   = new InMemoryActivityLogStore;
        $stores     = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $this->http);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => $activity);
        config(['http_logs.enabled' => true, 'http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);

        parent::tearDown();
    }

    public function test_elasticsearch_stores_are_added_when_audit_stores_was_resolved_first(): void
    {
        $stores = $this->app->make(AuditStores::class);
        $this->assertFalse($stores->has(AuditStores::HTTP, 'elasticsearch'));

        $this->app->register(ElasticsearchServiceProvider::class);

        $this->assertSame($stores, $this->app->make(AuditStores::class));
        $this->assertTrue($stores->has(AuditStores::HTTP, 'elasticsearch'));
        $this->assertTrue($stores->has(AuditStores::ACTIVITY, 'elasticsearch'));
    }

    protected function getPackageProviders($app): array
    {
        return [ElasticAuditServiceProvider::class];
    }
}
