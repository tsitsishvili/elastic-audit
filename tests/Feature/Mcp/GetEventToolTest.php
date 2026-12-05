<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\GetEventTool;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class GetEventToolTest extends TestCase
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

    public function test_http_bodies_hidden_by_default(): void
    {
        $this->client->searchResponse = $this->httpHit();

        ElasticAuditServer::actingAs($this->user())->tool(GetEventTool::class, ['source' => 'http', 'event_id' => 'ev-1'])
            ->assertOk()
            ->assertStructuredContentPaths(['found' => true, 'source' => 'http', 'event.event_id' => 'ev-1'])
            ->assertDontSee('REQBODY')
            ->assertDontSee('RESBODY');
    }

    public function test_http_bodies_returned_when_enabled(): void
    {
        config(['elastic_audit_mcp.include_http_bodies' => true]);
        $this->client->searchResponse = $this->httpHit();

        ElasticAuditServer::actingAs($this->user())->tool(GetEventTool::class, ['source' => 'http', 'event_id' => 'ev-1'])
            ->assertOk()
            ->assertSee('REQBODY')
            ->assertSee('RESBODY')
            ->assertStructuredContentMissingPaths(['event._id']);
    }

    public function test_source_not_allowed_is_refused_and_audited(): void
    {
        ElasticAuditMcp::auth(null);
        ElasticAuditMcp::auth(fn ($request, $source) => $source === 'activity');
        $this->app['env'] = 'production';

        ElasticAuditServer::tool(GetEventTool::class, ['source' => 'http', 'event_id' => 'ev-1'])
            ->assertHasErrors(['You do not have access to this data.']);

        $this->assertSame([], $this->client->searchCalls);
        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->actorType === 'guest'
            && $job->data->success === false
            && $job->data->metadata['hidden_sources'] === ['http']);
    }

    public function test_mcp_audit_record_reads_as_not_found(): void
    {
        $this->client->searchResponse = ['hits' => ['total' => ['value' => 1], 'hits' => [
            ['_id' => 'doc-1', '_source' => ['event_id' => 'ev-1', 'action' => 'elastic_audit.mcp.tool_called']],
        ]]];

        ElasticAuditServer::actingAs($this->user())->tool(GetEventTool::class, ['source' => 'activity', 'event_id' => 'ev-1'])
            ->assertOk()
            ->assertStructuredContentPaths(['found' => false])
            ->assertStructuredContentMissingPaths(['event']);
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    private function user(): User
    {
        return (new User)->forceFill(['id' => 7]);
    }

    private function httpHit(): array
    {
        return ['hits' => ['total' => ['value' => 1], 'hits' => [[
            '_id'     => 'doc-1',
            '_source' => ['event_id' => 'ev-1', 'provider' => 'stripe', 'request' => ['body' => 'REQBODY'], 'response' => ['body' => 'RESBODY']],
        ]]]];
    }
}
