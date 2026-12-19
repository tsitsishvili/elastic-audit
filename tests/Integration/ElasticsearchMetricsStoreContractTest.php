<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchMetricsStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\Contracts\MetricsStoreContractTest;
use Tsitsishvili\ElasticAudit\Tests\Integration\Concerns\UsesElasticsearchContractIndex;

#[Group('integration')]
final class ElasticsearchMetricsStoreContractTest extends MetricsStoreContractTest
{
    use UsesElasticsearchContractIndex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpElasticsearchIndex(AuditStores::METRICS, 'elastic-audit:metrics:create-index');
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

    protected function store(): MetricsStore
    {
        $store = $this->app->make(MetricsStore::class);

        $this->assertInstanceOf(ElasticsearchMetricsStore::class, $store);

        return $store;
    }

    protected function afterWrite(): void
    {
        $this->refreshElasticsearchIndex();
    }
}
