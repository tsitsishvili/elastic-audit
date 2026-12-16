<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

class ActivityLogIndexer
{
    public function __construct(
        private readonly LogElasticsearchClientInterface $client,
        private readonly string $writeAlias,
    ) {}

    public function index(ActivityLogData $data): void
    {
        $this->client->index([
            'index' => $this->writeAlias,
            'id'    => $data->eventId,
            'body'  => ActivityLogRecord::fromData($data),
        ]);
    }

    /**
     * @param  iterable<ActivityLogData>  $items
     */
    public function bulk(iterable $items): void
    {
        $body = [];

        foreach ($items as $data) {
            $body[] = ['index' => ['_index' => $this->writeAlias, '_id' => $data->eventId]];
            $body[] = ActivityLogRecord::fromData($data);
        }

        if ($body === []) {
            return;
        }

        $this->client->bulk(['body' => $body]);
    }
}
