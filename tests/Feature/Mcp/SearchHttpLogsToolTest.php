<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SearchHttpLogsTool;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class SearchHttpLogsToolTest extends TestCase
{
    private FakeLogElasticsearchClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['http_logs.enabled' => true]);
        $this->client = new FakeLogElasticsearchClient;
        $this->app->instance(LogElasticsearchClientInterface::class, $this->client);
        ElasticAuditMcp::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_filters_map_to_terms(): void
    {
        ElasticAuditServer::actingAs($this->user())->tool(SearchHttpLogsTool::class, [
            'provider'     => 'stripe',
            'direction'    => 'outgoing',
            'status_class' => '5xx',
            'success'      => false,
            'timeout'      => true,
        ])->assertOk();

        $body   = $this->client->lastSearch()['body'];
        $filter = $body['query']['bool']['filter'];

        $this->assertContains(['term' => ['provider' => 'stripe']], $filter);
        $this->assertContains(['term' => ['direction' => 'outgoing']], $filter);
        $this->assertContains(['term' => ['http.status_class' => '5xx']], $filter);
        $this->assertContains(['term' => ['success' => false]], $filter);
        $this->assertContains(['term' => ['http.timed_out' => true]], $filter);
        $this->assertSame([['@timestamp' => ['order' => 'desc', 'unmapped_type' => 'date']]], $body['sort']);
        $this->assertSame(25, $body['size']);
    }

    public function test_results_never_contain_url_headers_or_bodies(): void
    {
        $this->client->searchResponse = ['hits' => ['total' => ['value' => 1], 'hits' => [[
            '_id'     => 'doc-1',
            '_source' => [
                'event_id' => 'ev-1',
                'provider' => 'stripe',
                'http'     => ['method' => 'POST', 'host' => 'api.stripe.com', 'path' => '/v1/charges', 'status_code' => 200, 'url' => 'https://api.stripe.com/v1/charges?secret=SECRETURL'],
                'request'  => ['headers' => ['authorization' => 'SECRETHEADER'], 'body' => 'x'],
                'response' => ['body' => 'SECRETBODY'],
            ],
        ]]]];

        ElasticAuditServer::actingAs($this->user())->tool(SearchHttpLogsTool::class, [])
            ->assertOk()
            ->assertSee('api.stripe.com')
            ->assertDontSee('SECRETURL')
            ->assertDontSee('SECRETHEADER')
            ->assertDontSee('SECRETBODY');
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    private function user(): User
    {
        return (new User)->forceFill(['id' => 7]);
    }
}
