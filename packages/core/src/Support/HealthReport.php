<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Closure;

/**
 * Collects the results of elastic-audit:health, in the order they are recorded.
 */
final class HealthReport
{
    /** @var list<array{status: 'ok'|'error'|'info', message: string}> */
    private array $checks = [];

    private bool $failed = false;

    /**
     * @param  null|Closure(string $status, string $message): void  $printer  called as each check is recorded
     */
    public function __construct(private readonly ?Closure $printer = null) {}

    public function success(string $message): void
    {
        $this->record('ok', $message);
    }

    public function error(string $message): void
    {
        $this->failed = true;

        $this->record('error', $message);
    }

    public function info(string $message): void
    {
        $this->record('info', $message);
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * @return list<array{status: 'ok'|'error'|'info', message: string}>
     */
    public function checks(): array
    {
        return $this->checks;
    }

    /**
     * @param  'ok'|'error'|'info'  $status
     */
    private function record(string $status, string $message): void
    {
        $this->checks[] = [
            'status'  => $status,
            'message' => $message,
        ];

        if ($this->printer !== null) {
            ($this->printer)($status, $message);
        }
    }
}
