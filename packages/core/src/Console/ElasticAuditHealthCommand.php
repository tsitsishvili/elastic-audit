<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Laravel\Mcp\Server;
use Tsitsishvili\ElasticAudit\Contracts\EntityTypeContract;
use Tsitsishvili\ElasticAudit\Contracts\EventTypeContract;
use Tsitsishvili\ElasticAudit\Contracts\HealthCheck;
use Tsitsishvili\ElasticAudit\Contracts\ProviderContract;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\UnknownStoreDriver;
use Tsitsishvili\ElasticAudit\Support\HealthReport;
use Tsitsishvili\ElasticAudit\Support\QueuedSubsystemHealth;

class ElasticAuditHealthCommand extends Command
{
    private const DEFAULT_APP_NAME = 'Laravel';

    protected $signature = 'elastic-audit:health
        {--all : Check aliases even for disabled subsystems}
        {--json : Emit one machine-readable JSON result}';

    protected $description = 'Check source identity, retention, enums, queue configuration, and each storage driver in use (connection, schema, lifecycle).';

    public function handle(AuditStores $stores): int
    {
        $jsonOutput = (bool) $this->option('json');
        $report     = new HealthReport($jsonOutput ? null : function (string $status, string $message): void {
            match ($status) {
                'ok'    => $this->info($message),
                'error' => $this->error($message),
                default => $this->line($message),
            };
        });

        $this->checkServiceIdentity($report);

        $httpEnabled = (bool) config('http_logs.enabled', false);
        $this->checkSubsystem($report, $stores, 'HTTP logs', AuditStores::HTTP, $httpEnabled);
        $this->checkSubsystem($report, $stores, 'Activity logs', AuditStores::ACTIVITY, (bool) config('activity_logs.enabled', true));

        $this->checkHttpEnums($report, $httpEnabled);
        $this->checkHttpCaptureOptions($report, $httpEnabled);
        $this->checkMcp($report);

        $all = (bool) $this->option('all');

        /** @var HealthCheck $check */
        foreach ($this->laravel->tagged('elastic-audit.health-checks') as $check) {
            $check->run($report, $all);
        }

        if ($jsonOutput) {
            $this->output->writeln((string) json_encode(
                [
                    'ok'     => ! $report->failed(),
                    'checks' => $report->checks(),
                ],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
        }

        return $report->failed() ? self::FAILURE : self::SUCCESS;
    }

    private function checkServiceIdentity(HealthReport $report): void
    {
        $name = config('app.name');

        if (! is_string($name) || trim($name) === '') {
            $report->error('Service identity: app.name must be a non-empty string.');

            return;
        }

        $environment = config('app.env');

        if ($environment !== null
            && (! is_string($environment) || trim($environment) === '')) {
            $report->error('Service identity: app.env must be null or a non-empty string.');

            return;
        }

        $suffix = is_string($environment) ? ", environment={$environment}" : '';
        $report->success("Service identity: name={$name}{$suffix}.");

        // Not an error: a single-application install is free to keep the framework
        // default. It only breaks source attribution once aliases are shared, which
        // this command cannot detect from the local configuration.
        if (trim($name) === self::DEFAULT_APP_NAME) {
            $report->info(
                'Service identity: app.name is still the framework default "'.self::DEFAULT_APP_NAME.'". '
                .'Set a stable, unique APP_NAME in every application writing to shared aliases.'
            );
        }
    }

    /**
     * The storage-independent checks of HTTP or activity logs. The storage
     * driver's own health check covers where the logs are written.
     */
    private function checkSubsystem(
        HealthReport $report,
        AuditStores $stores,
        string $label,
        string $subsystem,
        bool $enabled,
    ): void {
        if (! $enabled) {
            return;
        }

        // Only asks whether a package registered the driver; it never resolves the store.
        $driver = $stores->driver($subsystem);

        if ($stores->has($subsystem, $driver)) {
            $report->success("{$label}: driver={$driver}.");
        } else {
            $report->error(UnknownStoreDriver::for($subsystem, $driver)->getMessage());
        }

        QueuedSubsystemHealth::check($report, $label, $subsystem, (string) config("{$subsystem}.queue", 'default'));
    }

    private function validateInteger(mixed $value): int|false
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_INT);
    }

