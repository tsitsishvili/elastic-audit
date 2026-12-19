<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;

class PruneActivityLogCommand extends Command
{
    protected $signature = 'activity-logs:prune';

    protected $description = 'Delete activity log documents older than their retention_days value.';

    public function handle(): int
    {
        try {
            $deleted = $this->laravel->make(ActivityLogStore::class)->prune();
        } catch (Throwable $e) {
            $this->error("Failed to prune Activity logs: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} records.");

        return self::SUCCESS;
    }
}
