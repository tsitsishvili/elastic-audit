<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Storage;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\UnknownStoreDriver;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

final class AuditStoresTest extends TestCase
{
    public function test_defaults_to_the_elasticsearch_driver(): void
    {
        $stores = $this->app->make(AuditStores::class);

        $this->assertSame('elasticsearch', $stores->driver(AuditStores::HTTP));
        $this->assertSame('elasticsearch', $stores->driver(AuditStores::ACTIVITY));
        $this->assertInstanceOf(ElasticsearchHttpLogStore::class, $this->app->make(HttpLogStore::class));
        $this->assertInstanceOf(ElasticsearchActivityLogStore::class, $this->app->make(ActivityLogStore::class));
    }

    public function test_resolves_an_extended_driver(): void
    {
        $fake   = new InMemoryHttpLogStore;
        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $fake);
        config(['http_logs.driver' => 'memory']);

        $this->assertTrue($stores->has(AuditStores::HTTP, 'memory'));
        $this->assertContains('memory', $stores->drivers(AuditStores::HTTP));
        $this->assertSame($fake, $this->app->make(HttpLogStore::class));
    }

    public function test_unknown_driver_throws_when_used_not_when_booting(): void
    {
        config(['http_logs.driver' => 'nope']);

        $this->expectException(UnknownStoreDriver::class);
        $this->expectExceptionMessage('HTTP logs use the [nope] storage driver, which no installed package provides.');

        $this->app->make(HttpLogStore::class);
    }

    public function test_unknown_activity_driver_message(): void
    {
        config(['activity_logs.driver' => 'nope']);

        $this->expectException(UnknownStoreDriver::class);
        $this->expectExceptionMessage('Activity logs use the [nope] storage driver, which no installed package provides.');

        $this->app->make(ActivityLogStore::class);
    }

    public function test_each_subsystem_resolves_its_own_driver(): void
    {
        $fake = new InMemoryHttpLogStore;
        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $fake);
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'elasticsearch']);

        $this->assertSame($fake, $this->app->make(HttpLogStore::class));
        $this->assertInstanceOf(ElasticsearchActivityLogStore::class, $this->app->make(ActivityLogStore::class));
    }
}
