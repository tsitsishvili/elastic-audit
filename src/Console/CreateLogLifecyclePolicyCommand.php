<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Throwable;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchLifecycle;

class CreateLogLifecyclePolicyCommand extends Command
{
    protected $signature = 'elastic-audit:lifecycle-policy';

    protected $description = 'Create or update the Elasticsearch ILM policy used by Elastic Audit indexes.';

    public function handle(LogElasticsearchClientInterface $client): int
    {
        if (! $this->usesElasticsearch()) {
            $this->info('No subsystem stores logs in Elasticsearch, so there is no lifecycle policy to create.');

            return self::SUCCESS;
        }

        if (! ElasticsearchLifecycle::enabled()) {
            $this->warn('LOG_ELASTICSEARCH_LIFECYCLE_ENABLED is false; creating the policy anyway.');
        }

        try {
            $client->putLifecyclePolicy(
                ElasticsearchLifecycle::policyName(),
                ElasticsearchLifecycle::policy(),
            );
        } catch (Throwable $e) {
            $this->error('Failed to create lifecycle policy: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Lifecycle policy created: '.ElasticsearchLifecycle::policyName());

        if (! ElasticsearchLifecycle::deleteEnabled()) {
            $this->warn('Lifecycle delete phase is disabled; rolled-over indexes will be retained forever.');
        }

        return self::SUCCESS;
    }

    /**
     * A subsystem uses Elasticsearch when it is enabled and its driver is elasticsearch.
     * Reads config and driver names only; it never resolves a store.
     */
    private function usesElasticsearch(): bool
    {
        $stores = $this->laravel->make(AuditStores::class);

        return ((bool) config('http_logs.enabled', false) && $stores->driver(AuditStores::HTTP) === 'elasticsearch')
            || ((bool) config('activity_logs.enabled', true) && $stores->driver(AuditStores::ACTIVITY) === 'elasticsearch')
            || (bool) config('elastic_audit_metrics.enabled');
    }
}
