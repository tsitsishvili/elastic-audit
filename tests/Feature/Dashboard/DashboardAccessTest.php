<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

final class DashboardAccessTest extends TestCase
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

    public function test_metrics_dashboard_itself_is_allowed_when_gate_passes(): void
    {
        config()->set('elastic_audit_metrics.dashboard.middleware', ['web', Authenticate::class.':admin']);

        $this->assertTrue(app(DashboardAccess::class)->allows(request(), DashboardAccess::METRICS));
    }

    public function test_gate_is_evaluated_against_the_target_dashboards_path(): void
    {
        $paths = [];
        Dashboard::auth(function (Request $r) use (&$paths): bool {
            $paths[] = $r->path();

            return ! $r->is('logger/http-logs*');
        });
        $request = Request::create('/logger/metrics/traces/'.str_repeat('a', 32));

        $this->assertFalse(app(DashboardAccess::class)->allows($request, DashboardAccess::HTTP));
        $this->assertTrue(app(DashboardAccess::class)->allows($request, DashboardAccess::METRICS));
        $this->assertSame(['logger/http-logs', 'logger/metrics'], $paths);
        $this->assertSame('logger/metrics/traces/'.str_repeat('a', 32), $request->path());
    }

    private function allows(): bool
    {
        return app(DashboardAccess::class)->allows(request(), DashboardAccess::HTTP);
    }
}
