<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\Services\ProfileIndexer;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchRetentionPruner;

final class ElasticsearchProfileStore implements ProfileStore
{
    public function __construct(
        private readonly ProfileIndexer $indexer,
        private readonly MetricsDashboardQuery $query,
        private readonly ElasticsearchRetentionPruner $pruner,
        private readonly string $readAlias,
    ) {}

    public function write(ProfileData $data): void
    {
        $this->indexer->index($data);
    }

    public function find(string $profileId): ?array
    {
        return $this->query->profile($profileId);
    }

    public function prune(): int
    {
        return $this->pruner->pruneExpired($this->readAlias, class_basename(self::class));
    }
}
