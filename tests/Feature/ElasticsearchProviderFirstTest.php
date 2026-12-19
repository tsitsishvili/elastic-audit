<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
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

        $prefix = config('log_elasticsearch.index_prefix', 'app_logs');

        $this->assertSame("{$prefix}_metrics_write", config('elastic_audit_metrics.index_alias_write'));
        $this->assertSame("{$prefix}_profiles_write", config('elastic_audit_metrics.profiles.index_alias_write'));
        $this->assertTrue(config('elastic_audit_metrics.profiles.enabled'));
    }

    /** Testbench does not read the cache file itself, so a cache written by config:cache is loaded here, as Laravel would. */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        if (is_file($cached = $app->getCachedConfigPath())) {
            $app['config']->set(require $cached);
        }
    }

    protected function getPackageProviders($app): array
    {
        return [ElasticsearchServiceProvider::class, ElasticAuditServiceProvider::class];
    }
}
