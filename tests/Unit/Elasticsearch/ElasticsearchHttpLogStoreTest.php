<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Elasticsearch;

use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticsearchHttpLogStoreTest extends TestCase
{
    public function test_write_and_write_many_go_through_the_indexer(): void
    {
        $client = new FakeLogElasticsearchClient;
        $store  = $this->store($client);
        $a      = LogDataFactory::http();
        $b      = LogDataFactory::http();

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
                'by_status_class' => ['buckets' => [
                    ['key' => '2xx', 'doc_count' => 7],
                    ['key' => '5xx', 'doc_count' => 3],
                ]],
                'success' => ['buckets' => [
                    ['key' => 1, 'key_as_string' => 'true', 'doc_count' => 7],
                    ['key' => 0, 'key_as_string' => 'false', 'doc_count' => 3],
                ]],
                'timeouts'     => ['doc_count' => 2],
                'by_direction' => ['buckets' => [
                    ['key' => 'outgoing', 'doc_count' => 8],
                    ['key' => 'incoming', 'doc_count' => 2],
                ]],
                'latency'     => ['avg' => 120.5],
                'latency_pct' => ['values' => ['95.0' => 300.0]],
                'by_provider' => ['buckets' => [
                    ['key' => 'stripe', 'doc_count' => 6, 'latency_avg' => ['value' => 100.0]],
                    ['key' => 'bog', 'doc_count' => 4, 'latency_avg' => ['value' => 150.0]],
                ]],
                'over_time' => ['buckets' => [[
                    'key'             => 1797400800000,
                    'key_as_string'   => '2026-12-16T10:00:00.000+04:00',
                    'doc_count'       => 10,
                    'by_status_class' => ['buckets' => [
                        ['key' => '2xx', 'doc_count' => 7],
                        ['key' => '5xx', 'doc_count' => 3],
                    ]],
                    'latency_avg' => ['value' => 120.5],
                    'latency_p95' => ['values' => ['95.0' => 280.0]],
                ]]],
            ],
        ];

        $o = $this->store($client)->overview(['timezone' => 'Asia/Tbilisi']);

        $this->assertSame(10, $o->total);
        $this->assertSame(['2xx' => 7, '5xx' => 3], $o->statusClasses);
        $this->assertSame(7, $o->successCount);
        $this->assertSame(2, $o->timeoutCount);
        $this->assertSame(['outgoing' => 8, 'incoming' => 2], $o->directions);
        $this->assertSame(120.5, $o->latencyAvgMs);
        $this->assertSame(300.0, $o->latencyP95Ms);
        $this->assertSame(['provider' => 'stripe', 'count' => 6, 'latency_avg_ms' => 100.0], $o->providers[0]);
        $this->assertSame('2026-12-16T10:00:00.000+04:00', $o->buckets[0]->start);
        $this->assertSame(10, $o->buckets[0]->count);
        $this->assertSame(['2xx' => 7, '5xx' => 3], $o->buckets[0]->statusClasses);
        $this->assertSame(120.5, $o->buckets[0]->latencyAvgMs);
        $this->assertSame(280.0, $o->buckets[0]->latencyP95Ms);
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
    }

    public function test_overview_keeps_missing_percentiles_null(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 1], 'hits' => []],
            'aggregations' => [
                'latency'     => [],
                'latency_pct' => ['values' => ['95.0' => null]],
            ],
        ];

        $o = $this->store($client)->overview([]);

        $this->assertNull($o->latencyAvgMs);
        $this->assertNull($o->latencyP95Ms);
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

    private function store(FakeLogElasticsearchClient $client): ElasticsearchHttpLogStore
    {
        return new ElasticsearchHttpLogStore(
            new HttpLogIndexer($client, 'test_write'),
            new HttpLogDashboardQuery($client, 'test_alias'),
            new ElasticsearchRetentionPruner($client),
            'test_alias',
        );
    }
}
