<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthorizeDashboard;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class DashboardTest extends TestCase
{
    private FakeLogElasticsearchClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeLogElasticsearchClient;
        $this->app->instance(LogElasticsearchClientInterface::class, $this->fake);

        Dashboard::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);

        parent::tearDown();
    }

    public function test_overview_renders_when_authorized(): void
    {
        $this->fake->searchResponse = [
            'hits'         => ['total' => ['value' => 3]],
            'aggregations' => [
                'by_status_class' => ['buckets' => [['key' => '2xx', 'doc_count' => 3]]],
                'success'         => ['buckets' => [['key' => 1, 'key_as_string' => 'true', 'doc_count' => 3]]],
                'over_time'       => ['buckets' => []],
            ],
        ];

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('Overview')
            ->assertSee('Success rate');
    }

    public function test_dashboard_pages_refuse_framing_by_other_sites(): void
    {
        $this->get(route('http-logs.logs.index', [], false))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            // A package CSP would make host CSP middleware (e.g. spatie/laravel-csp) skip these pages.
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_dashboard_pages_keep_a_frame_policy_set_by_the_host(): void
    {
        $response = (new AuthorizeDashboard)->handle(
            Request::create('/'),
            fn () => response('ok')->header('X-Frame-Options', 'DENY'),
        );

        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    public function test_filter_selects_use_the_select_component_and_keep_their_native_control(): void
    {
        $this->get(route('http-logs.logs.index', [], false))
            ->assertOk()
            // Lists that come from data get a search box; fixed enumerations do not.
            ->assertSeeInOrder(['x-data="eaSelect(true)"', '<select x-ref="native" name="provider"'], false)
            ->assertSeeInOrder(['x-data="eaSelect(false)"', '<select x-ref="native" name="direction"'], false)
            // The inline handler stays on the native control, which the component drives.
            ->assertSee('<select x-ref="native" id="per-page" onchange="location.href=this.value"', false);
    }

    public function test_a_filter_value_outside_the_listed_options_stays_selected(): void
    {
        $this->get(route('http-logs.logs.index', ['provider' => 'ghost-provider'], false))
            ->assertOk()
            ->assertSee('<option value="ghost-provider" selected>ghost-provider</option>', false);
    }

    public function test_overview_uses_versioned_local_assets_without_cdn_dependencies(): void
    {
        $this->fake->searchResponse = [
            'hits'         => ['total' => ['value' => 1]],
            'aggregations' => [
                'by_status_class' => ['buckets' => [['key' => '2xx', 'doc_count' => 1]]],
                'success'         => ['buckets' => [['key' => 1, 'key_as_string' => 'true', 'doc_count' => 1]]],
                'over_time'       => ['buckets' => []],
            ],
        ];

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('href="/vendor/elastic-audit/styles-', false)
            ->assertSee('src="/vendor/elastic-audit/alpine-', false)
            ->assertSee('src="/vendor/elastic-audit/chart-', false)
            ->assertDontSee('http://localhost/vendor/elastic-audit/', false)
            ->assertDontSee('cdn.tailwindcss.com', false)
            ->assertDontSee('cdn.jsdelivr.net', false);
    }

    public function test_overview_forbidden_when_auth_denies(): void
    {
        Dashboard::auth(fn () => false);

        $this->get(route('http-logs.overview', [], false))->assertForbidden();
    }

    public function test_dashboard_hides_elasticsearch_exception_details_and_logs_them(): void
    {
        Log::spy();
        $this->fake->searchResolver = fn () => throw new \RuntimeException(
            'Failed to reach http://elastic.internal:9200/private-index',
        );

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('Failed to query the audit log store. Check the application log for details.')
            ->assertDontSee('elastic.internal')
            ->assertDontSee('private-index');

        Log::shouldHaveReceived('error')
            ->once()
            ->with(
                'Elastic Audit HTTP dashboard query failed',
                ['error' => 'Failed to reach http://elastic.internal:9200/private-index'],
            );
    }

    public function test_overview_applies_range_and_interval_to_metrics_query(): void
    {
        $this->fake->searchResponse = [
            'hits'         => ['total' => ['value' => 0]],
            'aggregations' => ['over_time' => ['buckets' => []]],
        ];

        $this->get(route('http-logs.overview', ['range' => '7d', 'interval' => '1d'], false))->assertOk();

        $body = $this->fake->lastSearch()['body'];

        $this->assertSame('1d', $body['aggs']['over_time']['date_histogram']['calendar_interval']);
        $this->assertArrayHasKey('time_zone', $body['aggs']['over_time']['date_histogram']);

        $hasRange = collect($body['query']['bool']['filter'])
            ->contains(fn ($clause) => isset($clause['range']['@timestamp']['gte'], $clause['range']['@timestamp']['lte']));

        $this->assertTrue($hasRange, 'Expected a @timestamp range clause derived from the selected window.');
    }

    public function test_overview_falls_back_to_defaults_for_unknown_range_and_interval(): void
    {
        $this->fake->searchResponse = [
            'hits'         => ['total' => ['value' => 0]],
            'aggregations' => ['over_time' => ['buckets' => []]],
        ];

        $this->get(route('http-logs.overview', ['range' => 'bogus', 'interval' => 'bogus'], false))->assertOk();

        $body = $this->fake->lastSearch()['body'];

        $this->assertSame('1h', $body['aggs']['over_time']['date_histogram']['calendar_interval']);
    }

    public function test_overview_custom_range_uses_explicit_from_and_to(): void
    {
        $this->fake->searchResponse = [
            'hits'         => ['total' => ['value' => 0]],
            'aggregations' => ['over_time' => ['buckets' => []]],
        ];

        $this->get(route('http-logs.overview', ['range' => 'custom', 'interval' => '1h', 'from' => '2026-01-01T00:00', 'to' => '2026-02-01T00:00'], false))->assertOk();

        $filter = $this->fake->lastSearch()['body']['query']['bool']['filter'];

        $this->assertContains(
            ['range' => ['@timestamp' => ['gte' => '2026-01-01T00:00', 'lte' => '2026-02-01T00:00', 'time_zone' => 'UTC']]],
            $filter,
        );
    }

    public function test_logs_index_renders_rows(): void
    {
        $this->fake->searchResponse = [
            'hits' => [
                'total' => ['value' => 1],
                'hits'  => [[
                    '_id'     => 'd1',
                    '_source' => [
                        'event_id'   => 'evt-1',
                        '@timestamp' => '2026-06-03T10:00:00Z',
                        'provider'   => 'delivery',
                        'event_type' => 'order_create',
                        'direction'  => 'outgoing',
                        'success'    => true,
                        'http'       => ['method' => 'POST', 'path' => '/orders', 'status_code' => 200, 'status_class' => '2xx', 'latency_ms' => 120],
                        'entity'     => ['type' => 'order', 'id' => '42'],
                    ],
                ]],
            ],
        ];

        $this->get(route('http-logs.logs.index', [], false))
            ->assertOk()
            ->assertSee('delivery')
            ->assertSee('/orders');
    }

    public function test_logs_index_stops_paging_at_the_elasticsearch_result_window(): void
    {
        $this->fake->searchResponse = ['hits' => ['total' => ['value' => 1000000], 'hits' => []]];

        $this->get(route('http-logs.logs.index', ['page' => 5000], false))
            ->assertOk()
            ->assertSee('Page 400 of 400')
            ->assertDontSee('of 40000');
    }

    public function test_array_valued_query_parameters_are_rejected_not_a_server_error(): void
    {
        $this->get(route('http-logs.overview', ['range' => ['x']], false))->assertStatus(400);
        $this->get(route('http-logs.logs.index', ['sort' => ['x']], false))->assertStatus(400);
        $this->get(route('http-logs.logs.index', ['provider' => ['x']], false))->assertOk();
    }

    public function test_back_link_ignores_an_off_site_referer(): void
    {
        $this->fake->searchResponse = ['hits' => ['hits' => [['_id' => 'd1', '_source' => ['event_id' => 'evt-1']]]]];

        $this->get(route('http-logs.logs.show', ['eventId' => 'evt-1'], false), ['Referer' => 'https://evil.example/phish'])
            ->assertOk()
            ->assertDontSee('evil.example');
    }

    public function test_logs_index_sorts_by_requested_column(): void
    {
        $this->get(route('http-logs.logs.index', ['sort' => 'provider', 'dir' => 'asc'], false))
            ->assertOk()
            ->assertSee('aria-sort="ascending"', false);

        $search = collect($this->fake->searchCalls)->first(fn (array $s) => isset($s['body']['sort']));

        $this->assertSame(['order' => 'asc', 'unmapped_type' => 'keyword'], $search['body']['sort'][0]['provider']);
    }

    public function test_logs_show_renders_found_log(): void
    {
        $this->fake->searchResponse = [
            'hits' => ['hits' => [[
                '_id'     => 'd1',
                '_source' => [
                    'event_id'   => 'evt-1',
                    '@timestamp' => '2026-06-03T10:00:00Z',
                    'provider'   => 'payment',
                    'event_type' => 'payment_callback',
                    'direction'  => 'incoming',
                    'success'    => true,
                    'http'       => ['method' => 'POST', 'host' => 'pay.example', 'path' => '/cb', 'status_code' => 200, 'status_class' => '2xx', 'latency_ms' => 5],
                    'entity'     => ['type' => 'payment', 'id' => '7'],
                    'request'    => ['headers' => ['x' => 'y'], 'body_preview' => '{"a":1}', 'body_hash' => 'h', 'body_truncated' => false],
                    'response'   => ['headers' => [], 'body_preview' => '', 'body_hash' => null, 'body_truncated' => false],
                ],
            ]]],
        ];

        $this->get(route('http-logs.logs.show', 'evt-1', false))
            ->assertOk()
            ->assertSee('payment_callback')
            ->assertSee('pay.example');
    }

    public function test_logs_show_returns_404_when_missing(): void
    {
        $this->fake->searchResponse = ['hits' => ['hits' => []]];

        $this->get(route('http-logs.logs.show', 'missing', false))->assertNotFound();
    }

    public function test_header_links_to_activity_dashboard_when_enabled(): void
    {
        $this->fake->searchResponse = [
            'hits'         => ['total' => ['value' => 0]],
            'aggregations' => ['over_time' => ['buckets' => []]],
        ];

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('Activity Logs')
            ->assertSee(route('activity-logs.overview', [], false), false);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // The shared header links to the activity dashboard, so its routes must be registered.
        $app['config']->set('activity_logs.dashboard.enabled', true);
    }
}
