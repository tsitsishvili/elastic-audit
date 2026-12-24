<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Dashboard;

use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class HttpLogDashboardQueryTest extends TestCase
{
    public function test_search_builds_pagination_and_sort(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = ['hits' => ['total' => ['value' => 42], 'hits' => []]];

        $result = $this->dashboardQuery($client)->search([], page: 2, perPage: 10);

        $body = $client->lastSearch()['body'];

        $this->assertSame('test_alias', $client->lastSearch()['index']);
        $this->assertSame(10, $body['from']);
        $this->assertSame(10, $body['size']);
        $this->assertSame([['@timestamp' => ['order' => 'desc', 'unmapped_type' => 'date']]], $body['sort']);
        $this->assertSame(42, $result['total']);
    }

    public function test_search_sorts_by_column_with_timestamp_tiebreaker(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search([], sortField: 'http.status_code', sortDir: 'asc');

        $this->assertSame(
            [
                ['http.status_code' => ['order' => 'asc', 'unmapped_type' => 'short']],
                ['@timestamp' => ['order' => 'desc']],
            ],
            $client->lastSearch()['body']['sort'],
        );
    }

    public function test_search_falls_back_to_timestamp_for_unknown_sort(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search([], sortField: 'request.body', sortDir: 'sideways');

        $this->assertSame(
            [['@timestamp' => ['order' => 'desc', 'unmapped_type' => 'date']]],
            $client->lastSearch()['body']['sort'],
        );
    }

    public function test_search_sorts_an_unknown_field_newest_first_whatever_the_direction(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search([], sortField: 'request.body', sortDir: 'asc');

        $this->assertSame(
            [['@timestamp' => ['order' => 'desc', 'unmapped_type' => 'date']]],
            $client->lastSearch()['body']['sort'],
        );
    }

    public function test_search_translates_filters_into_term_clauses(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search([
            'provider'       => 'delivery',
            'direction'      => 'outgoing',
            'status_class'   => '5xx',
            'success'        => 'false',
            'entity_id'      => '42',
            'service'        => 'billing-api',
            'execution_type' => 'http',
            'execution_name' => 'orders.store',
        ]);

        $filter = $client->lastSearch()['body']['query']['bool']['filter'];

        $this->assertContains(['term' => ['provider' => 'delivery']], $filter);
        $this->assertContains(['term' => ['direction' => 'outgoing']], $filter);
        $this->assertContains(['term' => ['http.status_class' => '5xx']], $filter);
        $this->assertContains(['term' => ['success' => false]], $filter);
        $this->assertContains(['term' => ['entity.id' => '42']], $filter);
        $this->assertContains(['term' => ['service.name' => 'billing-api']], $filter);
        $this->assertContains(['term' => ['execution.type' => 'http']], $filter);
        $this->assertContains(['term' => ['execution.name' => 'orders.store']], $filter);
    }

    public function test_search_translates_timeout_filter_into_term_clause(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search(['timeout' => '1']);

        $filter = $client->lastSearch()['body']['query']['bool']['filter'];

        $this->assertContains(['term' => ['http.timed_out' => true]], $filter);
    }

    public function test_search_ignores_falsey_timeout_filter(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search(['timeout' => '0']);

        $filter = $client->lastSearch()['body']['query']['bool']['filter'];

        $this->assertNotContains(['term' => ['http.timed_out' => true]], $filter);
    }

    public function test_search_builds_timestamp_range_from_dates(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search(['from' => '2026-01-01T00:00', 'to' => '2026-02-01T00:00']);

        $filter = $client->lastSearch()['body']['query']['bool']['filter'];

        $this->assertContains(
            ['range' => ['@timestamp' => ['gte' => '2026-01-01T00:00', 'lte' => '2026-02-01T00:00']]],
            $filter,
        );
    }

    public function test_search_returns_sources_with_id(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits' => [
                'total' => ['value' => 1],
                'hits'  => [['_id' => 'abc', '_source' => ['event_id' => 'evt-1', 'provider' => 'payment']]],
            ],
        ];

        $result = $this->dashboardQuery($client)->search([]);

        $this->assertCount(1, $result['hits']);
        $this->assertSame('evt-1', $result['hits'][0]['event_id']);
        $this->assertSame('abc', $result['hits'][0]['_id']);
    }

    public function test_find_queries_by_event_id_and_returns_source(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits' => ['hits' => [['_id' => 'doc-1', '_source' => ['event_id' => 'evt-9']]]],
        ];

        $log = $this->dashboardQuery($client)->find('evt-9');

        $this->assertSame(['term' => ['event_id' => 'evt-9']], $client->lastSearch()['body']['query']);
        $this->assertSame('evt-9', $log['event_id']);
    }

    public function test_find_returns_null_when_missing(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = ['hits' => ['hits' => []]];

        $this->assertNull($this->dashboardQuery($client)->find('missing'));
    }

    public function test_metrics_requests_aggregations(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'hits'         => ['total' => ['value' => 5]],
            'aggregations' => ['by_provider' => ['buckets' => []]],
        ];

        $metrics = $this->dashboardQuery($client)->metrics([]);

        $body = $client->lastSearch()['body'];
        $this->assertSame(0, $body['size']);
        $this->assertArrayHasKey('by_status_class', $body['aggs']);
        $this->assertArrayHasKey('over_time', $body['aggs']);
        $this->assertSame(['filter' => ['term' => ['http.timed_out' => true]]], $body['aggs']['timeouts']);
        $this->assertSame(5, $metrics['total']);
    }

    public function test_filter_options_extracts_bucket_keys(): void
    {
        $client                 = new FakeLogElasticsearchClient;
        $client->searchResponse = [
            'aggregations' => [
                'providers'   => ['buckets' => [['key' => 'delivery'], ['key' => 'payment']]],
                'event_types' => ['buckets' => [['key' => 'order_create']]],
                'services'    => ['buckets' => [['key' => 'billing-api']]],
                'executions'  => ['buckets' => [['key' => 'http']]],
            ],
        ];

        $options = $this->dashboardQuery($client)->filterOptions();

        $this->assertSame(['delivery', 'payment'], $options['providers']);
        $this->assertSame(['order_create'], $options['event_types']);
        $this->assertSame(['billing-api'], $options['services']);
        $this->assertSame(['http'], $options['executions']);
    }

    public function test_search_applies_source_filters(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search([
            'source'         => 'api:queue',
            'source_app'     => 'api',
            'source_runtime' => 'queue',
        ]);

        $this->assertSame([
            ['term' => ['source.name' => 'api:queue']],
            ['term' => ['source.app' => 'api']],
            ['term' => ['source.runtime' => 'queue']],
        ], $client->lastSearch()['body']['query']['bool']['filter']);
    }

    public function test_search_ignores_empty_source_filters(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->search(['source' => '', 'source_app' => null, 'source_runtime' => '']);

        $this->assertSame([], $client->lastSearch()['body']['query']['bool']['filter']);
    }

    public function test_filter_options_lists_the_sources(): void
    {
        $client = new FakeLogElasticsearchClient;

        $client->searchResponse = [
            'aggregations' => [
                'source_names'    => ['buckets' => [['key' => 'api:http'], ['key' => 'api:queue']]],
                'source_apps'     => ['buckets' => [['key' => 'api']]],
                'source_runtimes' => ['buckets' => [['key' => 'http'], ['key' => 'queue']]],
            ],
        ];

        $options = $this->dashboardQuery($client)->filterOptions();
        $aggs    = $client->lastSearch()['body']['aggs'];

        $this->assertSame(['terms' => ['field' => 'source.name', 'size' => 200]], $aggs['source_names']);
        $this->assertSame(['terms' => ['field' => 'source.app', 'size' => 50]], $aggs['source_apps']);
        $this->assertSame(['terms' => ['field' => 'source.runtime', 'size' => 10]], $aggs['source_runtimes']);
        $this->assertSame(['api:http', 'api:queue'], $options['source_names']);
        $this->assertSame(['api'], $options['source_apps']);
        $this->assertSame(['http', 'queue'], $options['source_runtimes']);
    }

    public function test_metrics_requests_the_top_sources(): void
    {
        $client = new FakeLogElasticsearchClient;

        $this->dashboardQuery($client)->metrics([]);

        $this->assertSame(
            ['terms' => ['field' => 'source.name', 'size' => 20]],
            $client->lastSearch()['body']['aggs']['by_source'],
        );
    }

    private function dashboardQuery(FakeLogElasticsearchClient $client): HttpLogDashboardQuery
    {
        return new HttpLogDashboardQuery($client, 'test_alias');
    }
}
