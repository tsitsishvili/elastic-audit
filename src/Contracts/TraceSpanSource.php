<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts;

/** Supplies the timed spans recorded for one trace. Bound only when a metrics backend is installed. */
interface TraceSpanSource
{
    /** @return array{hits: list<array<string, mixed>>, total: int} */
    public function forTrace(string $traceId): array;
}
