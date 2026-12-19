<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Contracts\ActiveTraceProvider;
use Tsitsishvili\ElasticAudit\Support\TraceContext;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class TraceContextActiveTest extends TestCase
{
    public function test_active_trace_comes_from_the_bound_provider(): void
    {
        $context = new TraceContext(traceId: str_repeat('a', 32), spanId: str_repeat('b', 16));
        $this->app->instance(ActiveTraceProvider::class, new class($context) implements ActiveTraceProvider
        {
            public function __construct(private readonly TraceContext $context) {}

            public function propagationContext(): ?TraceContext
            {
                return $this->context;
            }
        });

        config(['elastic_audit_metrics.enabled' => true]);
        $this->assertSame($context, TraceContext::active());

        config(['elastic_audit_metrics.enabled' => false]);
        $this->assertNull(TraceContext::active());
    }
}
