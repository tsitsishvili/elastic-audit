<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Records;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;

class HttpLogRecordTest extends TestCase
{
    public function test_record_is_what_the_indexer_sends(): void
    {
        $client = new FakeLogElasticsearchClient;
        $data   = LogDataFactory::http();

        (new HttpLogIndexer($client, 'http_write'))->bulk([$data]);

        $this->assertSame(HttpLogRecord::fromData($data), $client->bulks[0]['body'][1]);
        $this->assertSame([
            '@timestamp', 'event_id', 'schema_version', 'request_id', 'service', 'execution', 'source', 'provider',
            'event_type', 'direction', 'user_id', 'attempt', 'success', 'retention_days', 'trace', 'http', 'entity',
            'external', 'request', 'response', 'error',
        ], array_keys(HttpLogRecord::fromData($data)));
    }
}
