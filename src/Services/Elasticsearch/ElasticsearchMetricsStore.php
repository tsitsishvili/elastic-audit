<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Carbon\CarbonImmutable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;
use Tsitsishvili\ElasticAudit\Services\MetricsIndexer;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;

final class ElasticsearchMetricsStore implements MetricsStore
{
    public function __construct(
        private readonly MetricsIndexer $indexer,
        private readonly MetricsDashboardQuery $query,
        private readonly ElasticsearchRetentionPruner $pruner,
        private readonly string $readAlias,
    ) {}

    public function writeMany(iterable $items): void
    {
        $this->indexer->bulk($items);
    }

    public function overview(array $filters): MetricsOverview
    {
        $result = $this->query->overview($filters);
        $aggs   = $result['aggs'];

        $timezone = (string) ($filters['timezone'] ?? 'UTC');
        $buckets  = [];

        foreach ($aggs['throughput']['buckets'] ?? [] as $bucket) {
            $buckets[] = new MetricsOverviewBucket(
                start: CarbonImmutable::createFromTimestampMs((int) $bucket['key'])->setTimezone($timezone)->format('Y-m-d\TH:i:s.vP'),
                count: (int) ($bucket['doc_count'] ?? 0),
                failures: (int) ($bucket['failures']['doc_count'] ?? 0),
                p95Ms: $this->percentile($bucket['p95']['values'] ?? [], '95'),
            );
        }

        $byType = [];

        foreach ($aggs['by_type']['buckets'] ?? [] as $bucket) {
            $byType[] = ['key' => (string) $bucket['key'], 'count' => (int) ($bucket['doc_count'] ?? 0)];
        }

        $slowest = [];

        foreach ($aggs['slowest']['buckets'] ?? [] as $bucket) {
            $slowest[] = ['key' => (string) $bucket['key'], 'avg_ms' => (float) ($bucket['avg_duration']['value'] ?? 0)];
        }

        $latency = $aggs['latency']['values'] ?? [];

        return new MetricsOverview(
            total: $result['total'],
            failures: (int) ($aggs['failures']['doc_count'] ?? 0),
            profiled: (int) ($aggs['profiled']['doc_count'] ?? 0),
            averageMs: $this->float($aggs['duration']['value'] ?? null),
            p50Ms: $this->percentile($latency, '50'),
            p95Ms: $this->percentile($latency, '95'),
            p99Ms: $this->percentile($latency, '99'),
            byType: $byType,
            slowest: $slowest,
            buckets: $buckets,
        );
    }

    public function functions(array $filters, int $size = 10): array
    {
        return $this->query->functions($filters, $size);
    }

    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array {
        return $this->query->functionStatistics($filters, $size, $minimumCalls, $sort);
    }

    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return $this->query->transactions($filters, $page, $perPage, $sortField, $sortDir);
    }

    public function filterOptions(): array
    {
        return $this->query->filterOptions();
    }

    public function trace(string $traceId): array
    {
        return $this->query->trace($traceId);
    }

    public function prune(): int
    {
        return $this->pruner->pruneExpired($this->readAlias, class_basename(self::class));
    }

    /**
     * Elasticsearch keys percentiles "95.0" in most responses and "95" in some.
     *
     * @param  array<string, mixed>  $values
     */
    private function percentile(array $values, string $percent): ?float
    {
        return $this->float($values[$percent.'.0'] ?? $values[$percent] ?? null);
    }

    private function float(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
