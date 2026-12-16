<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Contracts;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * The behaviour every ActivityLogStore driver shares. A driver's runner extends this suite, returns its store from
 * store(), and makes written or deleted records visible to reads in afterWrite().
 */
abstract class ActivityLogStoreContractTest extends TestCase
{
    public function test_written_record_reads_back_identically(): void
    {
        // Metadata keys out of alphabetical order and a float with a zero fraction; the changes nest `old` before `new`.
        $data = LogDataFactory::activity(['metadata' => ['ip' => '127.0.0.1', 'amount' => 2.0, 'channel' => 'web']]);

        $this->store()->write($data);
        $this->afterWrite();

        // assertSame: the record comes back as written, keys in the same order at every level and values of the same type.
        $this->assertSame(
            ActivityLogRecord::fromData($data) + ['_id' => $data->eventId],
            $this->store()->find($data->eventId),
        );
    }

    public function test_rewriting_an_event_id_keeps_one_record(): void
    {
        $first = LogDataFactory::activity(['metadata' => ['attempt' => 1]]);

        $this->store()->write($first);
        $this->store()->write(LogDataFactory::activity(['eventId' => $first->eventId, 'metadata' => ['attempt' => 2]]));
        $this->afterWrite();

        $result = $this->store()->search([]);

        $this->assertSame(1, $result['total']);
        $this->assertSame(['attempt' => 2], $result['hits'][0]['metadata']);
    }

