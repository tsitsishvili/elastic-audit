<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use GuzzleHttp\Client;
use Illuminate\Support\ServiceProvider;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Services\MetricsRecorder;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticAuditServiceProviderTest extends TestCase
{
    public function test_shared_index_prefix_derives_all_default_aliases_and_policy_name(): void
    {
        config([
            'log_elasticsearch.index_prefix'          => 'central_logs',
            'log_elasticsearch.lifecycle.policy_name' => null,
            'http_logs.index_alias'                   => null,
            'http_logs.index_alias_write'             => null,
            'activity_logs.index_alias'               => null,
            'activity_logs.index_alias_write'         => null,
            'elastic_audit_metrics.index_alias'       => null,
            'elastic_audit_metrics.index_alias_write' => null,
        ]);

        $provider = new ElasticsearchServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->assertSame('central_logs_http_logs', config('http_logs.index_alias'));
        $this->assertSame('central_logs_http_logs_write', config('http_logs.index_alias_write'));
        $this->assertSame('central_logs_activity_logs', config('activity_logs.index_alias'));
        $this->assertSame('central_logs_activity_logs_write', config('activity_logs.index_alias_write'));
        $this->assertSame('central_logs_metrics', config('elastic_audit_metrics.index_alias'));
        $this->assertSame('central_logs_metrics_write', config('elastic_audit_metrics.index_alias_write'));
        $this->assertSame('central_logs_elastic_audit_policy', config('log_elasticsearch.lifecycle.policy_name'));
    }

    public function test_explicit_aliases_and_policy_name_override_shared_prefix_defaults(): void
    {
        config([
            'log_elasticsearch.index_prefix'          => 'central_logs',
            'log_elasticsearch.lifecycle.policy_name' => 'custom_policy',
            'http_logs.index_alias'                   => 'custom_http',
            'http_logs.index_alias_write'             => 'custom_http_write',
            'activity_logs.index_alias'               => 'custom_activity',
            'activity_logs.index_alias_write'         => 'custom_activity_write',
            'elastic_audit_metrics.index_alias'       => 'custom_metrics',
            'elastic_audit_metrics.index_alias_write' => 'custom_metrics_write',
        ]);

        $provider = new ElasticsearchServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->assertSame('custom_http', config('http_logs.index_alias'));
        $this->assertSame('custom_http_write', config('http_logs.index_alias_write'));
        $this->assertSame('custom_activity', config('activity_logs.index_alias'));
        $this->assertSame('custom_activity_write', config('activity_logs.index_alias_write'));
        $this->assertSame('custom_metrics', config('elastic_audit_metrics.index_alias'));
        $this->assertSame('custom_metrics_write', config('elastic_audit_metrics.index_alias_write'));
        $this->assertSame('custom_policy', config('log_elasticsearch.lifecycle.policy_name'));
    }

    public function test_main_publish_tag_exposes_the_cores_metrics_config(): void
    {
        $paths = ServiceProvider::pathsToPublish(null, 'elastic-audit');

        $metricsSource = realpath(__DIR__.'/../../vendor/tsitsishvili/audit-core/config/elastic_audit_metrics.php');
        $sources       = array_map('realpath', array_keys($paths));

        $this->assertNotFalse($metricsSource);
        $this->assertContains($metricsSource, $sources);
        $this->assertSame(
            config_path('elastic_audit_metrics.php'),
            array_values($paths)[array_search($metricsSource, $sources, true)],
        );
    }

    /**
     * HTTP logs take plain strings, so neither package ships enums for the application to fill in.
     */
    public function test_no_publish_tag_writes_into_the_applications_code(): void
    {
        $targets = array_values(ServiceProvider::pathsToPublish(null, 'elastic-audit'));

        $this->assertContains(config_path('http_logs.php'), $targets);

        foreach ([ElasticAuditServiceProvider::class, ElasticsearchServiceProvider::class] as $provider) {
            foreach (ServiceProvider::pathsToPublish($provider) as $target) {
                $this->assertStringStartsNotWith(app_path(), $target);
            }
        }
    }

    public function test_feature_publish_tags_publish_only_their_files(): void
    {
        $expected = [
            'elastic-audit-elasticsearch' => [ElasticsearchServiceProvider::class, [config_path('log_elasticsearch.php')]],
            'elastic-audit-activity'      => [ElasticAuditServiceProvider::class, [config_path('activity_logs.php')]],
            'elastic-audit-http'          => [ElasticAuditServiceProvider::class, [config_path('http_logs.php')]],
            'elastic-audit-metrics'       => [ElasticAuditServiceProvider::class, [config_path('elastic_audit_metrics.php')]],
            'elastic-audit-mcp'           => [ElasticAuditServiceProvider::class, [config_path('elastic_audit_mcp.php')]],
        ];

        foreach ($expected as $tag => [$provider, $targets]) {
            $this->assertEqualsCanonicalizing($targets, array_values(ServiceProvider::pathsToPublish($provider, $tag)), $tag);
            // No other provider adds files to the tag.
            $this->assertEqualsCanonicalizing($targets, array_values(ServiceProvider::pathsToPublish(null, $tag)), $tag);
        }
    }

    public function test_views_publish_tag_is_published_by_core_alone(): void
    {
        $paths = ServiceProvider::pathsToPublish(null, 'elastic-audit-views');
        $root  = realpath(__DIR__.'/../..');

        $this->assertEqualsCanonicalizing(
            [realpath($root.'/vendor/tsitsishvili/audit-core/resources/views')],
            array_map('realpath', array_keys($paths)),
        );
        $this->assertSame([resource_path('views/vendor/elastic-audit')], array_values(array_unique($paths)));
    }

    public function test_registers_log_elasticsearch_client_as_singleton(): void
    {
        $a = $this->app->make(LogElasticsearchClientInterface::class);
        $b = $this->app->make(LogElasticsearchClientInterface::class);

        $this->assertSame($a, $b);
    }

    public function test_registers_log_indexer_as_singleton(): void
    {
        $a = $this->app->make(HttpLogIndexer::class);
        $b = $this->app->make(HttpLogIndexer::class);

        $this->assertSame($a, $b);
    }

    public function test_metrics_config_is_merged_and_recorder_is_a_singleton(): void
    {
        $this->assertFalse(config('elastic_audit_metrics.enabled'));
        $this->assertSame(
            $this->app->make(MetricsRecorder::class),
            $this->app->make(MetricsRecorder::class),
        );
    }

    public function test_log_elasticsearch_config_is_merged(): void
    {
        $this->assertNotNull(config('log_elasticsearch.hosts'));
    }

    public function test_elasticsearch_client_uses_basic_auth_when_credentials_configured(): void
    {
        // Set credentials before first resolution so the lazy singleton closure picks them up
        config([
            'log_elasticsearch.basicAuthentication.username' => 'elastic',
            'log_elasticsearch.basicAuthentication.password' => 'secret',
        ]);

        $client = $this->app->make(LogElasticsearchClientInterface::class);

        $this->assertInstanceOf(LogElasticsearchClientInterface::class, $client);
    }

    public function test_elasticsearch_client_applies_timeouts_tls_and_api_key_options(): void
    {
        config([
            'log_elasticsearch.api_key'         => 'encoded-key',
            'log_elasticsearch.timeout'         => '15',
            'log_elasticsearch.connect_timeout' => 2,
            'log_elasticsearch.ssl.verify'      => false,
            // Basic credentials are ignored once an API key is set; the client rejects both together.
            'log_elasticsearch.basicAuthentication.username' => 'elastic',
            'log_elasticsearch.basicAuthentication.password' => 'secret',
        ]);

        $client    = $this->app->make(LogElasticsearchClientInterface::class);
        $transport = (new \ReflectionProperty($client, 'client'))->getValue($client)->getTransport();
        $http      = $transport->getClient();

        $this->assertInstanceOf(Client::class, $http);
        $this->assertSame(15.0, $http->getConfig('timeout'));
        $this->assertSame(2.0, $http->getConfig('connect_timeout'));
        $this->assertFalse($http->getConfig('verify'));
        $this->assertSame('ApiKey encoded-key', $transport->getHeaders()['Authorization'] ?? null);
    }

    public function test_elasticsearch_scheme_defaults_to_https(): void
    {
        $key   = 'LOG_ELASTICSEARCH_SCHEME';
        $saved = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        try {
            $config = require __DIR__.'/../../config/log_elasticsearch.php';
        } finally {
            if ($saved[0] !== false) {
                putenv($key.'='.$saved[0]);
            }

            if ($saved[1] !== null) {
                $_ENV[$key] = $saved[1];
            }

            if ($saved[2] !== null) {
                $_SERVER[$key] = $saved[2];
            }
        }

        $this->assertSame('https', $config['hosts'][0]['scheme']);
    }

    public function test_client_treats_a_host_without_a_scheme_as_https(): void
    {
        config(['log_elasticsearch.hosts' => [['host' => 'es.internal', 'port' => 9200]]]);

        $client    = $this->app->make(LogElasticsearchClientInterface::class);
        $transport = (new \ReflectionProperty($client, 'client'))->getValue($client)->getTransport();

        $this->assertSame('https', $transport->getNodePool()->nextNode()->getUri()->getScheme());
    }
}
