<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Elasticsearch;

use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchProfileStore;
use Tsitsishvili\ElasticAudit\Services\ProfileIndexer;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticsearchProfileStoreTest extends TestCase
{
    public function test_write_goes_through_the_indexer(): void
    {
        $client = new FakeLogElasticsearchClient;
        $data   = LogDataFactory::profile();

        $this->store($client)->write($data);

        $this->assertSame($data->profileId, $client->indexed[0]['id']);
        $this->assertSame('test_write', $client->indexed[0]['index']);
    }

    public function test_find_returns_the_source_with_its_id(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = ['hits' => ['hits' => [
            ['_id' => 'p1', '_source' => ['profile_id' => 'p1', 'driver' => 'excimer']],
        ]]];

        $this->assertSame(
            ['profile_id' => 'p1', 'driver' => 'excimer', '_id' => 'p1'],
            $this->store($client)->find('p1'),
        );
    }

    public function test_find_returns_null_without_a_hit(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = ['hits' => ['hits' => []]];

        $this->assertNull($this->store($client)->find('missing'));
    }

    public function test_prune_deletes_per_retention_value(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'aggregations' => ['retention_buckets' => ['buckets' => [
                ['key' => ['retention_days' => 1]],
                ['key' => ['retention_days' => 30]],
            ]]],
        ];
        $client->deleteResponses = [['deleted' => 2], ['deleted' => 3]];

        $this->assertSame(5, $this->store($client)->prune());
        $this->assertSame('test_profiles', $client->deleteCalls[0]['index']);
    }

    private function store(FakeLogElasticsearchClient $client): ElasticsearchProfileStore
    {
        return new ElasticsearchProfileStore(
            new ProfileIndexer($client, 'test_write'),
            new MetricsDashboardQuery($client, 'test_alias', 'test_profiles'),
            new ElasticsearchRetentionPruner($client),
            'test_profiles',
        );
    }
}
