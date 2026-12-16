<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;

class PruneHttpLogCommand extends Command
{
    protected $signature = 'http-logs:prune';

    protected $description = 'Delete third-party HTTP log documents older than their retention_days value.';

    public function handle(): int
    {
        try {
            $deleted = $this->laravel->make(HttpLogStore::class)->prune();
        } catch (Throwable $e) {
            $this->error("Failed to prune HTTP logs: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} records.");

        return self::SUCCESS;
    }
}
