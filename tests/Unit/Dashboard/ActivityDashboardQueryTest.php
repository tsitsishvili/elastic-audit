<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;

class ActivityDashboardQueryTest extends TestCase
{
    private const READ_ALIAS = 'app_activity_logs';

    private FakeLogElasticsearchClient $client;

    private ActivityDashboardQuery $query;

    protected function setUp(): void
    {
        $this->client = new FakeLogElasticsearchClient;
        $this->query  = new ActivityDashboardQuery($this->client, self::READ_ALIAS);
    }

    public function test_search_queries_correct_index(): void
    {
        $this->query->search([]);
        $this->assertSame(self::READ_ALIAS, $this->client->lastSearch()['index']);
    }

    public function test_search_sorts_by_column_with_timestamp_tiebreaker(): void
    {
        $this->query->search([], sortField: 'actor.type', sortDir: 'asc');

        $this->assertSame(
            [
                ['actor.type' => ['order' => 'asc', 'unmapped_type' => 'keyword']],
                ['@timestamp' => ['order' => 'desc']],
            ],
            $this->client->lastSearch()['body']['sort'],
        );
    }

    public function test_search_falls_back_to_timestamp_for_unknown_sort(): void
    {
        $this->query->search([], sortField: 'changes', sortDir: 'sideways');

        $this->assertSame(
            [['@timestamp' => ['order' => 'desc', 'unmapped_type' => 'date']]],
            $this->client->lastSearch()['body']['sort'],
        );
    }

    public function test_search_sorts_an_unknown_field_newest_first_whatever_the_direction(): void
    {
        $this->query->search([], sortField: 'changes', sortDir: 'asc');

        $this->assertSame(
            [['@timestamp' => ['order' => 'desc', 'unmapped_type' => 'date']]],
            $this->client->lastSearch()['body']['sort'],
        );
    }

    public function test_search_applies_action_filter(): void
    {
        $this->query->search(['action' => 'order.updated']);

        $filter = $this->client->lastSearch()['body']['query']['bool']['filter'];
        $terms  = array_column($filter, 'term');

        $this->assertTrue(
            collect($terms)->contains(fn ($t) => ($t['action'] ?? null) === 'order.updated'),
        );
    }

    public function test_search_applies_actor_type_filter(): void
    {
        $this->query->search(['actor_type' => 'user']);

        $filter = $this->client->lastSearch()['body']['query']['bool']['filter'];
        $terms  = array_column($filter, 'term');

        $this->assertTrue(
            collect($terms)->contains(fn ($t) => ($t['actor.type'] ?? null) === 'user'),
        );
    }

    public function test_search_applies_service_and_execution_filters(): void
    {
        $this->query->search([
            'service'        => 'billing-api',
            'execution_type' => 'queue',
            'execution_name' => 'App\\Jobs\\SyncInvoice',
        ]);

        $filter = $this->client->lastSearch()['body']['query']['bool']['filter'];

        $this->assertContains(['term' => ['service.name' => 'billing-api']], $filter);
        $this->assertContains(['term' => ['execution.type' => 'queue']], $filter);
        $this->assertContains(['term' => ['execution.name' => 'App\\Jobs\\SyncInvoice']], $filter);
    }

    public function test_exclude_action_prefix_adds_must_not_prefix(): void
    {
        $this->query->search(['exclude_action_prefix' => 'elastic_audit.mcp.']);

        $this->assertContains(
            ['bool' => ['must_not' => [['prefix' => ['action' => 'elastic_audit.mcp.']]]]],
            $this->client->lastSearch()['body']['query']['bool']['filter'],
        );
    }

    public function test_find_returns_null_when_no_hit(): void
    {
        $this->client->searchResponse = ['hits' => ['total' => ['value' => 0], 'hits' => []]];

        $result = $this->query->find('nonexistent-id');

        $this->assertNull($result);
    }

    public function test_find_returns_source_with_id(): void
    {
        $this->client->searchResponse = [
            'hits' => [
                'total' => ['value' => 1],
                'hits'  => [
                    ['_id' => 'doc-1', '_source' => ['event_id' => 'ev-1', 'action' => 'order.updated']],
                ],
            ],
        ];

        $result = $this->query->find('ev-1');

        $this->assertSame('ev-1', $result['event_id']);
        $this->assertSame('doc-1', $result['_id']);
    }

    public function test_filter_options_returns_actions_actor_types_entity_types(): void
    {
        $this->client->searchResponse = [
            'hits'         => ['total' => ['value' => 0], 'hits' => []],
            'aggregations' => [
                'actions'      => ['buckets' => [['key' => 'order.updated'], ['key' => 'order.created']]],
                'actor_types'  => ['buckets' => [['key' => 'user']]],
                'entity_types' => ['buckets' => [['key' => 'order']]],
                'services'     => ['buckets' => [['key' => 'billing-api']]],
                'executions'   => ['buckets' => [['key' => 'http'], ['key' => 'queue']]],
            ],
        ];

        $options = $this->query->filterOptions();

        $this->assertSame(['order.updated', 'order.created'], $options['actions']);
        $this->assertSame(['user'], $options['actor_types']);
        $this->assertSame(['order'], $options['entity_types']);
        $this->assertSame(['billing-api'], $options['services']);
        $this->assertSame(['http', 'queue'], $options['executions']);
    }

    public function test_search_applies_source_filters(): void
    {
        $this->query->search([
            'source'         => 'api:queue',
            'source_app'     => 'api',
            'source_runtime' => 'queue',
        ]);

        $this->assertSame([
            ['term' => ['source.name' => 'api:queue']],
            ['term' => ['source.app' => 'api']],
            ['term' => ['source.runtime' => 'queue']],
        ], $this->client->lastSearch()['body']['query']['bool']['filter']);
    }

    public function test_search_ignores_empty_source_filters(): void
    {
        $this->query->search(['source' => '', 'source_app' => null, 'source_runtime' => '']);

        $this->assertSame([], $this->client->lastSearch()['body']['query']['bool']['filter']);
    }

    public function test_filter_options_lists_the_sources(): void
    {
        $this->client->searchResponse = [
            'aggregations' => [
                'source_names'    => ['buckets' => [['key' => 'api:http'], ['key' => 'api:queue']]],
                'source_apps'     => ['buckets' => [['key' => 'api']]],
                'source_runtimes' => ['buckets' => [['key' => 'http'], ['key' => 'queue']]],
            ],
        ];

        $options = $this->query->filterOptions();
        $aggs    = $this->client->lastSearch()['body']['aggs'];

        $this->assertSame(['terms' => ['field' => 'source.name', 'size' => 200]], $aggs['source_names']);
        $this->assertSame(['terms' => ['field' => 'source.app', 'size' => 50]], $aggs['source_apps']);
        $this->assertSame(['terms' => ['field' => 'source.runtime', 'size' => 10]], $aggs['source_runtimes']);
        $this->assertSame(['api:http', 'api:queue'], $options['source_names']);
        $this->assertSame(['api'], $options['source_apps']);
        $this->assertSame(['http', 'queue'], $options['source_runtimes']);
    }

    public function test_metrics_requests_the_top_sources(): void
    {
        $this->query->metrics([]);

        $this->assertSame(
            ['terms' => ['field' => 'source.name', 'size' => 20]],
            $this->client->lastSearch()['body']['aggs']['by_source'],
        );
    }
}
