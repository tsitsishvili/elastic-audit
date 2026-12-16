<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class HttpLogDashboardStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Dashboard::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);

        parent::tearDown();
    }

    public function test_overview_renders_from_any_store(): void
    {
        $fake           = new InMemoryHttpLogStore;
        $fake->overview = new HttpLogOverview(
            total: 10,
            statusClasses: ['2xx' => 7, '5xx' => 3],
            successCount: 7,
            timeoutCount: 2,
            directions: ['outgoing' => 8, 'incoming' => 2],
            latencyAvgMs: 120.5,
            latencyP95Ms: 300.0,
            providers: [['provider' => 'stripe', 'count' => 6, 'latency_avg_ms' => 100.0]],
            buckets: [new HttpLogOverviewBucket('2026-12-16T10:00:00.000+04:00', 10, ['2xx' => 7, '5xx' => 3], 120.5, null)],
        );
        $this->useStore($fake);

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('70%')
            ->assertSee('stripe')
            ->assertSee('2026-12-16T10:00:00.000+04:00', false);
    }

    public function test_overview_shows_the_neutral_error(): void
    {
        $store = $this->createStub(HttpLogStore::class);
        $store->method('overview')->willThrowException(new \RuntimeException('boom at elastic.internal'));
        $this->useStore($store);

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('Failed to query the audit log store. Check the application log for details.')
            ->assertDontSee('elastic.internal');
    }

    private function useStore(HttpLogStore $store): void
    {
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $store);
        config(['http_logs.driver' => 'memory']);
    }
}
