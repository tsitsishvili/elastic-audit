<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration\Concerns;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Services\MetricsIndexer;
use Tsitsishvili\ElasticAudit\Services\ProfileIndexer;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchIndexTemplate;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * Gives a subsystem its own uniquely named index on the cluster at ELASTICSEARCH_URL, created by the package's
 * create-index command (real mapping and template), and deletes the index and template afterwards. Skips the test
 * unless ELASTICSEARCH_INTEGRATION=1.
 *
 * @mixin TestCase
 */
trait UsesElasticsearchContractIndex
{
    private ?Client $elasticsearch = null;

    private string $readAlias = '';

    /**
     * @param  string  $subsystem  The config key: http_logs, activity_logs, elastic_audit_metrics or elastic_audit_metrics.profiles.
     */
    private function setUpElasticsearchIndex(string $subsystem, string $createIndexCommand): void
    {
        if (getenv('ELASTICSEARCH_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set ELASTICSEARCH_INTEGRATION=1 to run against a real Elasticsearch cluster.');
        }

        $url = parse_url((string) (getenv('ELASTICSEARCH_URL') ?: 'http://127.0.0.1:9200'));

        if (! is_array($url) || ! isset($url['host'])) {
            $this->fail('ELASTICSEARCH_URL must be a valid URL.');
        }

        $host = [
            'host'   => $url['host'],
            'port'   => $url['port'] ?? 9200,
            'scheme' => $url['scheme'] ?? 'http',
        ];

        $this->readAlias = 'elastic_audit_contract_'.strtolower((string) Str::ulid()).'_'.str_replace('.', '_', $subsystem);

        // A nested key (the profiles) has no store switch of its own, and its `driver` is the profiler extension.
        $switch = str_contains($subsystem, '.') ? [] : [
            "{$subsystem}.enabled" => true,
            "{$subsystem}.driver"  => 'elasticsearch',
        ];

        config([
            ...$switch,
            "{$subsystem}.index_alias"              => $this->readAlias,
            "{$subsystem}.index_alias_write"        => "{$this->readAlias}_write",
            'log_elasticsearch.hosts'               => [$host],
            'log_elasticsearch.api_key'             => '',
            'log_elasticsearch.basicAuthentication' => [
                'username' => $url['user'] ?? '',
                'password' => $url['pass'] ?? '',
            ],
            'log_elasticsearch.replicas'          => 0,
            'log_elasticsearch.lifecycle.enabled' => false,
        ]);

        foreach ([
            LogElasticsearchClientInterface::class,
            HttpLogIndexer::class,
            HttpLogDashboardQuery::class,
            ActivityLogIndexer::class,
            ActivityDashboardQuery::class,
            MetricsIndexer::class,
            ProfileIndexer::class,
            MetricsDashboardQuery::class,
        ] as $abstract) {
            $this->app->forgetInstance($abstract);
        }

        $builder = ClientBuilder::create()->setHosts(["{$host['scheme']}://{$host['host']}:{$host['port']}"]);

        if (isset($url['user'], $url['pass'])) {
            $builder->setBasicAuthentication($url['user'], $url['pass']);
        }

        $this->elasticsearch = $builder->build();

        $this->assertSame(0, Artisan::call($createIndexCommand), Artisan::output());
    }

    private function refreshElasticsearchIndex(): void
    {
        $this->elasticsearch?->indices()->refresh(['index' => $this->readAlias]);
    }

    private function tearDownElasticsearchIndex(): void
    {
        if ($this->elasticsearch === null) {
            return;
        }

        $indices = array_keys($this->elasticsearch->indices()->get(['index' => "{$this->readAlias}-*"])->asArray());

        if ($indices !== []) {
            $this->elasticsearch->indices()->delete(['index' => implode(',', $indices)]);
        }

        $template = ['name' => ElasticsearchIndexTemplate::name($this->readAlias)];

        if ($this->elasticsearch->indices()->existsIndexTemplate($template)->asBool()) {
            $this->elasticsearch->indices()->deleteIndexTemplate($template);
        }

        $this->elasticsearch = null;
    }
}
