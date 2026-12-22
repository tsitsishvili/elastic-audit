<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchHttpLogStore;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchJson;
use Tsitsishvili\ElasticAudit\Testing\Contracts\HttpLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Integration\Concerns\UsesElasticsearchContractIndex;

#[Group('integration')]
final class ElasticsearchHttpLogStoreContractTest extends HttpLogStoreContractTest
{
    use UsesElasticsearchContractIndex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpElasticsearchIndex(AuditStores::HTTP, 'http-logs:create-index');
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
        // The record holds a body two levels down. Elasticsearch refuses a document one level deeper than this.
        $payload = new RedactedHttpPayload(['accept' => ['application/json']], self::body(ElasticsearchJson::MAX_DEPTH - 2), null, null, false);
        $deepest = LogDataFactory::http(['request' => $payload, 'response' => $payload]);
        $other   = LogDataFactory::http();

        $this->store()->writeMany([$other, $deepest]);
        $this->store()->write($deepest);
        $this->afterWrite();

        $record = HttpLogRecord::fromData($deepest) + ['_id' => $deepest->eventId];
        $found  = $this->store()->search([]);
        $hits   = array_column($found['hits'], null, 'event_id');

        // Compared with ===, because a failed assertSame() would print both.
        $this->assertTrue($record === $this->store()->find($deepest->eventId), 'The deepest record did not read back as written.');
        $this->assertSame(2, $found['total']);
        $this->assertArrayHasKey($other->eventId, $hits);
        $this->assertTrue($record === ($hits[$deepest->eventId] ?? null), 'The page did not hold the deepest record as written.');
    }

    public function test_a_record_elasticsearch_cannot_hold_is_stored_without_those_parts_and_the_batch_is_stored(): void
    {
        $headers = ['accept' => ['application/json']];
        $before  = LogDataFactory::http();
        $tooDeep = LogDataFactory::http([
            'requestId' => 'req-too-deep',
            'request'   => new RedactedHttpPayload($headers, self::body(ElasticsearchJson::MAX_DEPTH - 1), '[[[', 'sha256:abc', false),
        ]);
        $numbers = LogDataFactory::http([
            'requestId' => 'req-numbers',
            'response'  => new RedactedHttpPayload($headers, ['amount' => INF, 'rates' => [NAN, -INF, 2.0]], null, null, false),
        ]);
        $after = LogDataFactory::http();

        $this->store()->writeMany([$before, $tooDeep, $numbers, $after]);
        $this->afterWrite();

        // The records written with them are whole.
        $this->assertSame(HttpLogRecord::fromData($before) + ['_id' => $before->eventId], $this->store()->find($before->eventId));
        $this->assertSame(HttpLogRecord::fromData($after) + ['_id' => $after->eventId], $this->store()->find($after->eventId));
        $this->assertSame(4, $this->store()->search([])['total']);

        // Theirs keep every field, so filters still find them.
        $this->assertSame([$tooDeep->eventId], array_column($this->store()->search(['request_id' => 'req-too-deep'])['hits'], 'event_id'));
        $this->assertSame([$numbers->eventId], array_column($this->store()->search(['request_id' => 'req-numbers'])['hits'], 'event_id'));

        $expected                     = HttpLogRecord::fromData($numbers);
        $expected['response']['body'] = ['amount' => 'INF', 'rates' => ['NAN', '-INF', 2.0]];

        $this->assertSame($expected + ['_id' => $numbers->eventId], $this->store()->find($numbers->eventId));

        // The record, its request and 62 levels of the body are kept, and everything beside the body.
        $found  = $this->store()->find($tooDeep->eventId);
        $levels = 2;
        $value  = $found['request']['body'] ?? null;

        while (is_array($value)) {
            $levels++;
            $value = $value['next'] ?? null;
        }

        $this->assertSame(64, $levels);
        $this->assertSame('[removed by elastic-audit: nested more than 64 levels deep]', $value);

        $expected = HttpLogRecord::fromData($tooDeep);

        unset($expected['request']['body'], $found['request']['body']);

        $this->assertSame($expected + ['_id' => $tooDeep->eventId], $found);
    }

    protected static function driverProviders(): array
    {
        return [ElasticsearchServiceProvider::class];
    }

    protected function store(): HttpLogStore
    {
        $store = $this->app->make(HttpLogStore::class);

        $this->assertInstanceOf(ElasticsearchHttpLogStore::class, $store);

        return $store;
    }

    protected function afterWrite(): void
    {
        $this->refreshElasticsearchIndex();
    }

    /**
     * A body of $levels arrays, each the `next` of the one around it.
     *
     * @return array<string, mixed>
     */
    private static function body(int $levels): array
    {
        $body = ['ok' => true];

        for ($level = 1; $level < $levels; $level++) {
            $body = ['next' => $body];
        }

        return $body;
    }
}
