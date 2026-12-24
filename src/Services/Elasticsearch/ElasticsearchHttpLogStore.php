<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Carbon\CarbonImmutable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;

final class ElasticsearchHttpLogStore implements HttpLogStore
{
    public function __construct(
        private readonly HttpLogIndexer $indexer,
        private readonly HttpLogDashboardQuery $query,
        private readonly ElasticsearchRetentionPruner $pruner,
        private readonly string $readAlias,
    ) {}

    public function write(HttpLogData $data): void
    {
        $this->indexer->index($data);
    }

    public function writeMany(iterable $items): void
    {
        $this->indexer->bulk($items);
    }

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return $this->query->search($filters, $page, $perPage, $sortField, $sortDir);
    }

    public function find(string $eventId): ?array
    {
        return $this->query->find($eventId);
    }

    public function overview(array $filters): HttpLogOverview
    {
        $metrics = $this->query->metrics($filters);
        $aggs    = $metrics['aggs'];

        $statusClasses = $this->statusClasses($aggs['by_status_class']['buckets'] ?? []);

        $successCount = 0;

        foreach ($aggs['success']['buckets'] ?? [] as $bucket) {
            if (($bucket['key'] ?? null) === 1 || ($bucket['key_as_string'] ?? '') === 'true') {
                $successCount += (int) ($bucket['doc_count'] ?? 0);
            }
        }

        $directions = [];

        foreach ($aggs['by_direction']['buckets'] ?? [] as $bucket) {
            $directions[(string) $bucket['key']] = (int) ($bucket['doc_count'] ?? 0);
        }

        $providers = [];

        foreach ($aggs['by_provider']['buckets'] ?? [] as $bucket) {
            $providers[] = [
                'provider'       => (string) $bucket['key'],
                'count'          => (int) ($bucket['doc_count'] ?? 0),
                'latency_avg_ms' => $this->float($bucket['latency_avg']['value'] ?? null),
            ];
        }

        $sources = [];

        foreach ($aggs['by_source']['buckets'] ?? [] as $bucket) {
            $sources[(string) $bucket['key']] = (int) ($bucket['doc_count'] ?? 0);
        }

        $timezone = (string) ($filters['timezone'] ?? 'UTC');
        $buckets  = [];

        foreach ($aggs['over_time']['buckets'] ?? [] as $bucket) {
            $buckets[] = new HttpLogOverviewBucket(
                start: CarbonImmutable::createFromTimestampMs((int) $bucket['key'])->setTimezone($timezone)->format('Y-m-d\TH:i:s.vP'),
                count: (int) ($bucket['doc_count'] ?? 0),
                statusClasses: $this->statusClasses($bucket['by_status_class']['buckets'] ?? []),
                latencyAvgMs: $this->float($bucket['latency_avg']['value'] ?? null),
                latencyP95Ms: $this->float($bucket['latency_p95']['values']['95.0'] ?? null),
            );
        }

        return new HttpLogOverview(
            total: $metrics['total'],
            statusClasses: $statusClasses,
            successCount: $successCount,
            timeoutCount: (int) ($aggs['timeouts']['doc_count'] ?? 0),
            directions: $directions,
            latencyAvgMs: $this->float($aggs['latency']['avg'] ?? null),
            latencyP95Ms: $this->float($aggs['latency_pct']['values']['95.0'] ?? null),
            providers: $providers,
            buckets: $buckets,
            sources: $sources,
        );
    }

    public function filterOptions(): array
    {
        return $this->query->filterOptions();
    }

    public function prune(): int
    {
        return $this->pruner->pruneExpired($this->readAlias, class_basename(self::class));
    }

    /**
     * @param  list<array<string, mixed>>  $buckets
     * @return array<string, int>
     */
    private function statusClasses(array $buckets): array
    {
        $classes = [];

        foreach ($buckets as $bucket) {
            $classes[(string) $bucket['key']] = (int) ($bucket['doc_count'] ?? 0);
        }

        return $classes;
    }

    private function float(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
