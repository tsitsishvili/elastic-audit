<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tsitsishvili\ElasticAudit\Console\CreateActivityLogIndexCommand;
use Tsitsishvili\ElasticAudit\Console\CreateHttpLogIndexCommand;
use Tsitsishvili\ElasticAudit\Console\CreateLogLifecyclePolicyCommand;
use Tsitsishvili\ElasticAudit\Console\CreateMetricsIndexCommand;
use Tsitsishvili\ElasticAudit\Console\CreateProfilesIndexCommand;
use Tsitsishvili\ElasticAudit\Console\PruneMetricsCommand;
use Tsitsishvili\ElasticAudit\Console\PruneProfilesCommand;
use Tsitsishvili\ElasticAudit\Console\RolloverActivityLogIndexCommand;
use Tsitsishvili\ElasticAudit\Console\RolloverHttpLogIndexCommand;
use Tsitsishvili\ElasticAudit\Console\RolloverMetricsIndexCommand;
use Tsitsishvili\ElasticAudit\Console\RolloverProfilesIndexCommand;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthorizeDashboard;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Services\MetricsIndexer;
use Tsitsishvili\ElasticAudit\Services\ProfileIndexer;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\DashboardPrefix;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;

/**
 * The Elasticsearch driver: the client, the Elasticsearch stores for HTTP and activity logs, index management, and
 * the whole metrics and profiles subsystem with its Performance dashboard.
 */
class ElasticsearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../../config/log_elasticsearch.php', 'log_elasticsearch');
        $this->configureIndexNames();

        $this->app->singleton(LogElasticsearchClientInterface::class, function (Application $app) {
            $config = $app['config']['log_elasticsearch'];

            $hosts = array_map(function (array $host): string {
                $scheme  = $host['scheme'] ?? 'https';
                $address = $host['host'] ?? 'localhost';
                $port    = $host['port'] ?? 9200;

                return "{$scheme}://{$address}:{$port}";
            }, $config['hosts']);

            $builder = ClientBuilder::create()->setHosts($hosts);

            $apiKey   = (string) ($config['api_key'] ?? '');
            $username = $config['basicAuthentication']['username'] ?? '';
            $password = $config['basicAuthentication']['password'] ?? '';

            if ($apiKey !== '') {
                $builder->setApiKey($apiKey);
            } elseif ($username !== '' && $password !== '') {
                $builder->setBasicAuthentication($username, $password);
            }

            $verify   = filter_var($config['ssl']['verify'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
            $caBundle = (string) ($config['ssl']['ca_bundle'] ?? '');
            $timeouts = array_map('floatval', array_filter([
                'connect_timeout' => $config['connect_timeout'] ?? null,
                'timeout'         => $config['timeout'] ?? null,
            ], static fn (mixed $seconds): bool => is_numeric($seconds) && $seconds > 0));

            if (! $verify) {
                $builder->setSSLVerification(false);
            }

            if ($caBundle !== '') {
                $builder->setCABundle($caBundle);
            }

            if ($timeouts !== [] || ! $verify || $caBundle !== '') {
                // The builder applies these only to an HTTP client it knows, and which one it
                // discovers depends on the host application. Guzzle is this package's own dependency.
                $builder->setHttpClient(new GuzzleClient)->setHttpClientOptions($timeouts);
            }

            return new LogElasticsearchClient($builder->build());
        });

        $this->app->singleton(HttpLogIndexer::class, function (Application $app) {
            return new HttpLogIndexer(
                client: $app->make(LogElasticsearchClientInterface::class),
                writeAlias: $app['config']['http_logs']['index_alias_write'],
            );
        });

        $this->app->singleton(HttpLogDashboardQuery::class, function (Application $app) {
            return new HttpLogDashboardQuery(
                client: $app->make(LogElasticsearchClientInterface::class),
                readAlias: $app['config']['http_logs']['index_alias'],
            );
        });

        $this->app->singleton(ActivityLogIndexer::class, function (Application $app) {
            return new ActivityLogIndexer(
                client: $app->make(LogElasticsearchClientInterface::class),
                writeAlias: $app['config']['activity_logs']['index_alias_write'],
            );
        });

        $this->app->singleton(ActivityDashboardQuery::class, function (Application $app) {
            return new ActivityDashboardQuery(
                client: $app->make(LogElasticsearchClientInterface::class),
                readAlias: $app['config']['activity_logs']['index_alias'],
            );
        });

        $this->app->singleton(MetricsIndexer::class, function (Application $app) {
            return new MetricsIndexer(
                client: $app->make(LogElasticsearchClientInterface::class),
                writeAlias: $app['config']['elastic_audit_metrics']['index_alias_write'],
            );
        });

        $this->app->singleton(ProfileIndexer::class, function (Application $app) {
            return new ProfileIndexer(
                client: $app->make(LogElasticsearchClientInterface::class),
                writeAlias: $app['config']['elastic_audit_metrics']['profiles']['index_alias_write'],
            );
        });

        $this->app->singleton(MetricsDashboardQuery::class, function (Application $app) {
            return new MetricsDashboardQuery(
                client: $app->make(LogElasticsearchClientInterface::class),
                metricsAlias: $app['config']['elastic_audit_metrics']['index_alias'],
                profilesAlias: $app['config']['elastic_audit_metrics']['profiles']['index_alias'],
            );
        });

        $this->registerStores();

        // Only the trace span source is the driver's: the recorder, normalizers and profiler are core's.
        if ((bool) $this->app['config']->get('elastic_audit_metrics.enabled', false)) {
            $this->app->bind(TraceSpanSource::class, MetricsTraceSpanSource::class);
        }

        $this->app->tag([ElasticsearchHealthCheck::class], 'elastic-audit.health-checks');
        $this->app->tag([ElasticsearchInstaller::class], 'elastic-audit.installers');
    }

    public function boot(): void
    {
        $this->configureMetricsIndexNames();
        $this->registerMetricsDashboardRoutes();

        if ($this->app->runningInConsole()) {
            $featurePublishes = [
                'elastic-audit-elasticsearch' => [__DIR__.'/../../../config/log_elasticsearch.php' => config_path('log_elasticsearch.php')],
            ];

            foreach ($featurePublishes as $tag => $paths) {
                $this->publishes($paths, $tag);
                $this->publishes($paths, 'elastic-audit');
            }
        }

        $this->commands([
            CreateHttpLogIndexCommand::class,
            CreateActivityLogIndexCommand::class,
            CreateLogLifecyclePolicyCommand::class,
            RolloverHttpLogIndexCommand::class,
            RolloverActivityLogIndexCommand::class,
            CreateMetricsIndexCommand::class,
            PruneMetricsCommand::class,
            RolloverMetricsIndexCommand::class,
            CreateProfilesIndexCommand::class,
            PruneProfilesCommand::class,
            RolloverProfilesIndexCommand::class,
        ]);
    }

    /**
     * Adds the elasticsearch driver to the core's store registry. callAfterResolving covers both orders: a registry
     * resolved later gets the driver on its first resolution, one already resolved gets it now.
     */
    private function registerStores(): void
    {
        $this->callAfterResolving(AuditStores::class, function (AuditStores $stores): void {
            $stores->extend(AuditStores::HTTP, 'elasticsearch', fn (Container $app) => new ElasticsearchHttpLogStore(
                $app->make(HttpLogIndexer::class),
                $app->make(HttpLogDashboardQuery::class),
                new ElasticsearchRetentionPruner($app->make(LogElasticsearchClientInterface::class)),
                $app['config']['http_logs']['index_alias'],
            ));
            $stores->extend(AuditStores::ACTIVITY, 'elasticsearch', fn (Container $app) => new ElasticsearchActivityLogStore(
                $app->make(ActivityLogIndexer::class),
                $app->make(ActivityDashboardQuery::class),
                new ElasticsearchRetentionPruner($app->make(LogElasticsearchClientInterface::class)),
                $app['config']['activity_logs']['index_alias'],
            ));
            $stores->extend(AuditStores::METRICS, 'elasticsearch', fn (Container $app) => new ElasticsearchMetricsStore(
                $app->make(MetricsIndexer::class),
                $app->make(MetricsDashboardQuery::class),
                new ElasticsearchRetentionPruner($app->make(LogElasticsearchClientInterface::class)),
                $app['config']['elastic_audit_metrics']['index_alias'],
            ));
            $stores->extend(AuditStores::PROFILES, 'elasticsearch', fn (Container $app) => new ElasticsearchProfileStore(
                $app->make(ProfileIndexer::class),
                $app->make(MetricsDashboardQuery::class),
                new ElasticsearchRetentionPruner($app->make(LogElasticsearchClientInterface::class)),
                $app['config']['elastic_audit_metrics']['profiles']['index_alias'],
            ));
        });
    }

    private function configureIndexNames(): void
    {
        $config = $this->app->make('config');
        $prefix = (string) $config->get('log_elasticsearch.index_prefix', 'app_logs');

        $derived = [
            'http_logs.index_alias'                   => "{$prefix}_http_logs",
            'http_logs.index_alias_write'             => "{$prefix}_http_logs_write",
            'activity_logs.index_alias'               => "{$prefix}_activity_logs",
            'activity_logs.index_alias_write'         => "{$prefix}_activity_logs_write",
            'log_elasticsearch.lifecycle.policy_name' => "{$prefix}_elastic_audit_policy",
        ];

        $this->setWhenNull($derived);
    }

    /**
     * The metrics index names are derived in boot(), after core has merged elastic_audit_metrics in register():
     * mergeConfigFrom() merges one level deep, so writing profiles.index_alias first would lose the profiles block.
     */
    private function configureMetricsIndexNames(): void
    {
        $prefix = (string) $this->app->make('config')->get('log_elasticsearch.index_prefix', 'app_logs');

        $this->setWhenNull([
            'elastic_audit_metrics.index_alias'                => "{$prefix}_metrics",
            'elastic_audit_metrics.index_alias_write'          => "{$prefix}_metrics_write",
            'elastic_audit_metrics.profiles.index_alias'       => "{$prefix}_profiles",
            'elastic_audit_metrics.profiles.index_alias_write' => "{$prefix}_profiles_write",
        ]);
    }

    /** @param array<string, string> $derived */
    private function setWhenNull(array $derived): void
    {
        $config = $this->app->make('config');

        foreach ($derived as $key => $value) {
            if ($config->get($key) === null) {
                $config->set($key, $value);
            }
        }
    }

    private function registerMetricsDashboardRoutes(): void
    {
        $dashboard = $this->app['config']['elastic_audit_metrics']['dashboard'] ?? [];

        if (! (bool) ($dashboard['enabled'] ?? false)) {
            return;
        }

        Route::group([
            'prefix'     => DashboardPrefix::resolve($dashboard, 'metrics'),
            'middleware' => array_merge((array) ($dashboard['middleware'] ?? ['web']), [AuthorizeDashboard::class]),
            'as'         => 'elastic-audit-metrics.',
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../../../routes/metrics_dashboard.php');
        });
    }
}
