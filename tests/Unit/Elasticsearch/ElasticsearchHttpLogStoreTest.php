<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Elasticsearch;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchJson;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\RecordedElasticsearch;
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

    #[DataProvider('deepBodies')]
    public function test_a_body_as_deep_as_the_core_decodes_is_sent_and_read(int $levels): void
    {
        $payload = new RedactedHttpPayload(['accept' => ['application/json']], self::body($levels), null, null, false);
        $deep    = LogDataFactory::http(['request' => $payload, 'response' => $payload]);
        $other   = LogDataFactory::http();
        $record  = HttpLogRecord::fromData($deep);

        $elasticsearch = new RecordedElasticsearch(
            '{"errors":false,"items":[]}',
            '{"_id":"deep","result":"updated"}',
            RecordedElasticsearch::hits($record),
            RecordedElasticsearch::hits(HttpLogRecord::fromData($other), $record),
        );
        $store = $this->store($elasticsearch->client);

        $store->writeMany([$other, $deep]);
        $store->write($deep);

        $this->assertCount(2, $elasticsearch->sent());

        [$bulk, $index] = $elasticsearch->sent();
        $lines          = explode("\n", $bulk);

        // Compared with ===, because a failed assertSame() would print both.
        $this->assertCount(5, $lines);
        $this->assertSame(HttpLogRecord::fromData($other), RecordedElasticsearch::decoded($lines[1]));
        $this->assertTrue($record === RecordedElasticsearch::decoded($lines[3]), 'The bulk did not hold the record with a deep body as written.');
        $this->assertTrue($record === RecordedElasticsearch::decoded($index), 'The record with a deep body was not sent as written.');

        $found = $store->find($deep->eventId);
        $page  = $store->search([]);

        $this->assertTrue($record + ['_id' => $deep->eventId] === $found, 'The record with a deep body did not read back as written.');
        $this->assertSame(2, $page['total']);
        $this->assertSame($other->eventId, $page['hits'][0]['event_id']);
        $this->assertTrue($record + ['_id' => $deep->eventId] === $page['hits'][1], 'The page did not hold the record with a deep body as written.');
    }

    /**
     * json_decode() at the core's depth of 512 reads a body of 511 levels, and the record holds it two levels down.
     *
     * @return iterable<string, array{int}>
     */
    public static function deepBodies(): iterable
    {
        yield 'a record of 508 levels, which a search response could not be read with' => [506];

        yield 'a record of 512 levels, the most the Elasticsearch client encodes' => [510];

        yield 'a record of 513 levels' => [511];
    }

    public function test_a_request_with_a_body_as_deep_as_the_core_decodes_is_logged(): void
    {
        $json          = str_repeat('[', 511).'1'.str_repeat(']', 511);
        $elasticsearch = new RecordedElasticsearch('{"_id":"logged","result":"created"}');

        $this->app->instance(LogElasticsearchClientInterface::class, $elasticsearch->client);

        HttpLog::logIncoming(
            request: Request::create('/webhooks/delivery', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json),
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryStatusCallback,
            context: HttpLogContext::forEntity(entityType: TestEntityType::Order, entityId: '42'),
        );

        $this->assertCount(1, $elasticsearch->sent());
        $this->assertTrue(
            json_decode($json, true) === RecordedElasticsearch::decoded($elasticsearch->sent()[0])['request']['body'],
            'The body was not sent as it came.',
        );
    }

    public function test_a_record_json_cannot_hold_is_sent_without_those_parts_and_the_batch_is_sent(): void
    {
        $headers = ['accept' => ['application/json']];
        $before  = LogDataFactory::http();
        $tooDeep = LogDataFactory::http([
            'requestId' => 'req-too-deep',
            'request'   => new RedactedHttpPayload($headers, self::body(ElasticsearchJson::MAX_DEPTH), '[[[', 'sha256:abc', false),
        ]);
        $numbers = LogDataFactory::http([
            'requestId' => 'req-numbers',
            'response'  => new RedactedHttpPayload($headers, ['amount' => INF, 'rates' => [NAN, -INF, 2.0]], null, null, false),
        ]);
        $after = LogDataFactory::http();

        $elasticsearch = new RecordedElasticsearch('{"errors":false,"items":[]}');

        $this->store($elasticsearch->client)->writeMany([$before, $tooDeep, $numbers, $after]);

        $this->assertCount(1, $elasticsearch->sent());

        $lines = explode("\n", $elasticsearch->sent()[0]);

        $this->assertCount(9, $lines);

        // The records sent with them are whole.
        $this->assertSame(HttpLogRecord::fromData($before), RecordedElasticsearch::decoded($lines[1]));
        $this->assertSame(HttpLogRecord::fromData($after), RecordedElasticsearch::decoded($lines[7]));

        $expected                     = HttpLogRecord::fromData($numbers);
        $expected['response']['body'] = ['amount' => 'INF', 'rates' => ['NAN', '-INF', 2.0]];

        $this->assertSame(['index' => ['_index' => 'test_write', '_id' => $numbers->eventId]], RecordedElasticsearch::decoded($lines[4]));
        $this->assertSame($expected, RecordedElasticsearch::decoded($lines[5]));

        // The record, its request and 62 levels of the body are kept, and everything beside the body.
        $sent   = RecordedElasticsearch::decoded($lines[3]);
        $levels = 2;
        $value  = $sent['request']['body'] ?? null;

        while (is_array($value)) {
            $levels++;
            $value = $value['next'] ?? null;
        }

        $this->assertSame(64, $levels);
        $this->assertSame('[removed by elastic-audit: nested more than 64 levels deep]', $value);

        $expected = HttpLogRecord::fromData($tooDeep);

        unset($expected['request']['body'], $sent['request']['body']);

        $this->assertSame(['index' => ['_index' => 'test_write', '_id' => $tooDeep->eventId]], RecordedElasticsearch::decoded($lines[2]));
        $this->assertSame($expected, $sent);
    }

    private function store(LogElasticsearchClientInterface $client): ElasticsearchHttpLogStore
    {
        return new ElasticsearchHttpLogStore(
            new HttpLogIndexer($client, 'test_write'),
            new HttpLogDashboardQuery($client, 'test_alias'),
            new ElasticsearchRetentionPruner($client),
            'test_alias',
        );
    }

    /**
     * A body of $levels arrays, each the `next` of the one around it.
     *
     * @return array<string, mixed>
     */
    private static function body(int $levels): array
    {
        $body = ['ok' => true];

        for ($level = 1; $level < $levels; $level++) {
            $body = ['next' => $body];
        }

        return $body;
    }
}