    private function checkHttpEnums(HealthReport $report, bool $enabled): void
    {
        if (! $enabled) {
            return;
        }

        $checks = [
            'provider'    => ProviderContract::class,
            'event_type'  => EventTypeContract::class,
            'entity_type' => EntityTypeContract::class,
        ];

        foreach ($checks as $key => $contract) {
            $class = config("http_logs.enums.{$key}");

            if (! $this->isBackedEnumContract($class, $contract)) {
                $report->error("HTTP logs: enums.{$key} must be a string-backed enum implementing {$contract}.");

                continue;
            }

            $report->success("HTTP logs: enums.{$key}={$class}.");
        }
    }

    private function checkHttpCaptureOptions(HealthReport $report, bool $enabled): void
    {
        if (! $enabled) {
            return;
        }

        $failed     = false;
        $sampleRate = config('http_logs.sample_rate');

        if (! is_numeric($sampleRate)
            || ! is_finite((float) $sampleRate)
            || (float) $sampleRate < 0.0
            || (float) $sampleRate > 1.0) {
            $report->error('HTTP logs: sample_rate must be a number between 0.0 and 1.0.');
            $failed = true;
        }

        $sizes = [];

        foreach (['body_preview_bytes', 'body_max_bytes', 'body_capture_max_bytes'] as $key) {
            $value     = config("http_logs.{$key}");
            $validated = $this->validateInteger($value);

            if ($validated === false || $validated < 0) {
                $report->error("HTTP logs: {$key} must be a non-negative integer.");
                $failed = true;

                continue;
            }

            $sizes[$key] = $validated;
        }

        if (count($sizes) === 3
            && ($sizes['body_preview_bytes'] > $sizes['body_max_bytes']
                || $sizes['body_max_bytes'] > $sizes['body_capture_max_bytes'])) {
            $report->error('HTTP logs: body byte limits must satisfy preview <= max <= capture.');
            $failed = true;
        }

        foreach (['undecodable_body_mode', 'payment_body_mode'] as $key) {
            if (! in_array(config("http_logs.{$key}"), ['metadata', 'preview'], true)) {
                $report->error("HTTP logs: {$key} must be metadata or preview.");
                $failed = true;
            }
        }

        if (! $failed) {
            $report->success('HTTP logs: capture and redaction options valid.');
        }
    }

    /**
     * @param  class-string  $contract
     */
    private function isBackedEnumContract(mixed $class, string $contract): bool
    {
        if (! is_string($class)
            || ! enum_exists($class)
            || ! is_subclass_of($class, \BackedEnum::class)
            || ! is_subclass_of($class, $contract)) {
            return false;
        }

        return (new \ReflectionEnum($class))->getBackingType()?->getName() === 'string';
    }

    private function checkMcp(HealthReport $report): void
    {
        if (! (bool) config('elastic_audit_mcp.enabled', false)) {
            return;
        }

        if (! class_exists(Server::class)) {
            $report->error('MCP: enabled but laravel/mcp is not installed. Run composer require laravel/mcp.');

            return;
        }

        if (! ElasticAuditMcp::laravelMcpSupported()) {
            $report->error('MCP: enabled but the installed laravel/mcp version is not supported. Run composer require laravel/mcp:^1.3.');

            return;
        }

        $auth = ElasticAuditMcp::routeAuth();

        foreach ($auth['problems'] as $problem) {
            $report->error("MCP: {$problem}");
        }

        if ($auth['problems'] !== []) {
            return;
        }

        if ($auth['guards'] === []) {
            $report->info('MCP: elastic_audit_mcp.middleware has no auth middleware, so only ElasticAuditMcp::auth() decides who gets in.');
        }

        $report->success(
            'MCP: server registered at /'.trim((string) config('elastic_audit_mcp.path', 'mcp/elastic-audit'), '/')
            .($auth['guards'] === [] ? '' : ' (auth guard: '.implode(', ', $auth['guards']).')').'.',
        );
    }
}
