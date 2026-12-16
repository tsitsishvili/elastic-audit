<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Throwable;
use Tsitsishvili\ElasticAudit\Console\ElasticAuditHealthCommand;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Console\PruneActivityLogCommand;
use Tsitsishvili\ElasticAudit\Console\PruneHttpLogCommand;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAssets;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactionRules;
use Tsitsishvili\ElasticAudit\Http\Controllers\DashboardAssetController;
use Tsitsishvili\ElasticAudit\Http\HttpLogClientFactory;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthorizeDashboard;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Services\ActivityLogger;
use Tsitsishvili\ElasticAudit\Services\HttpLogger;
use Tsitsishvili\ElasticAudit\Services\Redactors\HttpPayloadRedactorResolver;
use Tsitsishvili\ElasticAudit\Services\Redactors\PaymentRedactor;
use Tsitsishvili\ElasticAudit\Services\Redactors\SensitiveDataRedactor;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\AuditFailureReporter;
use Tsitsishvili\ElasticAudit\Support\AuditSourceResolver;
use Tsitsishvili\ElasticAudit\Support\MetricsExclusions;

class ElasticAuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/http_logs.php', 'http_logs');
        $this->mergeConfigFrom(__DIR__.'/../config/activity_logs.php', 'activity_logs');
        $this->mergeConfigFrom(__DIR__.'/../config/elastic_audit_mcp.php', 'elastic_audit_mcp');

        $this->app->singleton(
            AuditSourceResolver::class,
            fn (Application $app): AuditSourceResolver => new AuditSourceResolver($app),
        );

        $this->app->singleton(SensitiveDataRedactor::class, fn (): SensitiveDataRedactor => new SensitiveDataRedactor(
            headers: $this->redactionRules('http_logs.redaction.headers'),
            body: $this->redactionRules('http_logs.redaction.body'),
            undecodableBodyMode: $this->undecodableBodyMode(),
            captureMaxBytes: $this->captureMaxBytes(),
            bodyHashKey: $this->bodyHashKey(),
        ));

        $this->app->singleton(PaymentRedactor::class, fn (): PaymentRedactor => new PaymentRedactor(
            headers: $this->redactionRules('http_logs.redaction.headers'),
            body: $this->redactionRules('http_logs.redaction.body'),
            undecodableBodyMode: $this->undecodableBodyMode(),
            captureMaxBytes: $this->captureMaxBytes(),
            bodyHashKey: $this->bodyHashKey(),
        ));

        $this->app->singleton(AuditFailureReporter::class, fn (Application $app): AuditFailureReporter => new AuditFailureReporter(
            $app->make(SensitiveDataRedactor::class),
        ));

        $this->app->singleton(HttpPayloadRedactorResolver::class, fn (Application $app): HttpPayloadRedactorResolver => new HttpPayloadRedactorResolver(
            defaultRedactor: $app->make(SensitiveDataRedactor::class),
            paymentRedactor: $app->make(PaymentRedactor::class),
        ));

        $this->app->singleton(HttpLogger::class, fn (Application $app): HttpLogger => new HttpLogger(
            redactor: $app->make(SensitiveDataRedactor::class),
            redactorResolver: $app->make(HttpPayloadRedactorResolver::class),
            failureReporter: $app->make(AuditFailureReporter::class),
            sourceResolver: $app->make(AuditSourceResolver::class),
        ));

        $this->app->singleton(HttpLogClientFactory::class);
        $this->app->singleton(HttpLogManager::class);
        $this->app->singleton(DashboardAssets::class);

        $this->app->singleton(ActivityLogger::class, fn (Application $app): ActivityLogger => new ActivityLogger(
            redactor: new SensitiveDataRedactor(body: $this->redactionRules('activity_logs.redaction')),
            failureReporter: $app->make(AuditFailureReporter::class),
            sourceResolver: $app->make(AuditSourceResolver::class),
        ));

        $this->registerStorageDrivers();
    }

    public function boot(): void
    {
        $this->registerAuditSourceListeners();
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'elastic-audit');
        View::composer(
            'elastic-audit::*',
            fn ($view) => $view->with(
                'elasticAuditAssets',
                $this->app->make(DashboardAssets::class)->manifest(),
            ),
        );

        $this->registerDashboardAssetRoute();
        $this->registerDashboardRoutes();
        $this->registerActivityDashboardRoutes();
        $this->registerMcpRoutes();

        if ($this->app->runningInConsole()) {
            $featurePublishes = [
                'elastic-audit-activity' => [__DIR__.'/../config/activity_logs.php' => config_path('activity_logs.php')],
                'elastic-audit-http'     => [
                    __DIR__.'/../config/http_logs.php'     => config_path('http_logs.php'),
                    __DIR__.'/../stubs/Enums/ElasticAudit' => app_path('Enums/ElasticAudit'),
                ],
                'elastic-audit-mcp' => [__DIR__.'/../config/elastic_audit_mcp.php' => config_path('elastic_audit_mcp.php')],
            ];

            foreach ($featurePublishes as $tag => $paths) {
                $this->publishes($paths, $tag);
                $this->publishes($paths, 'elastic-audit');
            }

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/elastic-audit'),
            ], 'elastic-audit-views');

            // Agent resources for applications that do not use Laravel Boost. Boost discovers
            // resources/boost itself; these copies give other agents the same guidance.
            $this->publishes([
                __DIR__.'/../resources/boost/skills/elastic-audit-development' => base_path('.ai/skills/elastic-audit-development'),
                __DIR__.'/../AGENTS.md'                                        => base_path('AGENTS.elastic-audit.md'),
            ], 'elastic-audit-ai');

            $dashboardAssets = [
                __DIR__.'/../public/vendor/elastic-audit' => public_path('vendor/elastic-audit'),
            ];

            $this->publishes($dashboardAssets, 'elastic-audit');
            $this->publishes($dashboardAssets, 'elastic-audit-assets');
        }

        $this->commands([
            PruneHttpLogCommand::class,
            PruneActivityLogCommand::class,
            ElasticAuditHealthCommand::class,
            InstallCommand::class,
        ]);
    }

    private function registerStorageDrivers(): void
    {
        // Drivers add their stores with extend() once the registry is resolved.
        $this->app->singleton(AuditStores::class, fn (Application $app): AuditStores => new AuditStores($app));

        $this->app->bind(HttpLogStore::class, fn (Application $app): HttpLogStore => $app->make(AuditStores::class)->http());
        $this->app->bind(ActivityLogStore::class, fn (Application $app): ActivityLogStore => $app->make(AuditStores::class)->activity());
    }

    /**
     * Build a RedactionRules from the 'allow'/'block' arrays under a config key.
     */
    private function redactionRules(string $configKey): RedactionRules
    {
        return new RedactionRules(
            allow: (array) config("{$configKey}.allow", []),
            block: (array) config("{$configKey}.block", []),
        );
    }

    private function undecodableBodyMode(): string
    {
        return (string) config(
            'http_logs.undecodable_body_mode',
            SensitiveDataRedactor::UNDECODABLE_MODE_METADATA,
        );
    }

    private function captureMaxBytes(): int
    {
        return (int) config(
            'http_logs.body_capture_max_bytes',
            SensitiveDataRedactor::DEFAULT_CAPTURE_MAX_BYTES,
        );
    }

    /**
     * HMAC key for raw-body hashes, derived from APP_KEY so the application
     * key itself is never used for anything but encryption.
     */
    private function bodyHashKey(): ?string
    {
        $appKey = (string) config('app.key');

        return $appKey === '' ? null : hash_hmac('sha256', 'elastic-audit.body-hash', $appKey);
    }

    private function registerAuditSourceListeners(): void
    {
        $events = $this->app->make('events');

        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            try {
                $name = (string) $event->job->resolveName();
            } catch (Throwable) {
                $name = $event->job::class;
            }

            $this->app->make(AuditSourceResolver::class)->enterQueueJob($name);
        });

        $leaveQueueJob = function (): void {
            $this->app->make(AuditSourceResolver::class)
                ->leaveQueueJob();
        };

        $events->listen(JobProcessed::class, $leaveQueueJob);
        $events->listen(JobExceptionOccurred::class, $leaveQueueJob);
        $events->listen(JobTimedOut::class, $leaveQueueJob);

        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            $this->app->make(AuditSourceResolver::class)
                ->enterConsoleCommand($event->command);
        });

        $events->listen(CommandFinished::class, function (): void {
            $this->app->make(AuditSourceResolver::class)
                ->leaveConsoleCommand();
        });

        // A scheduled command runs in its own Artisan process and is attributed
        // there as a console command; this covers closures and job callbacks,
        // which run inside schedule:run.
        $events->listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            $this->app->make(AuditSourceResolver::class)
                ->enterScheduledTask($event->task);
        });

        $leaveScheduledTask = function (ScheduledTaskFinished|ScheduledTaskFailed $event): void {
            $this->app->make(AuditSourceResolver::class)
                ->leaveScheduledTask($event->task);
        };

        $events->listen(ScheduledTaskFinished::class, $leaveScheduledTask);
        $events->listen(ScheduledTaskFailed::class, $leaveScheduledTask);
    }

    private function registerDashboardAssetRoute(): void
    {
        $httpDashboardEnabled     = (bool) ($this->app['config']['http_logs']['dashboard']['enabled'] ?? false);
        $activityDashboardEnabled = (bool) ($this->app['config']['activity_logs']['dashboard']['enabled'] ?? false);
        $metricsDashboardEnabled  = (bool) ($this->app['config']['elastic_audit_metrics']['dashboard']['enabled'] ?? false);

        if (! $httpDashboardEnabled && ! $activityDashboardEnabled && ! $metricsDashboardEnabled) {
            return;
        }

        Route::get('vendor/elastic-audit/{asset}', DashboardAssetController::class)
            ->where('asset', '.+')
            ->name('elastic-audit.assets');
    }

    private function registerDashboardRoutes(): void
    {
        $dashboard = $this->app['config']['http_logs']['dashboard'] ?? [];

        if (! (bool) ($dashboard['enabled'] ?? false)) {
            return;
        }

        Route::group([
            'prefix'     => $this->composeDashboardPrefix($dashboard, 'http-logs'),
            'middleware' => array_merge((array) ($dashboard['middleware'] ?? ['web']), [AuthorizeDashboard::class]),
            'as'         => 'http-logs.',
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../routes/dashboard.php');
        });
    }

    private function registerActivityDashboardRoutes(): void
    {
        $dashboard = $this->app['config']['activity_logs']['dashboard'] ?? [];

        if (! (bool) ($dashboard['enabled'] ?? false)) {
            return;
        }

        Route::group([
            'prefix'     => $this->composeDashboardPrefix($dashboard, 'activity'),
            'middleware' => array_merge((array) ($dashboard['middleware'] ?? ['web']), [AuthorizeDashboard::class]),
            'as'         => 'activity-logs.',
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../routes/activity_dashboard.php');
        });
    }

    private function registerMcpRoutes(): void
    {
        if (! (bool) config('elastic_audit_mcp.enabled', false) || ! ElasticAuditMcp::laravelMcpSupported()) {
            return;
        }

        // Mcp::web() also registers the GET and DELETE routes, so the middleware wraps the whole group.
        Route::middleware((array) config('elastic_audit_mcp.middleware'))->group(
            fn () => Mcp::web(
                trim((string) config('elastic_audit_mcp.path', 'mcp/elastic-audit'), '/'),
                ElasticAuditServer::class,
            ),
        );
    }

    /**
     * Build the route group prefix from an optional shared group segment and the
     * dashboard's own subpath. Shared with the metrics exclusion rules so the
     * dashboards keep excluding themselves whatever prefix they are mounted on.
     */
    private function composeDashboardPrefix(array $dashboard, string $defaultPath): string
    {
        return MetricsExclusions::dashboardPrefix($dashboard, $defaultPath);
    }
}
