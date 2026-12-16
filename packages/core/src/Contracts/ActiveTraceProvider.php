<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts;

use Tsitsishvili\ElasticAudit\Support\TraceContext;

/** Names the trace that is open right now, so audit records can join it. */
interface ActiveTraceProvider
{
    public function propagationContext(): ?TraceContext;
}
