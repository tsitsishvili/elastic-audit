<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

final class ProfileIndexer
{
    public function __construct(
        private readonly LogElasticsearchClientInterface $client,
        private readonly string $writeAlias,
    ) {}

    public function index(ProfileData $data): void
    {
        $this->client->index([
            'index' => $this->writeAlias,
            'id'    => $data->profileId,
            'body'  => ProfileRecord::fromData($data),
        ]);
    }
}
