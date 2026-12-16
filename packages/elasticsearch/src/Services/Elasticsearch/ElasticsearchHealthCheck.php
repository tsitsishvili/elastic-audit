<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\FunctionProfiler;
use Tsitsishvili\ElasticAudit\Contracts\HealthCheck;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchIndexNames;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchIndexTemplate;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchLifecycle;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchWriteAlias;
use Tsitsishvili\ElasticAudit\Support\HealthReport;
use Tsitsishvili\ElasticAudit\Support\QueuedSubsystemHealth;

/**
 * The Elasticsearch part of elastic-audit:health: the connection, the aliases,
 * mappings and templates of every subsystem stored in Elasticsearch, metrics
 * and profiles, and the lifecycle policy.
 */
final class ElasticsearchHealthCheck implements HealthCheck
{
    public function __construct(
        private readonly LogElasticsearchClientInterface $client,
        private readonly FunctionProfiler $profiler,
        private readonly AuditStores $stores,
    ) {}

    public function run(HealthReport $report, bool $all): void
    {
        $httpOnElasticsearch     = $this->stores->driver(AuditStores::HTTP) === 'elasticsearch';
        $activityOnElasticsearch = $this->stores->driver(AuditStores::ACTIVITY) === 'elasticsearch';
        $metricsEnabled          = (bool) config('elastic_audit_metrics.enabled', false);

        // A disabled subsystem keeping its default driver does not make the cluster required.
        $usesElasticsearch = ((bool) config('http_logs.enabled', false) && $httpOnElasticsearch)
            || ((bool) config('activity_logs.enabled', true) && $activityOnElasticsearch)
            || $metricsEnabled;

        if (! $usesElasticsearch && ! $all) {
            return;
        }

        $this->checkConnectionSecurity($report);

        if (! $this->client->ping()) {
            $report->error('Elasticsearch cluster is not reachable.');

            return;
        }

        $report->success('Elasticsearch cluster reachable.');

        if ($httpOnElasticsearch || $all) {
            $this->checkSubsystem(
                $report,
                $all,
                'HTTP logs',
                'http_logs',
                (bool) config('http_logs.enabled', false),
                (string) config('http_logs.index_alias'),
                (string) config('http_logs.index_alias_write'),
                queue: null,
                expectedMapping: HttpLogMapping::get(),
                rolloverCommand: 'http-logs:rollover',
            );
        }

        if ($activityOnElasticsearch || $all) {
            $this->checkSubsystem(
                $report,
                $all,
                'Activity logs',
                'activity_logs',
                (bool) config('activity_logs.enabled', true),
                (string) config('activity_logs.index_alias'),
                (string) config('activity_logs.index_alias_write'),
                queue: null,
                expectedMapping: ActivityLogMapping::get(),
                rolloverCommand: 'activity-logs:rollover',
            );
        }

        $this->checkSubsystem(
            $report,
            $all,
            'Metrics',
            'elastic_audit_metrics',
            $metricsEnabled,
            (string) config('elastic_audit_metrics.index_alias'),
            (string) config('elastic_audit_metrics.index_alias_write'),
            (string) config('elastic_audit_metrics.queue', 'default'),
            MetricMapping::get(),
            'elastic-audit:metrics:rollover',
        );
        $this->checkMetricsCapture($report, $metricsEnabled);

        $profilesEnabled = $metricsEnabled && (bool) config('elastic_audit_metrics.profiles.enabled', true);
        $this->checkSubsystem(
            $report,
            $all,
            'Profiles',
            'elastic_audit_metrics.profiles',
            $profilesEnabled,
            (string) config('elastic_audit_metrics.profiles.index_alias'),
            (string) config('elastic_audit_metrics.profiles.index_alias_write'),
            (string) config('elastic_audit_metrics.profiles.queue', 'default'),
            ProfileMapping::get(),
            'elastic-audit:profiles:rollover',
            hasBatchJob: false,
        );

        $this->checkLifecycle($report);
    }

    private function checkConnectionSecurity(HealthReport $report): void
    {
        $caBundle = config('log_elasticsearch.ssl.ca_bundle');

        if (is_string($caBundle) && $caBundle !== '' && ! is_readable($caBundle)) {
            $report->error("Elasticsearch: ssl.ca_bundle [{$caBundle}] is not a readable file.");
        }

        if ((string) config('log_elasticsearch.basicAuthentication.username', '') === ''
            && (string) config('log_elasticsearch.api_key', '') === '') {
            return;
        }

        foreach ((array) config('log_elasticsearch.hosts', []) as $host) {
            if (strtolower((string) ($host['scheme'] ?? 'https')) !== 'https') {
                // Not an error: a cluster reached over a private network or a tunnel is a deliberate choice.
                $report->info('Elasticsearch: credentials are sent over plain HTTP; set LOG_ELASTICSEARCH_SCHEME=https.');

                break;
            }
        }
    }

