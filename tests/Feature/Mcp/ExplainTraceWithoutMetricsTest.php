<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\ExplainTraceTool;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SearchHttpLogsTool;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ExplainTraceWithoutMetricsTest extends TestCase
{
    private InMemoryHttpLogStore $http;

    private InMemoryActivityLogStore $activity;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['elastic_audit_metrics.enabled' => false]);

        $this->http     = new InMemoryHttpLogStore;
        $this->activity = new InMemoryActivityLogStore;
        $stores         = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $this->http);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => $this->activity);
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        ElasticAuditMcp::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_explain_trace_without_metrics_returns_audit_rows(): void
    {
        $this->assertFalse($this->app->bound(TraceSpanSource::class));

        $traceId = str_repeat('a', 32);
        $this->http->write(LogDataFactory::http(['eventId' => 'h1', 'traceId' => $traceId]));
        $this->activity->write(LogDataFactory::activity(['eventId' => 'e1', 'traceId' => $traceId]));

        $this->callTool(ExplainTraceTool::class, ['id' => $traceId])
            ->assertOk()
            ->assertStructuredContentPaths(['found' => true, 'trace_id' => $traceId, 'failed' => [], 'truncated' => []])
            ->assertSee('h1')
            ->assertSee('e1');
    }

    public function test_search_tools_read_the_configured_store(): void
    {
        $this->http->write(LogDataFactory::http(['eventId' => 'h9', 'requestId' => 'req-xyz']));

        $this->callTool(SearchHttpLogsTool::class, ['request_id' => 'req-xyz'])
            ->assertOk()
            ->assertStructuredContentPaths(['total' => 1, 'results.0.event_id' => 'h9']);
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    private function callTool(string $tool, array $arguments)
    {
        return ElasticAuditServer::actingAs((new User)->forceFill(['id' => 7]))->tool($tool, $arguments);
    }
}
