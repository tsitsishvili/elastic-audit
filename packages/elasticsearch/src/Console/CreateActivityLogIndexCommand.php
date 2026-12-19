<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ActivityLogMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

class CreateActivityLogIndexCommand extends CreateIndexCommand
{
    use ChecksStorageDriver;

    protected $signature = 'activity-logs:create-index';

    protected $description = 'Create the activity logs Elasticsearch index and aliases.';

    protected string $configKey = 'activity_logs';

    protected string $subject = 'activity logs';

    public function handle(LogElasticsearchClientInterface $client): int
    {
        if ($this->skipsOtherDriver(AuditStores::ACTIVITY, 'Activity logs', 'index to create')) {
            return self::SUCCESS;
        }

        return parent::handle($client);
    }

    protected function mappings(): array
    {
        return ActivityLogMapping::get();
    }
}
