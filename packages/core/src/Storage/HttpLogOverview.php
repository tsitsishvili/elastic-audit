<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

final class HttpLogOverview
{
    /**
     * @param  array<string, int>  $statusClasses  e.g. ['2xx' => 7, '5xx' => 3]
     * @param  array<string, int>  $directions  keys 'outgoing' / 'incoming'
     * @param  list<array{provider: string, count: int, latency_avg_ms: ?float}>  $providers  count desc, max 20
     * @param  list<HttpLogOverviewBucket>  $buckets
     */
    public function __construct(
        public readonly int $total,
        public readonly array $statusClasses,
        public readonly int $successCount,
        public readonly int $timeoutCount,
        public readonly array $directions,
        public readonly ?float $latencyAvgMs,
        public readonly ?float $latencyP95Ms,
        public readonly array $providers,
        public readonly array $buckets,
    ) {}

    public static function empty(): self
    {
        return new self(0, [], 0, 0, [], null, null, [], []);
    }
}
