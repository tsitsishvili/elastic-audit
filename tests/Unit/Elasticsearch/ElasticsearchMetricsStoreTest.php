<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Elasticsearch;

use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchMetricsStore;
use Tsitsishvili\ElasticAudit\Services\MetricsIndexer;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticsearchMetricsStoreTest extends TestCase
{
    public function test_overview_maps_the_aggregations(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 4], 'hits' => []],
            'aggregations' => [
                'duration' => ['value' => 12.5],
                'latency'  => ['values' => ['50.0' => 10, '95.0' => 30, '99.0' => 40]],
                'failures' => ['doc_count' => 1],
                'profiled' => ['doc_count' => 1],
                'by_type'  => ['buckets' => [
                    ['key' => 'request', 'doc_count' => 3],
                    ['key' => 'command', 'doc_count' => 1],
                ]],
                'slowest' => ['buckets' => [
                    ['key' => 'GET orders.index', 'doc_count' => 2, 'avg_duration' => ['value' => 20.5]],
                    ['key' => 'GET orders.show', 'doc_count' => 2, 'avg_duration' => ['value' => 4.25]],
                ]],
                'throughput' => ['buckets' => [
                    [
                        'key'           => 1797674400000,
                        'key_as_string' => '2026-12-19T10:00:00.000Z',
                        'doc_count'     => 3,
                        'failures'      => ['doc_count' => 1],
                        'p95'           => ['values' => ['95.0' => 33.0]],
                    ],
                    [
                        'key'           => 1797678000000,
                        'key_as_string' => '2026-12-19T11:00:00.000Z',
                        'doc_count'     => 0,
                        'failures'      => ['doc_count' => 0],
                        'p95'           => ['values' => ['95.0' => null]],
                    ],
                ]],
            ],
        ];

        $o = $this->store($client)->overview(['timezone' => 'UTC']);

        $this->assertSame(4, $o->total);
        $this->assertSame(1, $o->failures);
        $this->assertSame(1, $o->profiled);
        $this->assertSame(12.5, $o->averageMs);
        $this->assertSame(10.0, $o->p50Ms);
        $this->assertSame(30.0, $o->p95Ms);
        $this->assertSame(40.0, $o->p99Ms);
        $this->assertSame([['key' => 'request', 'count' => 3], ['key' => 'command', 'count' => 1]], $o->byType);
        $this->assertSame([
            ['key' => 'GET orders.index', 'avg_ms' => 20.5],
            ['key' => 'GET orders.show', 'avg_ms' => 4.25],
        ], $o->slowest);
        $this->assertCount(2, $o->buckets);
        $this->assertSame('2026-12-19T10:00:00.000+00:00', $o->buckets[0]->start);
        $this->assertSame(3, $o->buckets[0]->count);
        $this->assertSame(1, $o->buckets[0]->failures);
        $this->assertSame(33.0, $o->buckets[0]->p95Ms);
        $this->assertSame('2026-12-19T11:00:00.000+00:00', $o->buckets[1]->start);
        $this->assertSame(0, $o->buckets[1]->count);
        $this->assertNull($o->buckets[1]->p95Ms);
    }

    public function test_overview_formats_bucket_starts_in_the_requested_zone(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 1], 'hits' => []],
            'aggregations' => ['throughput' => ['buckets' => [[
                'key'           => 1797674400000,
                'key_as_string' => '2026-12-19T10:00:00.000Z',
                'doc_count'     => 1,
            ]]]],
        ];

        $o = $this->store($client)->overview(['timezone' => 'Asia/Tbilisi']);

        $this->assertSame('2026-12-19T14:00:00.000+04:00', $o->buckets[0]->start);
    }

    public function test_overview_reads_percentiles_keyed_without_a_decimal(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 1], 'hits' => []],
            'aggregations' => ['latency' => ['values' => ['50' => 10, '95' => 30, '99' => 40]]],
        ];

        $o = $this->store($client)->overview([]);

        $this->assertSame(10.0, $o->p50Ms);
        $this->assertSame(30.0, $o->p95Ms);
        $this->assertSame(40.0, $o->p99Ms);
    }

    public function test_an_empty_response_gives_an_empty_overview(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = ['hits' => ['total' => ['value' => 0], 'hits' => []]];

        $o = $this->store($client)->overview([]);

        $this->assertSame(0, $o->total);
        $this->assertSame(0, $o->failures);
        $this->assertSame(0, $o->profiled);
        $this->assertNull($o->averageMs);
        $this->assertNull($o->p50Ms);
        $this->assertNull($o->p95Ms);
        $this->assertNull($o->p99Ms);
        $this->assertSame([], $o->byType);
        $this->assertSame([], $o->slowest);
        $this->assertSame([], $o->buckets);
    }

    public function test_write_many_bulk_indexes_metric_records(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->store($client)->writeMany([LogDataFactory::metric(), LogDataFactory::metric()]);

        $this->assertCount(4, $client->bulks[0]['body']);
        $this->assertSame('test_write', $client->bulks[0]['body'][0]['index']['_index']);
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
        $this->assertCount(2, $client->deleteCalls);
        $this->assertSame('test_alias', $client->deleteCalls[0]['index']);
    }

    private function store(FakeLogElasticsearchClient $client): ElasticsearchMetricsStore
    {
        return new ElasticsearchMetricsStore(
            new MetricsIndexer($client, 'test_write'),
            new MetricsDashboardQuery($client, 'test_alias', 'test_profiles'),
            new ElasticsearchRetentionPruner($client),
            'test_alias',
        );
    }
}