    private function checkMetricsCapture(HealthReport $report, bool $enabled): void
    {
        if (! $enabled) {
            return;
        }

        $batchSize = filter_var(config('elastic_audit_metrics.batch_size', 100), FILTER_VALIDATE_INT);

        if ($batchSize === false || $batchSize < 1 || $batchSize > 10000) {
            $report->error('Metrics: batch_size must be an integer between 1 and 10000.');
        }

        foreach ([
            'http', 'queries', 'jobs', 'queue_publish', 'commands', 'scheduled_tasks',
            'outgoing_http', 'functions', 'redis', 'cache', 'mail', 'notifications',
        ] as $category) {
            $categoryEnabled = config("elastic_audit_metrics.capture.{$category}.enabled", true);

            if (! is_bool($categoryEnabled)) {
                $report->error("Metrics capture: {$category}.enabled must be a boolean.");

                continue;
            }

            if (! $categoryEnabled) {
                $report->info("Metrics capture: {$category} disabled.");

                continue;
            }

            $rate = filter_var(
                config("elastic_audit_metrics.capture.{$category}.sample_rate", 1.0),
                FILTER_VALIDATE_FLOAT,
            );
            $minimum = filter_var(
                config("elastic_audit_metrics.capture.{$category}.min_duration_ms", 0),
                FILTER_VALIDATE_FLOAT,
            );

            if ($rate === false || $rate < 0 || $rate > 1) {
                $report->error("Metrics capture: {$category}.sample_rate must be between 0 and 1.");
            }

            if ($minimum === false || $minimum < 0) {
                $report->error("Metrics capture: {$category}.min_duration_ms must be zero or greater.");
            }
        }

        $statementBytes = $this->validateInteger(
            config('elastic_audit_metrics.capture.queries.max_statement_bytes', 4096),
        );

        if ($statementBytes === false || $statementBytes < 1 || $statementBytes > 1_048_576) {
            $report->error('Metrics capture: queries.max_statement_bytes must be between 1 and 1048576.');
        }

        foreach ([
            'queries.include_statement',
            'outgoing_http.include_path',
            'scheduled_tasks.include_description',
        ] as $option) {
            if (! is_bool(config("elastic_audit_metrics.capture.{$option}"))) {
                $report->error("Metrics capture: {$option} must be a boolean.");
            }
        }

        foreach ([
            'outgoing_http.exclude_hosts',
            'http.exclude_paths',
            'jobs.exclude',
            'commands.exclude',
        ] as $list) {
            if (! $this->isStringList(config("elastic_audit_metrics.capture.{$list}", []))) {
                $report->error("Metrics capture: {$list} must contain only strings.");
            }
        }

        foreach (['honor_incoming_sampled', 'propagate_http', 'propagate_queue'] as $option) {
            if (! is_bool(config("elastic_audit_metrics.trace.{$option}"))) {
                $report->error("Metrics trace: {$option} must be a boolean.");
            }
        }

        if ((bool) config('elastic_audit_metrics.profiles.enabled', true)) {
            $driver = config('elastic_audit_metrics.profiles.driver', 'auto');

            if (! is_string($driver) || ! in_array($driver, ['auto', 'excimer', 'xhprof'], true)) {
                $report->error('Profiles: driver must be auto, excimer, or xhprof.');
            }

            $sampleRate = filter_var(config('elastic_audit_metrics.profiles.sample_rate', 0.01), FILTER_VALIDATE_FLOAT);

            if ($sampleRate === false || $sampleRate < 0 || $sampleRate > 1) {
                $report->error('Profiles: sample_rate must be between 0 and 1.');
            }

            $period = filter_var(config('elastic_audit_metrics.profiles.period_ms', 10.1), FILTER_VALIDATE_FLOAT);

            if ($period === false || $period <= 0 || $period > 1000) {
                $report->error('Profiles: period_ms must be greater than zero and at most 1000.');
            }

            foreach ([
                'max_depth'         => [1, 1000],
                'max_samples'       => [1, 1000000],
                'max_payload_bytes' => [1024, 16777216],
            ] as $option => [$minimum, $maximum]) {
                $value = $this->validateInteger(config("elastic_audit_metrics.profiles.{$option}"));

                if ($value === false || $value < $minimum || $value > $maximum) {
                    $report->error("Profiles: {$option} must be between {$minimum} and {$maximum}.");
                }
            }

            foreach (['include_paths', 'cpu', 'memory'] as $option) {
                if (! is_bool(config("elastic_audit_metrics.profiles.{$option}"))) {
                    $report->error("Profiles: {$option} must be a boolean.");
                }
            }

            if (! $this->profiler->available()) {
                $report->error(
                    'Profiles: ext-excimer (recommended) or ext-xhprof is required for PHP profiling.',
                );
            } else {
                $report->success('Profiles: profiler='.$this->profiler->driver().'.');
            }
        }
    }

