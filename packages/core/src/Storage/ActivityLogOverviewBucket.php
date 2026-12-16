<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

final class ActivityLogOverviewBucket
{
    /**
     * @param  string  $start  Bucket start in the requested zone, format 'Y-m-d\TH:i:s.vP'.
     */
    public function __construct(
        public readonly string $start,
        public readonly int $successCount,
        public readonly int $failureCount,
    ) {}
}
