<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

/**
 * The health checks every queued subsystem shares, whatever stores its logs:
 * the queue name, the job retry options and the retention days. The core health
 * command runs them for HTTP and activity logs, storage health checks for the
 * subsystems they own.
 */
final class QueuedSubsystemHealth
{
    public static function check(
        HealthReport $report,
        string $label,
        string $configKey,
        string $queue,
        bool $hasBatchJob = true,
    ): void {
        if ($queue === '') {
            $report->error("{$label}: queue name is empty.");
        } else {
            $report->success("{$label}: queue={$queue}.");
        }

        self::checkJobOptions($report, $label, $configKey, $hasBatchJob);
        self::checkRetentionDays($report, $label, $configKey);
    }

    private static function checkRetentionDays(HealthReport $report, string $label, string $configKey): void
    {
        $retainForever = config("{$configKey}.retain_forever", false);

        if (! is_bool($retainForever)) {
            $report->error("{$label}: retain_forever must be a boolean.");

            return;
        }

        if ($retainForever) {
            $report->success("{$label}: default document retention is forever.");

            return;
        }

        $retentionDays = config("{$configKey}.retention_days");
        $validatedDays = self::validateInteger($retentionDays);

        if ($validatedDays === false
            || $validatedDays < RetentionDays::MIN
            || $validatedDays > RetentionDays::MAX) {
            $report->error(sprintf(
                '%s: retention_days must be an integer between %d and %d.',
                $label,
                RetentionDays::MIN,
                RetentionDays::MAX,
            ));

            return;
        }

        $report->success("{$label}: retention_days={$retentionDays}.");
    }

    private static function checkJobOptions(HealthReport $report, string $label, string $configKey, bool $hasBatchJob): void
    {
        $failed = false;

        foreach (['tries', 'timeout'] as $key) {
            $value     = config("{$configKey}.job.{$key}");
            $validated = self::validateInteger($value);

            if ($validated === false || $validated < 1) {
                $report->error("{$label}: job.{$key} must be a positive integer.");
                $failed = true;
            }
        }

        if ($hasBatchJob) {
            $batchTimeout          = config("{$configKey}.job.batch_timeout");
            $validatedBatchTimeout = self::validateInteger($batchTimeout);

            if ($validatedBatchTimeout === false || $validatedBatchTimeout < 1) {
                $report->error("{$label}: job.batch_timeout must be a positive integer.");
                $failed = true;
            }
        }

        $backoff = config("{$configKey}.job.backoff");

        if (is_string($backoff)) {
            $backoff = explode(',', $backoff);
        }

        if (! is_array($backoff) || $backoff === []) {
            $report->error("{$label}: job.backoff must contain at least one non-negative integer.");

            return;
        }

        foreach ($backoff as $value) {
            $validated = self::validateInteger($value);

            if ($validated === false || $validated < 0) {
                $report->error("{$label}: job.backoff must contain only non-negative integers.");
                $failed = true;

                break;
            }
        }

        if (! $failed) {
            $report->success("{$label}: job retry options valid.");
        }
    }

    private static function validateInteger(mixed $value): int|false
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_INT);
    }
}
