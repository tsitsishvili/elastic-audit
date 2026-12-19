<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

class RolloverActivityLogIndexCommand extends RolloverIndexCommand
{
    use ChecksStorageDriver;

    protected $signature = 'activity-logs:rollover';

    protected $description = 'Roll over the activity logs Elasticsearch write alias when configured lifecycle conditions match.';

    protected string $configKey = 'activity_logs';

    public function handle(LogElasticsearchClientInterface $client): int
    {
        if ($this->skipsOtherDriver(AuditStores::ACTIVITY, 'Activity logs', 'index to roll over')) {
            return self::SUCCESS;
        }

        return parent::handle($client);
    }
}
