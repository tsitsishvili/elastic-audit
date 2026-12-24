<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Elasticsearch;

use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\RecordedElasticsearch;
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

    public function test_overview_counts_the_sources(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 10], 'hits' => []],
            'aggregations' => ['by_source' => ['buckets' => [
                ['key' => 'api:http', 'doc_count' => 7],
                ['key' => 'api:queue', 'doc_count' => 3],
            ]]],
        ];

        $this->assertSame(['api:http' => 7, 'api:queue' => 3], $this->store($client)->overview([])->sources);
    }

    public function test_overview_has_no_sources_without_the_aggregation(): void
    {
        $this->assertSame([], $this->store(new FakeLogElasticsearchClient)->overview([])->sources);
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

    public function test_a_change_as_deep_as_json_decodes_is_sent_and_read(): void
    {
        // What json_decode() reads of a JSON attribute by default: 511 levels, which the record holds three levels down.
        $value = ['ok' => true];

        for ($level = 1; $level < 511; $level++) {
            $value = ['next' => $value];
        }

        $deep   = LogDataFactory::activity(['changes' => ['settings' => ['old' => null, 'new' => $value]]]);
        $other  = LogDataFactory::activity();
        $record = ActivityLogRecord::fromData($deep);

        $elasticsearch = new RecordedElasticsearch(
            '{"errors":false,"items":[]}',
            '{"_id":"deep","result":"updated"}',
            RecordedElasticsearch::hits($record),
            RecordedElasticsearch::hits(ActivityLogRecord::fromData($other), $record),
        );
        $store = $this->store($elasticsearch->client);

        $store->writeMany([$other, $deep]);
        $store->write($deep);

        $this->assertCount(2, $elasticsearch->sent());

        [$bulk, $index] = $elasticsearch->sent();
        $lines          = explode("\n", $bulk);

        // Compared with ===, because a failed assertSame() would print both.
        $this->assertCount(5, $lines);
        $this->assertSame(ActivityLogRecord::fromData($other), RecordedElasticsearch::decoded($lines[1]));
        $this->assertTrue($record === RecordedElasticsearch::decoded($lines[3]), 'The bulk did not hold the record with a deep change as written.');
        $this->assertTrue($record === RecordedElasticsearch::decoded($index), 'The record with a deep change was not sent as written.');

        $found = $store->find($deep->eventId);
        $page  = $store->search([]);

        $this->assertTrue($record + ['_id' => $deep->eventId] === $found, 'The record with a deep change did not read back as written.');
        $this->assertSame(2, $page['total']);
        $this->assertSame($other->eventId, $page['hits'][0]['event_id']);
        $this->assertTrue($record + ['_id' => $deep->eventId] === $page['hits'][1], 'The page did not hold the record with a deep change as written.');
    }

    public function test_a_record_json_cannot_hold_is_sent_without_those_parts_and_the_batch_is_sent(): void
    {
        $before  = LogDataFactory::activity();
        $numbers = LogDataFactory::activity([
            'action'   => 'rate.updated',
            'changes'  => ['rate' => ['old' => 1.5, 'new' => NAN]],
            'metadata' => ['ratio' => INF, 'floor' => -INF],
        ]);
        $after = LogDataFactory::activity();

        $elasticsearch = new RecordedElasticsearch('{"errors":false,"items":[]}');

        $this->store($elasticsearch->client)->writeMany([$before, $numbers, $after]);

        $this->assertCount(1, $elasticsearch->sent());

        $lines = explode("\n", $elasticsearch->sent()[0]);

        $this->assertCount(7, $lines);
        $this->assertSame(ActivityLogRecord::fromData($before), RecordedElasticsearch::decoded($lines[1]));
        $this->assertSame(ActivityLogRecord::fromData($after), RecordedElasticsearch::decoded($lines[5]));

        $expected             = ActivityLogRecord::fromData($numbers);
        $expected['changes']  = ['rate' => ['old' => 1.5, 'new' => 'NAN']];
        $expected['metadata'] = ['ratio' => 'INF', 'floor' => '-INF'];

        $this->assertSame(['index' => ['_index' => 'test_write', '_id' => $numbers->eventId]], RecordedElasticsearch::decoded($lines[2]));
        $this->assertSame($expected, RecordedElasticsearch::decoded($lines[3]));
    }

    private function store(LogElasticsearchClientInterface $client): ElasticsearchActivityLogStore
    {
        return new ElasticsearchActivityLogStore(
            new ActivityLogIndexer($client, 'test_write'),
            new ActivityDashboardQuery($client, 'test_alias'),
            new ElasticsearchRetentionPruner($client),
            'test_alias',
        );
    }
}
