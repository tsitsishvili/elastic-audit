<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

class RolloverHttpLogIndexCommand extends RolloverIndexCommand
{
    use ChecksStorageDriver;

    protected $signature = 'http-logs:rollover';

    protected $description = 'Roll over the HTTP logs Elasticsearch write alias when configured lifecycle conditions match.';

    protected string $configKey = 'http_logs';

    public function handle(LogElasticsearchClientInterface $client): int
    {
        if ($this->skipsOtherDriver(AuditStores::HTTP, 'HTTP logs', 'index to roll over')) {
            return self::SUCCESS;
        }

        return parent::handle($client);
    }
}
