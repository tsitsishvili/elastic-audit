<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * The database driver: config, migrations, the database stores, health check and installer.
 */
class DatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/audit_database.php', 'audit_database');

        $this->registerStores();

        $this->app->tag([DatabaseHealthCheck::class], 'elastic-audit.health-checks');
        $this->app->tag([DatabaseInstaller::class], 'elastic-audit.installers');
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $config = [__DIR__.'/../../config/audit_database.php' => config_path('audit_database.php')];

        $this->publishes($config, 'audit-database-config');
        $this->publishes($config, 'elastic-audit-database');

        // Publish only: the host application owns when its schema changes, so nothing is loaded from the package.
        $this->publishesMigrations([__DIR__.'/../../database/migrations' => database_path('migrations')], 'audit-database-migrations');
        $this->publishesMigrations([__DIR__.'/../../database/migrations' => database_path('migrations')], 'elastic-audit-database');
    }

    /**
     * Adds the database driver to the core's store registry. callAfterResolving covers both orders: a registry
     * resolved later gets the driver on its first resolution, one already resolved gets it now.
     */
    private function registerStores(): void
    {
        $this->callAfterResolving(AuditStores::class, function (AuditStores $stores): void {
            $stores->extend(AuditStores::HTTP, 'database', fn (Container $app): DatabaseHttpLogStore => new DatabaseHttpLogStore(
                $app->make('db')->connection($app->make('config')->get('audit_database.connection')),
                (string) $app->make('config')->get('audit_database.tables.http_logs', 'audit_http_logs'),
            ));

            $stores->extend(AuditStores::ACTIVITY, 'database', fn (Container $app): DatabaseActivityLogStore => new DatabaseActivityLogStore(
                $app->make('db')->connection($app->make('config')->get('audit_database.connection')),
                (string) $app->make('config')->get('audit_database.tables.activity_logs', 'audit_activity_logs'),
            ));
        });
    }
}
