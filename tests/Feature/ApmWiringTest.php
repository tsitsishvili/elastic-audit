<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Http\Middleware\ApplicationMetricsMiddleware;
use Tsitsishvili\ElasticAudit\Services\MetricsStoreTraceSpanSource;
use Tsitsishvili\ElasticAudit\Support\Apm;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/** Core registered before the Elasticsearch provider, with metrics enabled before boot. */
class ApmWiringTest extends TestCase
{
    public function test_the_elasticsearch_store_makes_apm_available_and_wires_core(): void
    {
        $this->assertTrue(Apm::available());
        $this->assertInstanceOf(MetricsStoreTraceSpanSource::class, $this->app->make(TraceSpanSource::class));
        $this->assertContains(ApplicationMetricsMiddleware::class, $this->app->make(Kernel::class)->getGlobalMiddleware());
        $this->assertTrue(Route::has('elastic-audit-metrics.overview'));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('elastic_audit_metrics.enabled', true);
    }
}
