<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Records;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;

class ActivityLogRecordTest extends TestCase
{
    public function test_record_is_what_the_indexer_sends(): void
    {
        $client = new FakeLogElasticsearchClient;
        $data   = LogDataFactory::activity();

        (new ActivityLogIndexer($client, 'activity_write'))->bulk([$data]);

        $this->assertSame(ActivityLogRecord::fromData($data), $client->bulks[0]['body'][1]);
        $this->assertSame([
            '@timestamp', 'event_id', 'schema_version', 'request_id', 'service',
            'execution', 'source', 'trace', 'actor', 'action', 'entity', 'changes', 'metadata', 'success', 'error', 'retention_days',
        ], array_keys(ActivityLogRecord::fromData($data)));
    }
}
