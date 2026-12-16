<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\ExplainTraceTool;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\MetricsTraceSpanSource;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ExplainTraceToolTest extends TestCase
{
    private FakeLogElasticsearchClient $client;

    private string $tid;

    /** @var array<string, list<array<string, mixed>>> */
    private array $docs = ['http' => [], 'activity' => [], 'metrics' => []];

    /** @var array<string, int> */
    private array $totals = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['http_logs.enabled' => true, 'elastic_audit_metrics.enabled' => true]);
        // The span source is bound when the provider registers; this test enables metrics afterwards.
        $this->app->bind(TraceSpanSource::class, MetricsTraceSpanSource::class);
        $this->tid                    = str_repeat('a', 32);
        $this->client                 = new FakeLogElasticsearchClient;
        $this->client->searchResolver = function (array $params): array {
            $source = match ($params['index']) {
                config('http_logs.index_alias')             => 'http',
                config('activity_logs.index_alias')         => 'activity',
                config('elastic_audit_metrics.index_alias') => 'metrics',
            };
            $json = json_encode($params['body']);
            $hits = match (true) {
                str_contains($json, 'event_id')   => [],
                str_contains($json, 'request_id') => array_filter($this->docs[$source], fn (array $d): bool => str_contains($json, '"'.($d['request_id'] ?? '~').'"')),
                default                           => $this->docs[$source],
            };
            $hits = array_values($hits);

            return ['hits' => [
                'total' => ['value' => $this->totals[$source] ?? count($hits)],
                'hits'  => array_map(fn (array $d): array => ['_id' => 'x', '_source' => $d], $hits),
            ]];
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $this->client);
        ElasticAuditMcp::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_traceparent_resolves_to_trace(): void
    {
        $this->docs['activity'] = [$this->activity('e1')];

        $this->explain('00-'.strtoupper($this->tid).'-'.str_repeat('b', 16).'-01')
            ->assertOk()
            ->assertStructuredContentPaths(['found' => true, 'trace_id' => $this->tid, 'rows.0.event_id' => 'e1']);
    }

    public function test_request_id_resolves_through_matches(): void
    {
        $this->docs['http'] = [['event_id' => 'h1', '@timestamp' => '2026-01-01T00:00:00Z', 'request_id' => 'req-1', 'trace' => ['id' => $this->tid]]];

        $this->explain('req-1')
            ->assertOk()
            ->assertStructuredContentPaths(['found' => true, 'trace_id' => $this->tid, 'rows.0.kind' => 'http', 'rows.0.event_id' => 'h1']);
    }

    public function test_disallowed_sources_are_hidden_not_queried(): void
    {
        ElasticAuditMcp::auth(fn ($request, $source) => $source === 'activity');
        $this->docs['activity'] = [$this->activity('e1')];

        $this->explain($this->tid)
            ->assertOk()
            ->assertStructuredContentPaths(['hidden' => ['http', 'metrics']]);

        $this->assertCount(1, $this->client->searchCalls);
        $this->assertSame(config('activity_logs.index_alias'), $this->client->searchCalls[0]['index']);
    }

    public function test_spans_capped_at_200_and_reported(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->docs['metrics'][] = ['kind' => 'span', 'type' => 'db', 'name' => "s$i", '@timestamp' => '2026-01-01T00:00:00Z', 'trace' => ['id' => $this->tid]];
        }

        $this->explain($this->tid)->assertOk()
            ->assertStructuredContentPaths(['truncated.metrics' => 300, 'rows.199.kind' => 'span'])
            ->assertStructuredContentMissingPaths(['rows.200']);
    }

    public function test_one_failing_source_on_the_request_id_path_is_listed(): void
    {
        $this->docs['activity']       = [$this->activity('e1') + ['request_id' => 'req-1']];
        $resolver                     = $this->client->searchResolver;
        $this->client->searchResolver = fn (array $p): array => $p['index'] === config('http_logs.index_alias')
            ? throw new \RuntimeException('boom')
            : $resolver($p);

        $this->explain('req-1')->assertOk()->assertStructuredContentPaths(['found' => true]);

        $this->explain('req-9')->assertOk()->assertStructuredContentPaths(['found' => false, 'incomplete' => true, 'failed' => ['http']]);
    }

    public function test_every_source_failing_is_a_generic_error_and_audited_as_failed(): void
    {
        $this->client->searchResolver = fn () => throw new \RuntimeException('secret boom');

        $this->explain('req-1')->assertHasErrors(['Elastic Audit could not read its log store. Try again later.'])->assertDontSee('secret boom');
        $this->explain($this->tid)->assertHasErrors(['Elastic Audit could not read its log store. Try again later.']);

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->success === false);
    }

    public function test_audit_rows_capped_at_50_and_reported(): void
    {
        $this->docs['activity']   = [$this->activity('e1')];
        $this->totals['activity'] = 120;

        $this->explain($this->tid)->assertOk()->assertStructuredContentPaths(['truncated.activity' => 120]);

        $this->assertSame(50, $this->searchBody('activity')['size']);
    }

    public function test_valid_trace_id_without_records_is_not_found(): void
    {
        $this->explain($this->tid)->assertOk()->assertStructuredContentPaths(['found' => false, 'rows' => []]);
    }

    public function test_garbage_ids_never_crash(): void
    {
        foreach (['', str_repeat('x', 10000)] as $id) {
            $this->explain($id)->assertHasErrors();
        }
        $this->assertSame([], $this->client->searchCalls);

        $this->explain(str_repeat('z', 32))->assertOk()->assertStructuredContentPaths(['found' => false, 'trace_id' => null]);
    }

    public function test_mcp_audit_records_are_not_returned(): void
    {
        $this->docs['activity'] = [$this->activity('e1', 'elastic_audit.mcp.tool_called')];
        $this->explain($this->tid);
        $this->assertStringContainsString('elastic_audit.mcp.', json_encode($this->searchBody('activity')));

        $this->docs['activity'] = [$this->activity('e2', 'elastic_audit.mcp.tool_called') + ['request_id' => 'req-9']];
        $this->explain('req-9')->assertOk()->assertStructuredContentPaths(['found' => false])->assertDontSee('e2');
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    private function explain(string $id)
    {
        return ElasticAuditServer::actingAs($this->user())->tool(ExplainTraceTool::class, ['id' => $id]);
    }

    /** @return array<string, mixed> body of the last search against a source's alias */
    private function searchBody(string $source): array
    {
        $alias = config($source === 'http' ? 'http_logs.index_alias' : 'activity_logs.index_alias');
        $calls = array_values(array_filter($this->client->searchCalls, fn (array $c): bool => $c['index'] === $alias));

        return $calls[array_key_last($calls)]['body'];
    }

    private function activity(string $id, string $action = 'order.updated'): array
    {
        return ['event_id' => $id, '@timestamp' => '2026-01-01T00:00:00Z', 'action' => $action, 'trace' => ['id' => $this->tid]];
    }

    private function user(): User
    {
        return (new User)->forceFill(['id' => 7]);
    }
}
