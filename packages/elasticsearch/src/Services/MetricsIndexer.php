<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

class MetricsIndexer
{
    public function __construct(
        private readonly LogElasticsearchClientInterface $client,
        private readonly string $writeAlias,
    ) {}

    /** @param iterable<MetricData> $items */
    public function bulk(iterable $items): void
    {
        $body = [];

        foreach ($items as $data) {
            $body[] = ['index' => ['_index' => $this->writeAlias, '_id' => $data->eventId]];
            $body[] = MetricRecord::fromData($data);
        }

        if ($body !== []) {
            $this->client->bulk(['body' => $body]);
        }
    }
}
