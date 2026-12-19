<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts;

use Tsitsishvili\ElasticAudit\Support\HealthReport;

/**
 * Checks one storage backend for elastic-audit:health. Implementations are tagged
 * elastic-audit.health-checks and run after the core checks.
 */
interface HealthCheck
{
    /** @param  bool  $all  Whether --all was supplied: check aliases even for disabled subsystems. */
    public function run(HealthReport $report, bool $all): void;
}
