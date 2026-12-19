<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * Lets an Elasticsearch-only command stand down when its subsystem is stored elsewhere.
 * Reads the configured driver name only; it never resolves a store.
 *
 * @mixin Command
 */
trait ChecksStorageDriver
{
    /**
     * Prints the skip line and returns true when the subsystem's driver is not Elasticsearch.
     *
     * @param  string  $subsystem  An AuditStores constant.
     * @param  string  $label  "HTTP logs" or "Activity logs".
     * @param  string  $nothingTo  What there is none of: "index to create" or "index to roll over".
     */
    private function skipsOtherDriver(string $subsystem, string $label, string $nothingTo): bool
    {
        $driver = $this->laravel->make(AuditStores::class)->driver($subsystem);

        if ($driver === 'elasticsearch') {
            return false;
        }

        $this->info("{$label} are stored with the [{$driver}] driver, so there is no Elasticsearch {$nothingTo}.");

        return true;
    }
}
