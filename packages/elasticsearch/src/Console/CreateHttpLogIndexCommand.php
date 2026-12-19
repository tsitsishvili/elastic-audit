<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\HttpLogMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

class CreateHttpLogIndexCommand extends CreateIndexCommand
{
    use ChecksStorageDriver;

    protected $signature = 'http-logs:create-index';

    protected $description = 'Create the third-party HTTP logs Elasticsearch index and aliases.';

    protected string $configKey = 'http_logs';

    protected string $subject = 'HTTP logs';

    public function handle(LogElasticsearchClientInterface $client): int
    {
        if ($this->skipsOtherDriver(AuditStores::HTTP, 'HTTP logs', 'index to create')) {
            return self::SUCCESS;
        }

        return parent::handle($client);
    }

    protected function mappings(): array
    {
        return HttpLogMapping::get();
    }
}
