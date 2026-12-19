<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

class HttpLogIndexer
{
    public function __construct(
        private readonly LogElasticsearchClientInterface $client,
        private readonly string $writeAlias,
    ) {}

    public function index(HttpLogData $data, int $attempt = 1): void
    {
        // The optional argument is retained for existing callers. HTTP-attempt
        // state belongs to the immutable DTO, so queue retries cannot overwrite it.
        $this->client->index([
            'index' => $this->writeAlias,
            'id'    => $data->eventId,
            'body'  => HttpLogRecord::fromData($data),
        ]);
    }

    /**
     * @param  iterable<HttpLogData>  $items
     */
    public function bulk(iterable $items): void
    {
        $body = [];

        foreach ($items as $data) {
            $body[] = ['index' => ['_index' => $this->writeAlias, '_id' => $data->eventId]];
            $body[] = HttpLogRecord::fromData($data);
        }

        if ($body === []) {
            return;
        }

        $this->client->bulk(['body' => $body]);
    }
}
