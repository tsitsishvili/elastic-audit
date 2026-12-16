<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Dashboard\MetricsDashboardQuery;

final readonly class MetricsTraceSpanSource implements TraceSpanSource
{
    public function __construct(private MetricsDashboardQuery $metrics) {}

    public function forTrace(string $traceId): array
    {
        return $this->metrics->trace($traceId);
    }
}
