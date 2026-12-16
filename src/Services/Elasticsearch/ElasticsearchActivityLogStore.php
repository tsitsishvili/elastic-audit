<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;

final class ElasticsearchActivityLogStore implements ActivityLogStore
{
    public function __construct(
        private readonly ActivityLogIndexer $indexer,
        private readonly ActivityDashboardQuery $query,
        private readonly ElasticsearchRetentionPruner $pruner,
        private readonly string $readAlias,
    ) {}

    public function write(ActivityLogData $data): void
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

    public function overview(array $filters): ActivityLogOverview
    {
        $metrics = $this->query->metrics($filters);
        $aggs    = $metrics['aggs'];

        [$successCount, $failureCount] = $this->successSplit($aggs['success']['buckets'] ?? []);

        $actions = [];

        foreach ($aggs['by_action']['buckets'] ?? [] as $bucket) {
            $actions[] = [
                'action' => (string) $bucket['key'],
                'count'  => (int) ($bucket['doc_count'] ?? 0),
            ];
        }

        $actorTypes = [];

        foreach ($aggs['by_actor']['buckets'] ?? [] as $bucket) {
            $actorTypes[(string) $bucket['key']] = (int) ($bucket['doc_count'] ?? 0);
        }

        $timezone = (string) ($filters['timezone'] ?? 'UTC');
        $buckets  = [];

        foreach ($aggs['over_time']['buckets'] ?? [] as $bucket) {
            [$ok, $failed] = $this->successSplit($bucket['success']['buckets'] ?? []);

            $buckets[] = new ActivityLogOverviewBucket(
                start: CarbonImmutable::createFromTimestampMs((int) $bucket['key'])->setTimezone($timezone)->format('Y-m-d\TH:i:s.vP'),
                successCount: $ok,
                failureCount: $failed,
            );
        }

        return new ActivityLogOverview(
            total: $metrics['total'],
            successCount: $successCount,
            failureCount: $failureCount,
            actions: $actions,
            distinctActions: (int) ($aggs['distinct_actions']['value'] ?? count($actions)),
            actorTypes: $actorTypes,
            buckets: $buckets,
        );
    }

    public function filterOptions(): array
    {
        return $this->query->filterOptions();
    }

    public function prune(): int
    {
        $prefix = class_basename(self::class);

        try {
            $retentionValues = $this->pruner->retentionDays($this->readAlias);
        } catch (Throwable $e) {
            Log::error($prefix.': failed to fetch retention_days buckets', [
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $total = 0;

        foreach ($retentionValues as $days) {
            $cutoff = now()->subDays($days)->toIso8601ZuluString();

            try {
                $deleted = $this->pruner->deleteExpired($this->readAlias, $days, $cutoff);
            } catch (Throwable $e) {
                Log::error($prefix.': delete_by_query failed', [
                    'retention_days' => $days,
                    'error'          => $e->getMessage(),
                ]);

                throw $e;
            }

            Log::info($prefix.': pruned documents', [
                'retention_days' => $days,
                'older_than'     => $cutoff,
                'deleted'        => $deleted,
            ]);

            $total += $deleted;
        }

        return $total;
    }

    /**
     * @param  list<array<string, mixed>>  $buckets  terms buckets on the boolean `success` field
     * @return array{int, int} success count, failure count
     */
    private function successSplit(array $buckets): array
    {
        $success = 0;
        $failure = 0;

        foreach ($buckets as $bucket) {
            $count = (int) ($bucket['doc_count'] ?? 0);

            match ($bucket['key_as_string'] ?? null) {
                'true'  => $success += $count,
                'false' => $failure += $count,
                default => null,
            };
        }

        return [$success, $failure];
    }
}
