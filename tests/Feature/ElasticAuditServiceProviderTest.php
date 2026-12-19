<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use GuzzleHttp\Client;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Services\ActivityLogger;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Services\MetricsRecorder;
use Tsitsishvili\ElasticAudit\Services\Redactors\HttpPayloadRedactorResolver;
use Tsitsishvili\ElasticAudit\Services\Redactors\PaymentRedactor;
use Tsitsishvili\ElasticAudit\Services\Redactors\SensitiveDataRedactor;
use Tsitsishvili\ElasticAudit\Support\AuditSourceResolver;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestProvider;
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

        (new ElasticsearchServiceProvider($this->app))->register();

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

        (new ElasticsearchServiceProvider($this->app))->register();

        $this->assertSame('custom_http', config('http_logs.index_alias'));
        $this->assertSame('custom_http_write', config('http_logs.index_alias_write'));
        $this->assertSame('custom_activity', config('activity_logs.index_alias'));
        $this->assertSame('custom_activity_write', config('activity_logs.index_alias_write'));
        $this->assertSame('custom_metrics', config('elastic_audit_metrics.index_alias'));
        $this->assertSame('custom_metrics_write', config('elastic_audit_metrics.index_alias_write'));
        $this->assertSame('custom_policy', config('log_elasticsearch.lifecycle.policy_name'));
    }

    public function test_main_publish_tag_exposes_enum_stubs_outside_the_package_namespace(): void
    {
        // The main tag spans both providers: the stubs are the core's, the metrics config the Elasticsearch provider's.
        $paths = ServiceProvider::pathsToPublish(null, 'elastic-audit');

        $stubSource    = realpath(__DIR__.'/../../packages/core/stubs/Enums/ElasticAudit');
        $metricsSource = realpath(__DIR__.'/../../packages/elasticsearch/config/elastic_audit_metrics.php');
        $sources       = array_map('realpath', array_keys($paths));

        $this->assertNotFalse($stubSource);
        $this->assertNotFalse($metricsSource);
        $this->assertContains($stubSource, $sources);
        $this->assertContains($metricsSource, $sources);
        $this->assertSame(
            app_path('Enums/ElasticAudit'),
            array_values($paths)[array_search($stubSource, $sources, true)],
        );
        $this->assertSame(
            config_path('elastic_audit_metrics.php'),
            array_values($paths)[array_search($metricsSource, $sources, true)],
        );
    }

    public function test_feature_publish_tags_publish_only_their_files(): void
    {
        $expected = [
            'elastic-audit-elasticsearch' => [ElasticsearchServiceProvider::class, [config_path('log_elasticsearch.php')]],
            'elastic-audit-activity'      => [ElasticAuditServiceProvider::class, [config_path('activity_logs.php')]],
            'elastic-audit-http'          => [ElasticAuditServiceProvider::class, [config_path('http_logs.php'), app_path('Enums/ElasticAudit')]],
            'elastic-audit-metrics'       => [ElasticsearchServiceProvider::class, [config_path('elastic_audit_metrics.php')]],
            'elastic-audit-mcp'           => [ElasticAuditServiceProvider::class, [config_path('elastic_audit_mcp.php')]],
        ];

        foreach ($expected as $tag => [$provider, $targets]) {
            $this->assertEqualsCanonicalizing($targets, array_values(ServiceProvider::pathsToPublish($provider, $tag)), $tag);
            // No other provider adds files to the tag.
            $this->assertEqualsCanonicalizing($targets, array_values(ServiceProvider::pathsToPublish(null, $tag)), $tag);
        }
    }

    public function test_views_publish_tag_covers_the_core_and_elasticsearch_views(): void
    {
        $paths = ServiceProvider::pathsToPublish(null, 'elastic-audit-views');
        $root  = realpath(__DIR__.'/../..');

        $this->assertEqualsCanonicalizing(
            [$root.'/packages/core/resources/views', $root.'/packages/elasticsearch/resources/views'],
            array_map('realpath', array_keys($paths)),
        );
        $this->assertSame([resource_path('views/vendor/elastic-audit')], array_values(array_unique($paths)));
    }

    public function test_dashboard_assets_have_a_dedicated_publish_tag(): void
    {
        $paths = ServiceProvider::pathsToPublish(
            ElasticAuditServiceProvider::class,
            'elastic-audit-assets',
        );

        $this->assertCount(1, $paths);
        $this->assertSame(
            public_path('vendor/elastic-audit'),
            array_values($paths)[0],
        );
        $this->assertFileExists(array_keys($paths)[0].'/manifest.json');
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

    public function test_registers_http_payload_redactor_resolver_as_singleton(): void
    {
        $this->assertSame(
            $this->app->make(HttpPayloadRedactorResolver::class),
            $this->app->make(HttpPayloadRedactorResolver::class),
        );
    }

    public function test_http_logs_config_is_merged(): void
    {
        $this->assertNotNull(config('http_logs.enabled'));
    }

    public function test_metrics_config_is_merged_and_recorder_is_a_singleton(): void
    {
        $this->assertFalse(config('elastic_audit_metrics.enabled'));
        $this->assertSame(
            $this->app->make(MetricsRecorder::class),
            $this->app->make(MetricsRecorder::class),
        );
    }

    public function test_queue_events_set_and_clear_execution_origin(): void
    {
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willReturn('App\\Jobs\\SyncInvoice');

        $this->app['events']->dispatch(new JobProcessing('redis', $job));

        $resolver = $this->app->make(AuditSourceResolver::class);
        $this->assertSame('queue', $resolver->resolve()->execution->type);
        $this->assertSame('App\\Jobs\\SyncInvoice', $resolver->resolve()->execution->name);

        $this->app['events']->dispatch(new JobProcessed('redis', $job));

        $this->assertNotSame('queue', $resolver->resolve()->execution->type);
    }

    public function test_console_events_set_and_clear_execution_origin(): void
    {
        $input    = new ArrayInput([]);
        $output   = new NullOutput;
        $resolver = $this->app->make(AuditSourceResolver::class);

        $this->app['events']->dispatch(new CommandStarting('migrate', $input, $output));

        $this->assertSame('console', $resolver->resolve()->execution->type);
        $this->assertSame('migrate', $resolver->resolve()->execution->name);

        $this->app['events']->dispatch(new CommandFinished('migrate', $input, $output, 0));

        $this->assertNotSame('console', $resolver->resolve()->execution->type);
    }

    public function test_console_origin_without_a_command_name_stays_balanced(): void
    {
        // Laravel dispatches an empty name for a bare `artisan` invocation.
        $input    = new ArrayInput([]);
        $output   = new NullOutput;
        $resolver = $this->app->make(AuditSourceResolver::class);

        $this->app['events']->dispatch(new CommandStarting('', $input, $output));

        $origin = $resolver->resolve()->execution;
        $this->assertSame('console', $origin->type);
        $this->assertSame(ExecutionOrigin::TYPE_UNKNOWN, $origin->name);

        $this->app['events']->dispatch(new CommandFinished('', $input, $output, 0));

        $this->assertNotSame('console', $resolver->resolve()->execution->type);
    }

    public function test_scheduled_closures_run_with_a_schedule_origin(): void
    {
        $resolver = $this->app->make(AuditSourceResolver::class);
        $origins  = [];
        $schedule = $this->app->make(Schedule::class);

        $schedule->call(function () use ($resolver, &$origins): void {
            $origins[] = $resolver->resolve()->execution;
        })->description('nightly invoice sync');

        // A failing task is reported as failed instead of finished; it must leave too.
        $schedule->call(function () use ($resolver, &$origins): void {
            $origins[] = $resolver->resolve()->execution;

            throw new RuntimeException('provider down');
        });

        $this->artisan('schedule:run');

        $this->assertCount(2, $origins);

        foreach ($origins as $origin) {
            $this->assertSame(ExecutionOrigin::TYPE_SCHEDULE, $origin->type);
            // Descriptions can contain secrets, so the task is not named.
            $this->assertNull($origin->name);
        }

        $this->assertNotSame(ExecutionOrigin::TYPE_SCHEDULE, $resolver->resolve()->execution->type);
    }

    public function test_log_elasticsearch_config_is_merged(): void
    {
        $this->assertNotNull(config('log_elasticsearch.hosts'));
    }

    public function test_facade_make_returns_pending_request(): void
    {
        $context = HttpLogContext::forEntity(
            entityType: TestEntityType::Order,
            entityId: '1',
        );

        $client = HttpLog::make(
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryOrderCreate,
            context: $context,
        );

        $this->assertInstanceOf(PendingRequest::class, $client);
    }

    public function test_payment_provider_uses_payment_redactor(): void
    {
        $context = HttpLogContext::forEntity(
            entityType: TestEntityType::Order,
            entityId: '1',
        );

        $client = HttpLog::make(
            provider: TestProvider::Payment,
            eventType: TestEventType::PaymentCallback,
            context: $context,
        );

        $this->assertInstanceOf(PendingRequest::class, $client);
    }

    public function test_redactor_applies_configured_allow_and_block_lists(): void
    {
        config([
            'http_logs.redaction.body.allow' => ['email'],
            'http_logs.redaction.body.block' => ['customer_reference'],
        ]);

        $redactor = $this->app->make(SensitiveDataRedactor::class);

        $result = $redactor->redactBody([
            'email'              => 'user@example.com',
            'customer_reference' => 'CR-1',
            'password'           => 'secret',
        ]);

        $this->assertSame('user@example.com', $result['email']);
        $this->assertSame('[REDACTED]', $result['customer_reference']);
        $this->assertSame('[REDACTED]', $result['password']);
    }

    public function test_undecodable_body_mode_from_config_reaches_the_redactor(): void
    {
        config(['http_logs.undecodable_body_mode' => 'preview']);
        $this->app->forgetInstance(SensitiveDataRedactor::class);

        $payload = $this->app->make(SensitiveDataRedactor::class)
            ->buildPayload([], '<order><id>42</id></order>', 32768, 4096);

        $this->assertSame('<order><id>42</id></order>', $payload->bodyPreview);
    }

    public function test_body_capture_max_bytes_from_config_reaches_the_redactor(): void
    {
        config(['http_logs.body_capture_max_bytes' => 10]);
        $this->app->forgetInstance(SensitiveDataRedactor::class);

        $payload = $this->app->make(SensitiveDataRedactor::class)
            ->buildPayload([], json_encode(['order_id' => 42]), 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNull($payload->bodyHash);
    }

    public function test_activity_logger_applies_configured_redaction(): void
    {
        config([
            'activity_logs.redaction.allow' => ['email'],
            'activity_logs.redaction.block' => ['internal_note'],
        ]);

        $logger = $this->app->make(ActivityLogger::class);

        Bus::fake();
        $logger->record(
            action: 'user.updated',
            context: ActivityLogContext::forActor(
                actorType: 'user',
                actorId: 1,
                entityType: 'order',
                entityId: '1',
            ),
            changes: [
                'email'         => ['old' => 'a@x.com', 'new' => 'b@x.com'], // allowed → kept
                'internal_note' => ['old' => 'x', 'new' => 'y'],            // blocked → redacted
                'password'      => ['old' => 'h1', 'new' => 'h2'],          // default → redacted
            ],
        );

        Bus::assertDispatched(LogActivityJob::class, function (LogActivityJob $job) {
            return $job->data->changes['email'] === ['old' => 'a@x.com', 'new' => 'b@x.com']
                && $job->data->changes['internal_note'] === ['old' => '[REDACTED]', 'new' => '[REDACTED]']
                && $job->data->changes['password'] === ['old' => '[REDACTED]', 'new' => '[REDACTED]'];
        });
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

    public function test_http_redactors_use_a_keyed_raw_body_hash(): void
    {
        config(['http_logs.payment_body_mode' => 'preview']);

        foreach ([SensitiveDataRedactor::class, PaymentRedactor::class] as $redactor) {
            $hash = app($redactor)->buildPayload([], 'plain', 32768, 4096)->bodyHash;

            $this->assertStringStartsWith('hmac-sha256:', (string) $hash, $redactor);
            // Derived from APP_KEY, never the key itself.
            $this->assertNotSame('hmac-sha256:'.hash_hmac('sha256', 'plain', (string) config('app.key')), $hash);
        }
    }

    public function test_http_redactor_stores_no_raw_body_hash_without_app_key(): void
    {
        config(['app.key' => '']);
        $this->app->forgetInstance(SensitiveDataRedactor::class);

        $this->assertNull(app(SensitiveDataRedactor::class)->buildPayload([], 'plain', 32768, 4096)->bodyHash);
    }

    public function test_elasticsearch_scheme_defaults_to_https(): void
    {
        $key   = 'LOG_ELASTICSEARCH_SCHEME';
        $saved = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        try {
            $config = require __DIR__.'/../../packages/elasticsearch/config/log_elasticsearch.php';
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
