<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

final class ActivityLogOverview
{
    /**
     * @param  list<array{action: string, count: int}>  $actions  count desc, max 20
     * @param  array<string, int>  $actorTypes  max 10
     * @param  list<ActivityLogOverviewBucket>  $buckets
     */
    public function __construct(
        public readonly int $total,
        public readonly int $successCount,
        public readonly int $failureCount,
        public readonly array $actions,
        public readonly int $distinctActions,
        public readonly array $actorTypes,
        public readonly array $buckets,
    ) {}

    public static function empty(): self
    {
        return new self(0, 0, 0, [], 0, [], []);
    }
}