    private function isStringList(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  ?string  $queue  null when the core health command checks this subsystem's queue,
     *                          job options and retention days (HTTP and activity logs)
     * @param  array<string, mixed>  $expectedMapping
     */
    private function checkSubsystem(
        HealthReport $report,
        bool $all,
        string $label,
        string $configKey,
        bool $enabled,
        string $readAlias,
        string $writeAlias,
        ?string $queue,
        array $expectedMapping,
        string $rolloverCommand,
        bool $hasBatchJob = true,
    ): void {
        if (! $enabled && ! $all) {
            $report->info("{$label}: disabled; alias checks skipped.");

            return;
        }

        if (! $enabled) {
            $report->info("{$label}: disabled; checking aliases because --all was supplied.");
        }

        if ($readAlias === '' || $writeAlias === '') {
            $report->error("{$label}: read/write aliases must not be empty.");
        } elseif ($readAlias === $writeAlias) {
            $report->error("{$label}: read and write aliases must be different.");
        }

        foreach (['read' => $readAlias, 'write' => $writeAlias] as $kind => $alias) {
            if ($alias !== '' && ($error = ElasticsearchIndexNames::validationError($alias)) !== null) {
                $report->error("{$label}: {$kind} alias [{$alias}] is invalid: {$error}.");
            }
        }

        if ($enabled && $queue !== null) {
            QueuedSubsystemHealth::check($report, $label, $configKey, $queue, $hasBatchJob);
        }

        $aliasResponses = [];

        foreach (['read' => $readAlias, 'write' => $writeAlias] as $kind => $alias) {
            if ($alias === '') {
                continue;
            }

            try {
                if (! $this->client->existsAlias($alias)) {
                    $report->error("{$label}: {$kind} alias missing: {$alias}");

                    continue;
                }

                $report->success("{$label}: {$kind} alias exists: {$alias}");
                $aliasResponses[$kind] = $this->client->getAlias($alias);
            } catch (Throwable $e) {
                $report->error("{$label}: failed checking {$kind} alias {$alias}: ".$e->getMessage());
            }
        }

        if (isset($aliasResponses['write'])) {
            $writeIndex = ElasticsearchWriteAlias::writeIndex($aliasResponses['write'], $writeAlias);

            if ($writeIndex === null) {
                $report->error("{$label}: write alias {$writeAlias} must resolve to exactly one writable index.");
            } elseif (isset($aliasResponses['read']) && ! array_key_exists($writeIndex, $aliasResponses['read'])) {
                $report->error("{$label}: current write index {$writeIndex} is missing from read alias {$readAlias}.");
            } else {
                $report->success("{$label}: write alias targets {$writeIndex}.");
                $this->reportUnnormalizedWriteAlias($report, $label, $rolloverCommand, $aliasResponses['write'], $writeAlias, $writeIndex);

                if ($this->client instanceof LogElasticsearchSchemaInspectorInterface) {
                    $this->checkWriteMapping(
                        $report,
                        $this->client,
                        $label,
                        $writeIndex,
                        $expectedMapping,
                    );
                } else {
                    $report->info("{$label}: schema inspection unavailable for the custom Elasticsearch client.");
                }
            }
        }

        if ($this->client instanceof LogElasticsearchSchemaInspectorInterface
            && $readAlias !== ''
            && ElasticsearchIndexNames::validationError($readAlias) === null) {
            $this->checkIndexTemplate(
                $report,
                $this->client,
                $label,
                $readAlias,
                $expectedMapping,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $expectedMapping
     */
    private function checkWriteMapping(
        HealthReport $report,
        LogElasticsearchSchemaInspectorInterface $client,
        string $label,
        string $writeIndex,
        array $expectedMapping,
    ): void {
        try {
            $response = $client->getMapping($writeIndex);
        } catch (Throwable $e) {
            $report->error("{$label}: failed reading mapping for {$writeIndex}: ".$e->getMessage());

            return;
        }

        $mapping = $response[$writeIndex]['mappings'] ?? null;

        if (! is_array($mapping)) {
            $report->error("{$label}: Elasticsearch returned no mapping for write index {$writeIndex}.");

            return;
        }

        $this->checkMappingCompatibility(
            $report,
            $label,
            "write index {$writeIndex}",
            $mapping,
            $expectedMapping,
        );
    }

    /**
     * @param  array<string, mixed>  $expectedMapping
     */
    private function checkIndexTemplate(
        HealthReport $report,
        LogElasticsearchSchemaInspectorInterface $client,
        string $label,
        string $readAlias,
        array $expectedMapping,
    ): void {
        $templateName = ElasticsearchIndexTemplate::name($readAlias);

        try {
            $response = $client->getIndexTemplate($templateName);
        } catch (Throwable $e) {
            $report->error("{$label}: failed reading index template {$templateName}: ".$e->getMessage());

            return;
        }

        $mapping = null;

        foreach ($response['index_templates'] ?? [] as $template) {
            if (! is_array($template) || ($template['name'] ?? null) !== $templateName) {
                continue;
            }

            $candidate = $template['index_template']['template']['mappings'] ?? null;
            $mapping   = is_array($candidate) ? $candidate : null;

            break;
        }

        if ($mapping === null) {
            $report->error("{$label}: index template {$templateName} is missing or has no mappings.");

            return;
        }

        $this->checkMappingCompatibility(
            $report,
            $label,
            "index template {$templateName}",
            $mapping,
            $expectedMapping,
        );
    }

    /**
     * Validate the fields the package owns while tolerating extra Elasticsearch
     * metadata. Schema metadata is optional for indexes/templates created before
     * it was introduced; their concrete field structure remains authoritative.
     *
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $expected
     */
    private function checkMappingCompatibility(
        HealthReport $report,
        string $label,
        string $source,
        array $actual,
        array $expected,
    ): void {
        $differences = $this->mappingDifferences($actual, $expected);

        if ($differences !== []) {
            $visible = array_slice($differences, 0, 5);
            $suffix  = count($differences) > count($visible)
                ? sprintf(' (%d additional differences)', count($differences) - count($visible))
                : '';

            $report->error(
                "{$label}: {$source} mapping is incompatible: ".implode('; ', $visible).$suffix.'.',
            );

            return;
        }

        $expectedMeta = $expected['_meta']['elastic_audit'] ?? null;
        $actualMeta   = $actual['_meta']['elastic_audit'] ?? null;

        if (is_array($actualMeta)
            && is_array($expectedMeta)
            && (($actualMeta['subsystem'] ?? null) !== ($expectedMeta['subsystem'] ?? null)
                || ($actualMeta['schema_version'] ?? null) !== ($expectedMeta['schema_version'] ?? null))) {
            $report->error(sprintf(
                '%s: %s schema metadata is incompatible (expected %s/%s, got %s/%s).',
                $label,
                $source,
                (string) ($expectedMeta['subsystem'] ?? 'unknown'),
                (string) ($expectedMeta['schema_version'] ?? 'unknown'),
                (string) ($actualMeta['subsystem'] ?? 'unknown'),
                (string) ($actualMeta['schema_version'] ?? 'unknown'),
            ));

            return;
        }

        if (! is_array($actualMeta)) {
            $report->info("{$label}: {$source} has no Elastic Audit schema metadata; structural mapping is compatible.");
        } else {
            $report->success("{$label}: {$source} schema metadata and mapping are compatible.");
        }
    }

    /**
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $expected
     * @return list<string>
     */
    private function mappingDifferences(array $actual, array $expected, string $path = 'mappings'): array
    {
        $differences = [];

        if (array_key_exists('dynamic', $expected) && ($actual['dynamic'] ?? null) !== $expected['dynamic']) {
            $differences[] = "{$path}.dynamic expected ".(string) $expected['dynamic'];
        }

        $expectedProperties = $expected['properties'] ?? [];
        $actualProperties   = $actual['properties'] ?? [];

        if (! is_array($expectedProperties) || ! is_array($actualProperties)) {
            return ["{$path}.properties missing or invalid"];
        }

        foreach ($expectedProperties as $field => $expectedDefinition) {
            $fieldPath        = "{$path}.properties.{$field}";
            $actualDefinition = $actualProperties[$field] ?? null;

            if (! is_array($expectedDefinition) || ! is_array($actualDefinition)) {
                $differences[] = "{$fieldPath} missing";

                continue;
            }

            foreach (['type', 'enabled', 'index'] as $setting) {
                if (array_key_exists($setting, $expectedDefinition)
                    && ($actualDefinition[$setting] ?? null) !== $expectedDefinition[$setting]) {
                    $differences[] = sprintf(
                        '%s.%s expected %s',
                        $fieldPath,
                        $setting,
                        json_encode($expectedDefinition[$setting]),
                    );
                }
            }

            if (isset($expectedDefinition['properties'])) {
                $differences = [
                    ...$differences,
                    ...$this->mappingDifferences(
                        $actualDefinition,
                        $expectedDefinition,
                        $fieldPath,
                    ),
                ];
            }
        }

        return $differences;
    }

    /**
     * Writes still reach the right index in both states, so neither fails the
     * check; they mean the alias was attached by an earlier package version and
     * the rollover command has not run since. Elasticsearch's rollover only
     * moves an alias off the previous index when it carries no explicit flag.
     *
     * @param  array<string, mixed>  $aliasResponse
     */
    private function reportUnnormalizedWriteAlias(
        HealthReport $report,
        string $label,
        string $rolloverCommand,
        array $aliasResponse,
        string $writeAlias,
        string $writeIndex,
    ): void {
        $stale = ElasticsearchWriteAlias::staleIndexes($aliasResponse, $writeAlias);

        if ($stale !== []) {
            $report->info(
                "{$label}: write alias {$writeAlias} still lists previous indexes: ".implode(', ', $stale).'. '
                ."Run php artisan {$rolloverCommand} to detach them."
            );
        }

        if (ElasticsearchWriteAlias::hasExplicitWriteFlag($aliasResponse, $writeAlias)) {
            $report->info(
                "{$label}: write index {$writeIndex} carries an explicit is_write_index flag; the next rollover "
                ."would leave the alias on it. Run php artisan {$rolloverCommand} to clear it."
            );
        }
    }

    private function validateInteger(mixed $value): int|false
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_INT);
    }

    private function checkLifecycle(HealthReport $report): void
    {
        if (! ElasticsearchLifecycle::enabled()) {
            $report->info('Lifecycle disabled; indexes are not deleted by this package, and prune commands enforce finite document retention.');

            return;
        }

        $policyName = ElasticsearchLifecycle::policyName();

        if ($policyName === '') {
            $report->error('Lifecycle enabled but log_elasticsearch.lifecycle.policy_name is empty.');
        } else {
            $report->success('Lifecycle enabled: '.$policyName);
        }

        if (ElasticsearchLifecycle::rolloverConditions() === []) {
            $report->error('Lifecycle enabled but no rollover conditions are configured.');
        }

        $deleteEnabled = config('log_elasticsearch.lifecycle.delete_enabled', true);

        if (! is_bool($deleteEnabled)) {
            $report->error('Lifecycle enabled but log_elasticsearch.lifecycle.delete_enabled is not a boolean.');
        } elseif (! $deleteEnabled) {
            $report->success('Lifecycle delete phase disabled; rolled-over indexes are retained forever.');
        } else {
            $deleteAfter = config('log_elasticsearch.lifecycle.delete_after');

            if (! is_string($deleteAfter) || $deleteAfter === '') {
                $report->error('Lifecycle index deletion is enabled but log_elasticsearch.lifecycle.delete_after is empty.');
            } else {
                $report->success("Lifecycle index deletion enabled: delete_after={$deleteAfter}.");
            }

            // Index deletion only reaches Elasticsearch indexes; logs stored elsewhere keep their own retention.
            foreach (['HTTP logs' => AuditStores::HTTP, 'Activity logs' => AuditStores::ACTIVITY] as $label => $configKey) {
                $checked = (bool) config("{$configKey}.enabled", false)
                    && $this->stores->driver($configKey) === 'elasticsearch';

                if ($checked && config("{$configKey}.retain_forever", false) === true) {
                    $report->error("{$label}: retain_forever cannot guarantee permanent storage while lifecycle index deletion is enabled.");
                }
            }
        }
    }
}
