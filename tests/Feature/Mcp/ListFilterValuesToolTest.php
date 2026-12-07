<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\ListFilterValuesTool;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ListFilterValuesToolTest extends TestCase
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

    public function test_mcp_actions_are_hidden(): void
    {
        $this->client->searchResponse = ['aggregations' => ['actions' => ['buckets' => [
            ['key' => 'order.updated'], ['key' => 'elastic_audit.mcp.tool_called'],
        ]], 'entity_types' => ['buckets' => [
            ['key' => 'order'], ['key' => 'elastic_audit_mcp'],
        ]]]];

        ElasticAuditServer::actingAs($this->user())->tool(ListFilterValuesTool::class, [])
            ->assertOk()
            ->assertStructuredContentPaths(['activity.actions' => ['order.updated'], 'activity.entity_types' => ['order']])
            ->assertDontSee('elastic_audit.mcp.')
            ->assertDontSee('elastic_audit_mcp');
    }

    public function test_disallowed_source_is_reported_hidden(): void
    {
        ElasticAuditMcp::auth(fn ($request, $source) => $source === 'activity');

        ElasticAuditServer::actingAs($this->user())->tool(ListFilterValuesTool::class, [])
            ->assertOk()
            ->assertStructuredContentMissingPaths(['http'])
            ->assertStructuredContentPaths(['hidden' => ['http']]);

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->success === true
            && $job->data->metadata['hidden_sources'] === ['http']);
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
