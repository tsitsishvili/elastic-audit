<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

final class HttpLogOverviewBucket
{
    /**
     * @param  string  $start  Bucket start in the requested zone, format 'Y-m-d\TH:i:s.vP'.
     * @param  array<string, int>  $statusClasses
     * @param  ?float  $latencyP95Ms  Null when the store cannot compute it per bucket.
     */
    public function __construct(
        public readonly string $start,
        public readonly int $count,
        public readonly array $statusClasses,
        public readonly ?float $latencyAvgMs,
        public readonly ?float $latencyP95Ms,
    ) {}
}
