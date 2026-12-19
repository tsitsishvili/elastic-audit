<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Throwable;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;

use function Laravel\Prompts\confirm;

/**
 * The database part of elastic-audit:install. The command publishes the config and migrations (tag
 * elastic-audit-database); this runs the migrations when the developer agrees, and otherwise leaves them as a command.
 */
final class DatabaseInstaller implements StorageInstaller
{
    /**
     * Run the migrations when the run is interactive and the developer agrees; false only when they did not run.
     *
     * @param  list<string>  $features
     */
    public function setUp(InstallCommand $command, array $features): bool
    {
        if (! $command->isInteractive() || ! confirm('Run php artisan migrate now?')) {
            $command->leaveCommands(['migrate']);

            return true;
        }

        // migrate throws on a real failure (no connection, bad credentials, an SQL error) and returns non-zero only
        // when it was not confirmed. Laravel's messages here carry no password, as with php artisan migrate itself.
        try {
            $migrated = $command->call('migrate') === InstallCommand::SUCCESS;
        } catch (Throwable $e) {
            $command->error($e->getMessage());
            $command->error('Stopped the database steps. Fix the error above, then run the commands listed below.');
            $command->leaveCommands(['migrate']);

            return false;
        }

        if (! $migrated) {
            $command->warn('Migrations did not run.');
            $command->leaveCommands(['migrate']);

            return false;
        }

        $command->runHealth();

        return true;
    }

    public function driver(): string
    {
        return 'database';
    }

    public function label(): string
    {
        return 'Database';
    }

    /**
     * Nothing to ask: the audit tables use the default connection unless AUDIT_DB_CONNECTION names another.
     *
     * @return array<string, string>
     */
    public function environment(InstallCommand $command): array
    {
        return [];
    }
}
