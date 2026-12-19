<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/** The Elasticsearch provider registered before the core one, as a different discovery order would. */
class ElasticsearchProviderFirstTest extends TestCase
{
    public function test_stores_and_derived_index_names_do_not_depend_on_provider_order(): void
    {
        $this->assertInstanceOf(ElasticsearchHttpLogStore::class, $this->app->make(HttpLogStore::class));
        $this->assertInstanceOf(ElasticsearchActivityLogStore::class, $this->app->make(ActivityLogStore::class));
        $this->assertSame('test_app_http_logs', config('http_logs.index_alias'));
        $this->assertSame('test_app_activity_logs_write', config('activity_logs.index_alias_write'));
        $this->assertNotNull(config('http_logs.enabled'));
    }

    protected function getPackageProviders($app): array
    {
        return [ElasticsearchServiceProvider::class, ElasticAuditServiceProvider::class];
    }
}
