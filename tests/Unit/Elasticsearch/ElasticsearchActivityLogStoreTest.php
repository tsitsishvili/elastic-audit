<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Elasticsearch;

use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticsearchActivityLogStoreTest extends TestCase
{
    public function test_write_and_write_many_go_through_the_indexer(): void
    {
        $client = new FakeLogElasticsearchClient;
        $store  = $this->store($client);
        $a      = LogDataFactory::activity();
        $b      = LogDataFactory::activity();

        $store->write($a);
        $store->writeMany([$a, $b]);

        $this->assertSame($a->eventId, $client->indexed[0]['id']);
        $this->assertCount(4, $client->bulks[0]['body']);
    }

    public function test_overview_maps_the_aggregations(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 10], 'hits' => []],
            'aggregations' => [
                'by_action' => ['buckets' => [
                    ['key' => 'order.created', 'doc_count' => 6],
                    ['key' => 'order.paid', 'doc_count' => 4],
                ]],
                'distinct_actions' => ['value' => 12],
                'by_actor'         => ['buckets' => [
                    ['key' => 'user', 'doc_count' => 8],
                    ['key' => 'system', 'doc_count' => 2],
                ]],
                'success' => ['buckets' => [
                    ['key' => 1, 'key_as_string' => 'true', 'doc_count' => 7],
                    ['key' => 0, 'key_as_string' => 'false', 'doc_count' => 3],
                ]],
                'over_time' => ['buckets' => [[
                    'key'           => 1797400800000,
                    'key_as_string' => '2026-12-16T10:00:00.000+04:00',
                    'doc_count'     => 10,
                    'success'       => ['buckets' => [
                        ['key' => 1, 'key_as_string' => 'true', 'doc_count' => 7],
                        ['key' => 0, 'key_as_string' => 'false', 'doc_count' => 3],
                    ]],
                ]]],
            ],
        ];

        $o = $this->store($client)->overview(['timezone' => 'Asia/Tbilisi']);

        $this->assertSame(10, $o->total);
        $this->assertSame(7, $o->successCount);
        $this->assertSame(3, $o->failureCount);
        $this->assertSame(['action' => 'order.created', 'count' => 6], $o->actions[0]);
        $this->assertSame(12, $o->distinctActions);
        $this->assertSame(['user' => 8, 'system' => 2], $o->actorTypes);
        $this->assertSame('2026-12-16T10:00:00.000+04:00', $o->buckets[0]->start);
        $this->assertSame(7, $o->buckets[0]->successCount);
        $this->assertSame(3, $o->buckets[0]->failureCount);
    }

    public function test_overview_bucket_start_uses_one_format_for_utc(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 1], 'hits' => []],
            'aggregations' => ['over_time' => ['buckets' => [[
                'key'           => 1797415200000,
                'key_as_string' => '2026-12-16T10:00:00.000Z',
                'doc_count'     => 1,
            ]]]],
        ];

        $o = $this->store($client)->overview(['timezone' => 'UTC']);

        $this->assertSame('2026-12-16T10:00:00.000+00:00', $o->buckets[0]->start);
        $this->assertSame(0, $o->buckets[0]->successCount);
        $this->assertSame(0, $o->buckets[0]->failureCount);
    }

    public function test_prune_deletes_per_retention_value_and_returns_the_total(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'aggregations' => ['retention_buckets' => ['buckets' => [
                ['key' => ['retention_days' => 30]],
                ['key' => ['retention_days' => 90]],
            ]]],
        ];
        $client->deleteResponses = [['deleted' => 4], ['deleted' => 6]];

        $this->assertSame(10, $this->store($client)->prune());
        $this->assertCount(2, $client->deleteCalls);
    }

    private function store(FakeLogElasticsearchClient $client): ElasticsearchActivityLogStore
    {
        return new ElasticsearchActivityLogStore(
            new ActivityLogIndexer($client, 'test_write'),
            new ActivityDashboardQuery($client, 'test_alias'),
            new ElasticsearchRetentionPruner($client),
            'test_alias',
        );
    }
}
