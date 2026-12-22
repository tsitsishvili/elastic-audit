<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchProfileStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Testing\Contracts\ProfileStoreContractTest;
use Tsitsishvili\ElasticAudit\Tests\Integration\Concerns\UsesElasticsearchContractIndex;

#[Group('integration')]
final class ElasticsearchProfileStoreContractTest extends ProfileStoreContractTest
{
    use UsesElasticsearchContractIndex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpElasticsearchIndex('elastic_audit_metrics.profiles', 'elastic-audit:profiles:create-index');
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

    protected function store(): ProfileStore
    {
        $store = $this->app->make(ProfileStore::class);

        $this->assertInstanceOf(ElasticsearchProfileStore::class, $store);

        return $store;
    }

    protected function afterWrite(): void
    {
        $this->refreshElasticsearchIndex();
    }
}
