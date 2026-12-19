<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\Contracts\ActivityLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Tests\Integration\Concerns\UsesElasticsearchContractIndex;

#[Group('integration')]
final class ElasticsearchActivityLogStoreContractTest extends ActivityLogStoreContractTest
{
    use UsesElasticsearchContractIndex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpElasticsearchIndex(AuditStores::ACTIVITY, 'activity-logs:create-index');
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownElasticsearchIndex();
        } finally {
            parent::tearDown();
        }
    }

    protected static function driverProviders(): array
    {
        return [ElasticsearchServiceProvider::class];
    }

    protected function store(): ActivityLogStore
    {
        $store = $this->app->make(ActivityLogStore::class);

        $this->assertInstanceOf(ElasticsearchActivityLogStore::class, $store);

        return $store;
    }

    protected function afterWrite(): void
    {
        $this->refreshElasticsearchIndex();
    }
}
