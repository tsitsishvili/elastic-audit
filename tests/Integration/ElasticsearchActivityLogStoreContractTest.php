<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchActivityLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchJson;
use Tsitsishvili\ElasticAudit\Testing\Contracts\ActivityLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Integration\Concerns\UsesElasticsearchContractIndex;

#[Group('integration')]
final class ElasticsearchActivityLogStoreContractTest extends ActivityLogStoreContractTest
{
    use UsesElasticsearchContractIndex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpElasticsearchIndex(AuditStores::ACTIVITY, 'activity-logs:create-index');
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownElasticsearchIndex();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_deepest_record_elasticsearch_takes_reads_back_as_written(): void
    {
        // The record holds a changed value three levels down. Elasticsearch refuses a document one level deeper than this.
        $value = ['ok' => true];

        for ($level = 1; $level < ElasticsearchJson::MAX_DEPTH - 3; $level++) {
            $value = ['next' => $value];
        }

        $deepest = LogDataFactory::activity(['changes' => ['settings' => ['old' => null, 'new' => $value]]]);
        $other   = LogDataFactory::activity();

        $this->store()->writeMany([$other, $deepest]);
        $this->afterWrite();

        $record = ActivityLogRecord::fromData($deepest) + ['_id' => $deepest->eventId];
        $found  = $this->store()->search([]);
        $hits   = array_column($found['hits'], null, 'event_id');

        // Compared with ===, because a failed assertSame() would print both.
        $this->assertTrue($record === $this->store()->find($deepest->eventId), 'The deepest record did not read back as written.');
        $this->assertSame(2, $found['total']);
        $this->assertArrayHasKey($other->eventId, $hits);
        $this->assertTrue($record === ($hits[$deepest->eventId] ?? null), 'The page did not hold the deepest record as written.');
    }

    public function test_a_record_json_cannot_hold_is_stored_without_those_parts_and_the_batch_is_stored(): void
    {
        $before  = LogDataFactory::activity();
        $numbers = LogDataFactory::activity([
            'action'   => 'rate.updated',
            'changes'  => ['rate' => ['old' => 1.5, 'new' => NAN]],
            'metadata' => ['ratio' => INF, 'floor' => -INF],
        ]);
        $after = LogDataFactory::activity();

        $this->store()->writeMany([$before, $numbers, $after]);
        $this->afterWrite();

        $this->assertSame(ActivityLogRecord::fromData($before) + ['_id' => $before->eventId], $this->store()->find($before->eventId));
        $this->assertSame(ActivityLogRecord::fromData($after) + ['_id' => $after->eventId], $this->store()->find($after->eventId));

        // The record keeps every field, so filters still find it.
        $this->assertSame([$numbers->eventId], array_column($this->store()->search(['action' => 'rate.updated'])['hits'], 'event_id'));

        $expected             = ActivityLogRecord::fromData($numbers);
        $expected['changes']  = ['rate' => ['old' => 1.5, 'new' => 'NAN']];
        $expected['metadata'] = ['ratio' => 'INF', 'floor' => '-INF'];

        $this->assertSame($expected + ['_id' => $numbers->eventId], $this->store()->find($numbers->eventId));
    }

    protected static function driverProviders(): array
    {
        return [ElasticsearchServiceProvider::class];
    }

    protected function store(): ActivityLogStore
    {
        $store = $this->app->make(ActivityLogStore::class);

        $this->assertInstanceOf(ElasticsearchActivityLogStore::class, $store);

        return $store;
    }

    protected function afterWrite(): void
    {
        $this->refreshElasticsearchIndex();
    }
}