    public function test_write_many_with_a_repeated_event_id_keeps_the_last(): void
    {
        $first = LogDataFactory::activity(['metadata' => ['attempt' => 1]]);

        $this->store()->writeMany([
            $first,
            LogDataFactory::activity(['eventId' => $first->eventId, 'metadata' => ['attempt' => 2]]),
        ]);
        $this->afterWrite();

        $result = $this->store()->search([]);

        $this->assertSame(1, $result['total']);
        $this->assertSame(['attempt' => 2], $result['hits'][0]['metadata']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $kept  Factory overrides for the row the filters keep.
     * @param  array<string, mixed>  $dropped  Factory overrides for the row they drop.
     */
    #[DataProvider('filters')]
    public function test_each_filter_narrows_the_results(array $filters, array $kept, array $dropped): void
    {
        $match = LogDataFactory::activity($kept);

        $this->writeAll($match, LogDataFactory::activity($dropped));

        $this->assertSame(2, $this->store()->search([])['total']);

        $result = $this->store()->search($filters);

        $this->assertSame(1, $result['total']);
        $this->assertSame([$match->eventId], $this->eventIds($result['hits']));
    }

    /**
     * One case per activity filter key: the filters, then the overrides of the row they keep and of the row they drop.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}>
     */
    public static function filters(): iterable
    {
        yield 'action' => [['action' => 'order.paid'], ['action' => 'order.paid'], []];

        yield 'actor_type' => [['actor_type' => 'system'], ['actorType' => 'system'], []];

        yield 'actor_id' => [['actor_id' => '7'], ['actorId' => 7], []];

        yield 'entity_type' => [['entity_type' => 'invoice'], ['entityType' => 'invoice'], []];

        yield 'entity_id' => [['entity_id' => '999'], ['entityId' => '999'], []];

        yield 'request_id' => [['request_id' => 'req-999'], ['requestId' => 'req-999'], []];

        yield 'trace_id' => [
            ['trace_id' => '0af7651916cd43dd8448eb211c80319c'],
            ['traceId' => '0af7651916cd43dd8448eb211c80319c'],
            [],
        ];

        yield 'service' => [['service' => 'billing-api'], ['source' => LogDataFactory::source(serviceName: 'billing-api')], []];

        yield 'execution_type' => [['execution_type' => 'queue'], ['source' => LogDataFactory::source(executionType: 'queue')], []];

        yield 'execution_name' => [
            ['execution_name' => 'orders.sync'],
            ['source' => LogDataFactory::source(executionName: 'orders.sync')],
            [],
        ];

        yield 'success (false)' => [['success' => '0'], ['success' => false], []];

        yield 'success (true)' => [['success' => '1'], [], ['success' => false]];

        // The MCP tools pass validated booleans rather than query-string text.
        yield 'success (native false)' => [['success' => false], ['success' => false], []];

        yield 'success (native true)' => [['success' => true], [], ['success' => false]];

        yield 'exclude_action_prefix' => [['exclude_action_prefix' => 'internal.'], [], ['action' => 'internal.ping']];

        yield 'from' => [
            ['from' => '2026-12-16T10:00'],
            ['timestamp' => '2026-12-16T11:00:00.000Z'],
            ['timestamp' => '2026-12-16T09:00:00.000Z'],
        ];

        yield 'to' => [
            ['to' => '2026-12-16T10:00'],
            ['timestamp' => '2026-12-16T09:00:00.000Z'],
            ['timestamp' => '2026-12-16T11:00:00.000Z'],
        ];

        // A `to` that stops at the minute covers that whole minute.
        yield 'to (minute precision)' => [
            ['to' => '2026-12-16T10:00'],
            ['timestamp' => '2026-12-16T10:00:30.000Z'],
            ['timestamp' => '2026-12-16T10:01:00.000Z'],
        ];

        // 14:00 in Tbilisi (UTC+4) is 10:00Z. Read as UTC, the same bound would keep both rows.
        yield 'timezone' => [
            ['to' => '2026-12-16T14:00', 'timezone' => 'Asia/Tbilisi'],
            ['timestamp' => '2026-12-16T09:30:00.000Z'],
            ['timestamp' => '2026-12-16T12:30:00.000Z'],
        ];

        // The offset in the value wins over the timezone filter: 14:00+04:00 is 10:00Z, 14:00 in New York is 19:00Z.
        yield 'from (with an offset)' => [
            ['from' => '2026-12-16T14:00:00.000+04:00', 'timezone' => 'America/New_York'],
            ['timestamp' => '2026-12-16T10:00:00.000Z'],
            ['timestamp' => '2026-12-16T09:59:59.999Z'],
        ];

        // Elasticsearch rounds a `to` up over the units it leaves out, with an offset or without, so a bound
        // without milliseconds covers the whole second. The dashboard's preset ranges send this form.
        yield 'to (with an offset, no milliseconds)' => [
            ['to' => '2026-12-16T14:00:00+04:00', 'timezone' => 'America/New_York'],
            ['timestamp' => '2026-12-16T10:00:00.500Z'],
            ['timestamp' => '2026-12-16T10:00:01.000Z'],
        ];
    }

    public function test_empty_filter_values_are_ignored(): void
    {
        $this->writeAll(
            LogDataFactory::activity(),
            LogDataFactory::activity(['action' => 'internal.ping', 'actorType' => 'system', 'success' => false]),
        );

        $filters = array_fill_keys([
            'action', 'actor_type', 'actor_id', 'entity_type', 'entity_id', 'request_id', 'trace_id', 'service',
            'execution_type', 'execution_name', 'success', 'exclude_action_prefix', 'from', 'to', 'timezone',
        ], '');

        $this->assertSame(2, $this->store()->search($filters)['total']);
    }

    public function test_exclude_action_prefix_escapes_like_wildcards(): void
    {
        $percent       = LogDataFactory::activity(['action' => '50%_off.x']);
        $notPercent    = LogDataFactory::activity(['action' => '50Xoff.x']);
        $underscore    = LogDataFactory::activity(['action' => 'a_b.x']);
        $notUnderscore = LogDataFactory::activity(['action' => 'aXb.x']);

        $this->writeAll($percent, $notPercent, $underscore, $notUnderscore);

        $this->assertEqualsCanonicalizing(
            [$notPercent->eventId, $underscore->eventId, $notUnderscore->eventId],
            $this->eventIds($this->store()->search(['exclude_action_prefix' => '50%_'])['hits']),
        );
        $this->assertEqualsCanonicalizing(
            [$percent->eventId, $notPercent->eventId, $notUnderscore->eventId],
            $this->eventIds($this->store()->search(['exclude_action_prefix' => 'a_b'])['hits']),
        );
    }

    public function test_time_range_is_read_in_the_filter_timezone(): void
    {
        $inRange = LogDataFactory::activity(['timestamp' => '2026-12-16T10:00:00.000Z']);

        $this->writeAll(
            LogDataFactory::activity(['timestamp' => '2026-12-16T09:59:00.000Z']),
            $inRange,
            LogDataFactory::activity(['timestamp' => '2026-12-16T12:00:00.000Z']),
        );

        $result = $this->store()->search([
            'from'     => '2026-12-16T14:00',
            'to'       => '2026-12-16T15:59',
            'timezone' => 'Asia/Tbilisi',
        ]);

        $this->assertSame([$inRange->eventId], $this->eventIds($result['hits']));
    }

    public function test_sorts_with_newest_first_tiebreak(): void
    {
        $older   = LogDataFactory::activity(['action' => 'order.created', 'timestamp' => '2026-12-16T10:00:00.000Z']);
        $newer   = LogDataFactory::activity(['action' => 'order.created', 'timestamp' => '2026-12-16T11:00:00.000Z']);
        $updated = LogDataFactory::activity(['action' => 'order.updated', 'timestamp' => '2026-12-16T09:00:00.000Z']);

        $this->writeAll($older, $newer, $updated);

        $this->assertSame(
            [$newer->eventId, $older->eventId, $updated->eventId],
            $this->eventIds($this->store()->search([], sortField: 'action', sortDir: 'asc')['hits']),
        );
        $this->assertSame(
            [$updated->eventId, $newer->eventId, $older->eventId],
            $this->eventIds($this->store()->search([], sortField: 'action', sortDir: 'desc')['hits']),
        );
    }

    public function test_null_sort_values_come_last_in_both_directions(): void
    {
        // Every other sortable activity field is required; a record without a source has no service name.
        $billing = LogDataFactory::activity([
            'source'    => LogDataFactory::source(serviceName: 'billing-api'),
            'timestamp' => '2026-12-16T10:00:00.000Z',
        ]);
        $orders = LogDataFactory::activity([
            'source'    => LogDataFactory::source(serviceName: 'orders-api'),
            'timestamp' => '2026-12-16T10:01:00.000Z',
        ]);
        $sourceless = LogDataFactory::activity(['source' => null, 'timestamp' => '2026-12-16T10:02:00.000Z']);

        $this->writeAll($billing, $orders, $sourceless);

        $this->assertSame(
            [$billing->eventId, $orders->eventId, $sourceless->eventId],
            $this->eventIds($this->store()->search([], sortField: 'service.name', sortDir: 'asc')['hits']),
        );
        $this->assertSame(
            [$orders->eventId, $billing->eventId, $sourceless->eventId],
            $this->eventIds($this->store()->search([], sortField: 'service.name', sortDir: 'desc')['hits']),
        );
    }

    public function test_unknown_sort_falls_back_to_newest_first(): void
    {
        $early  = LogDataFactory::activity(['timestamp' => '2026-12-16T09:00:00.000Z']);
        $middle = LogDataFactory::activity(['timestamp' => '2026-12-16T10:00:00.000Z']);
        $late   = LogDataFactory::activity(['timestamp' => '2026-12-16T11:00:00.000Z']);

        $this->writeAll($middle, $early, $late);

        $newestFirst = [$late->eventId, $middle->eventId, $early->eventId];

        $this->assertSame(
            $newestFirst,
            $this->eventIds($this->store()->search([], sortField: 'changes', sortDir: 'asc')['hits']),
        );
        $this->assertSame(
            $newestFirst,
            $this->eventIds($this->store()->search([], sortField: '@timestamp', sortDir: 'sideways')['hits']),
        );
    }

    public function test_paging_and_the_per_page_cap(): void
    {
        $start = CarbonImmutable::parse('2026-12-16T00:00:00Z');
        $rows  = [];

        for ($second = 0; $second < 205; $second++) {
            $rows[] = LogDataFactory::activity(['timestamp' => $start->addSeconds($second)->format('Y-m-d\TH:i:s.v\Z')]);
        }

        $this->writeAll(...$rows);

        $capped = $this->store()->search([], perPage: 500);

        $this->assertSame(205, $capped['total']);
        $this->assertCount(200, $capped['hits']);

        $newestFirst = array_reverse(array_map(static fn (ActivityLogData $row): string => $row->eventId, $rows));
        $secondPage  = $this->store()->search([], page: 2, perPage: 100);

        $this->assertSame(205, $secondPage['total']);
        $this->assertSame(array_slice($newestFirst, 100, 100), $this->eventIds($secondPage['hits']));
    }

    public function test_find_returns_null_for_a_missing_event(): void
    {
        $this->writeAll(LogDataFactory::activity());

        $this->assertNull($this->store()->find('01KMISSINGEVENT0000000000'));
    }

    public function test_filter_options_list_distinct_values(): void
    {
        $this->writeAll(
            LogDataFactory::activity(),
            LogDataFactory::activity(['action' => 'order.created']),
            LogDataFactory::activity([
                'action'     => 'invoice.sent',
                'actorType'  => 'system',
                'entityType' => 'invoice',
                'source'     => LogDataFactory::source(serviceName: 'billing-api', executionType: 'queue'),
            ]),
        );

        $options = $this->store()->filterOptions();

        $this->assertEqualsCanonicalizing(['order.updated', 'order.created', 'invoice.sent'], $options['actions']);
        $this->assertEqualsCanonicalizing(['user', 'system'], $options['actor_types']);
        $this->assertEqualsCanonicalizing(['order', 'invoice'], $options['entity_types']);
        $this->assertEqualsCanonicalizing(['orders-api', 'billing-api'], $options['services']);
        $this->assertEqualsCanonicalizing(['http', 'queue'], $options['executions']);
    }

    #[Group('overview')]
    public function test_overview_counts(): void
    {
        $rows = [];

        for ($i = 1; $i <= 10; $i++) {
            $rows[] = LogDataFactory::activity([
                'action' => match (true) {
                    $i <= 5 => 'order.updated',
                    $i <= 8 => 'order.created',
                    default => 'user.login',
                },
                'actorType' => $i <= 6 ? 'user' : 'system',
                'success'   => $i <= 7,
            ]);
        }

        $this->writeAll(...$rows);

        $overview = $this->store()->overview([]);

        $this->assertSame(10, $overview->total);
        $this->assertSame(7, $overview->successCount);
        $this->assertSame(3, $overview->failureCount);
        $this->assertSame([
            ['action' => 'order.updated', 'count' => 5],
            ['action' => 'order.created', 'count' => 3],
            ['action' => 'user.login', 'count' => 2],
        ], $overview->actions);
        $this->assertSame(3, $overview->distinctActions);
        $this->assertEquals(['user' => 6, 'system' => 4], $overview->actorTypes);

        $this->assertCount(1, $overview->buckets);
        $this->assertSame('2026-12-16T10:00:00.000+00:00', $overview->buckets[0]->start);
        $this->assertSame(7, $overview->buckets[0]->successCount);
        $this->assertSame(3, $overview->buckets[0]->failureCount);
    }

    #[Group('overview')]
    public function test_buckets_fill_the_window_with_zeros(): void
    {
        $this->writeAll(
            LogDataFactory::activity(['timestamp' => '2026-12-16T10:15:00.000Z']),
            LogDataFactory::activity(['timestamp' => '2026-12-16T10:45:00.000Z', 'success' => false]),
        );

        $overview = $this->store()->overview([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        $this->assertSame([
            '2026-12-16T09:00:00.000+00:00' => [0, 0],
            '2026-12-16T10:00:00.000+00:00' => [1, 1],
            '2026-12-16T11:00:00.000+00:00' => [0, 0],
        ], $this->bucketCounts($overview));
    }

    #[Group('overview')]
    public function test_hourly_buckets_across_a_dst_change(): void
    {
        // Berlin skips 02:00 on 2026-03-29: 00:30Z is 01:30+01:00 and 01:30Z is 03:30+02:00.
        $this->writeAll(
            LogDataFactory::activity(['timestamp' => '2026-03-29T00:30:00.000Z']),
            LogDataFactory::activity(['timestamp' => '2026-03-29T01:30:00.000Z', 'success' => false]),
        );

        $overview = $this->store()->overview([
            'from'     => '2026-03-29T00:00',
            'to'       => '2026-03-29T05:00',
            'timezone' => 'Europe/Berlin',
            'interval' => '1h',
        ]);

        $this->assertSame([
            '2026-03-29T00:00:00.000+01:00' => [0, 0],
            '2026-03-29T01:00:00.000+01:00' => [1, 0],
            '2026-03-29T03:00:00.000+02:00' => [0, 1],
            '2026-03-29T04:00:00.000+02:00' => [0, 0],
            '2026-03-29T05:00:00.000+02:00' => [0, 0],
        ], $this->bucketCounts($overview));
    }

    #[Group('overview')]
    public function test_daily_buckets_across_a_dst_change(): void
    {
        $this->writeAll(
            LogDataFactory::activity(['timestamp' => '2026-03-28T23:30:00.000Z']),
            LogDataFactory::activity(['timestamp' => '2026-03-29T22:30:00.000Z']),
        );

        $overview = $this->store()->overview(['timezone' => 'Europe/Berlin', 'interval' => '1d']);

        $this->assertSame([
            '2026-03-29T00:00:00.000+01:00' => [1, 0],
            '2026-03-30T00:00:00.000+02:00' => [1, 0],
        ], $this->bucketCounts($overview));
    }

    #[Group('overview')]
    public function test_hourly_buckets_in_a_half_hour_offset_zone(): void
    {
        $this->writeAll(LogDataFactory::activity(['timestamp' => '2026-12-16T00:10:00.000Z']));

        $overview = $this->store()->overview(['timezone' => 'Asia/Kolkata', 'interval' => '1h']);

        $this->assertSame(['2026-12-16T05:00:00.000+05:30' => [1, 0]], $this->bucketCounts($overview));
    }

    #[Group('prune')]
    public function test_prune_deletes_expired_records_and_keeps_forever_ones(): void
    {
        $twoDaysAgo = CarbonImmutable::now('UTC')->subDays(2)->format('Y-m-d\TH:i:s.v\Z');

        $expired = LogDataFactory::activity(['retentionDays' => 1, 'timestamp' => $twoDaysAgo]);
        $kept    = LogDataFactory::activity(['retentionDays' => 30, 'timestamp' => $twoDaysAgo]);
        $forever = LogDataFactory::activity([
            'retentionDays' => null,
            'timestamp'     => CarbonImmutable::now('UTC')->subDays(400)->format('Y-m-d\TH:i:s.v\Z'),
        ]);

        $this->writeAll($expired, $kept, $forever);

        $this->assertSame(1, $this->store()->prune());

        $this->afterWrite();

        $this->assertEqualsCanonicalizing(
            [$kept->eventId, $forever->eventId],
            $this->eventIds($this->store()->search([])['hits']),
        );
    }

    abstract protected function store(): ActivityLogStore;

    /**
     * Runs after the suite writes or prunes and before it reads. Elasticsearch refreshes its index here.
     */
    protected function afterWrite(): void {}

    private function writeAll(ActivityLogData ...$rows): void
    {
        $this->store()->writeMany($rows);
        $this->afterWrite();
    }

    /**
     * @param  list<array<string, mixed>>  $hits
     * @return list<string>
     */
    private function eventIds(array $hits): array
    {
        return array_map(static fn (array $hit): string => (string) $hit['event_id'], $hits);
    }

    /**
     * @return array<string, array{int, int}> bucket start => [success count, failure count], in bucket order
     */
    private function bucketCounts(ActivityLogOverview $overview): array
    {
        $counts = [];

        foreach ($overview->buckets as $bucket) {
            $counts[$bucket->start] = [$bucket->successCount, $bucket->failureCount];
        }

        return $counts;
    }
}
