<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Http\Middleware\ApplicationMetricsMiddleware;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Services\MetricsStoreTraceSpanSource;
use Tsitsishvili\ElasticAudit\Support\Apm;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/** The Elasticsearch provider registered before the core one, as a different discovery order would. */
class ElasticsearchProviderFirstTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->app['files']->delete($this->app->getCachedConfigPath());

        parent::tearDown();
    }

    public function test_stores_and_derived_index_names_do_not_depend_on_provider_order(): void
    {
        $this->assertInstanceOf(ElasticsearchHttpLogStore::class, $this->app->make(HttpLogStore::class));
        $this->assertInstanceOf(ElasticsearchActivityLogStore::class, $this->app->make(ActivityLogStore::class));
        $this->assertSame('test_app_http_logs', config('http_logs.index_alias'));
        $this->assertSame('test_app_activity_logs_write', config('activity_logs.index_alias_write'));
        $this->assertNotNull(config('http_logs.enabled'));
    }

    public function test_metrics_profile_defaults_survive_the_elasticsearch_provider_registering_first(): void
    {
        $this->assertTrue(config('elastic_audit_metrics.profiles.enabled'));
        $this->assertSame('auto', config('elastic_audit_metrics.profiles.driver'));
        $this->assertSame(0.01, config('elastic_audit_metrics.profiles.sample_rate'));
        $this->assertSame('test_app_profiles', config('elastic_audit_metrics.profiles.index_alias'));
        $this->assertSame('elasticsearch', config('elastic_audit_metrics.driver'));
    }

    public function test_config_cache_keeps_the_derived_metrics_index_names(): void
    {
        $this->artisan('config:cache')->assertExitCode(0);
        $this->refreshApplication();

        $this->assertTrue($this->app->configurationIsCached());

        // config:cache loads the files without booting providers, so the cache file holds no derived
        // names: they are null there and the booting provider fills them in on every request.
        $cached = require $this->app->getCachedConfigPath();
        $this->assertNull($cached['elastic_audit_metrics']['index_alias_write']);
        $this->assertNull($cached['elastic_audit_metrics']['profiles']['index_alias_write']);

        $prefix = config('log_elasticsearch.index_prefix', 'app_logs');

        $this->assertSame("{$prefix}_metrics_write", config('elastic_audit_metrics.index_alias_write'));
        $this->assertSame("{$prefix}_profiles_write", config('elastic_audit_metrics.profiles.index_alias_write'));
        $this->assertTrue(config('elastic_audit_metrics.profiles.enabled'));
    }

    public function test_the_metrics_store_is_registered_before_core_decides_apm_availability(): void
    {
        $this->assertTrue(Apm::available());
        $this->assertInstanceOf(MetricsStoreTraceSpanSource::class, $this->app->make(TraceSpanSource::class));
        $this->assertContains(ApplicationMetricsMiddleware::class, $this->app->make(Kernel::class)->getGlobalMiddleware());
        $this->assertTrue(Route::has('elastic-audit-metrics.overview'));
    }

    /** Testbench does not read the cache file itself, so a cache written by config:cache is loaded here, as Laravel would. */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('elastic_audit_metrics.enabled', true);

        if (is_file($cached = $app->getCachedConfigPath())) {
            $app['config']->set(require $cached);
        }
    }

    protected function getPackageProviders($app): array
    {
        return [ElasticsearchServiceProvider::class, ElasticAuditServiceProvider::class];
    }
}
