<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Contracts;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * The behaviour every HttpLogStore driver shares. A driver's runner extends this suite, returns its store from
 * store(), and makes written or deleted records visible to reads in afterWrite().
 */
abstract class HttpLogStoreContractTest extends TestCase
{
    public function test_written_record_reads_back_identically(): void
    {
        // Header and body keys out of alphabetical order, and a float with a zero fraction, as real payloads have them.
        $payload = new RedactedHttpPayload(
            ['x-request-id' => ['req-123'], 'accept' => ['application/json']],
            ['order_id' => 1, 'amount' => 2.0, 'status' => 'ok'],
            null,
            null,
            false,
        );
        $data = LogDataFactory::http(['request' => $payload, 'response' => $payload]);

        $this->store()->write($data);
        $this->afterWrite();

        // assertSame: the record comes back as written, keys in the same order at every level and values of the same type.
        $this->assertSame(
            HttpLogRecord::fromData($data) + ['_id' => $data->eventId],
            $this->store()->find($data->eventId),
        );
    }

    public function test_rewriting_an_event_id_keeps_one_record(): void
    {
        $first = LogDataFactory::http(['attempt' => 1]);

        $this->store()->write($first);
        $this->store()->write(LogDataFactory::http(['eventId' => $first->eventId, 'attempt' => 2]));
        $this->afterWrite();

        $result = $this->store()->search([]);

        $this->assertSame(1, $result['total']);
        $this->assertSame(2, $result['hits'][0]['attempt']);
    }

    public function test_write_many_with_a_repeated_event_id_keeps_the_last(): void
    {
        $first = LogDataFactory::http(['attempt' => 1]);

        $this->store()->writeMany([$first, LogDataFactory::http(['eventId' => $first->eventId, 'attempt' => 2])]);
        $this->afterWrite();

        $result = $this->store()->search([]);

        $this->assertSame(1, $result['total']);
        $this->assertSame(2, $result['hits'][0]['attempt']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $kept  Factory overrides for the row the filters keep.
     * @param  array<string, mixed>  $dropped  Factory overrides for the row they drop.
     */
    #[DataProvider('filters')]
    public function test_each_filter_narrows_the_results(array $filters, array $kept, array $dropped): void
    {
        $match = LogDataFactory::http($kept);

        $this->writeAll($match, LogDataFactory::http($dropped));

        $this->assertSame(2, $this->store()->search([])['total']);

        $result = $this->store()->search($filters);

        $this->assertSame(1, $result['total']);
        $this->assertSame([$match->eventId], $this->eventIds($result['hits']));
    }

    /**
     * One case per HTTP filter key: the filters, then the overrides of the row they keep and of the row they drop.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}>
     */
    public static function filters(): iterable
    {
        yield 'provider' => [['provider' => 'payment'], ['provider' => TestProvider::Payment], []];

        yield 'event_type' => [['event_type' => 'payment_callback'], ['eventType' => TestEventType::PaymentCallback], []];

        yield 'direction' => [['direction' => 'incoming'], ['direction' => HttpDirection::Incoming], []];

        yield 'status_class' => [['status_class' => '5xx'], ['httpStatusCode' => 502, 'httpStatusClass' => '5xx'], []];

        yield 'entity_id' => [['entity_id' => '999'], ['entityId' => '999'], []];

        yield 'request_id' => [['request_id' => 'req-999'], ['requestId' => 'req-999'], []];

        yield 'external_id' => [['external_id' => 'ext-999'], ['externalId' => 'ext-999'], []];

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

        yield 'success (false)' => [['success' => 'false'], ['success' => false], []];

        yield 'success (true)' => [['success' => 'true'], [], ['success' => false]];

        yield 'timeout' => [['timeout' => '1'], ['timedOut' => true], []];

        // The MCP tools pass validated booleans rather than query-string text.
        yield 'success (native false)' => [['success' => false], ['success' => false], []];

        yield 'success (native true)' => [['success' => true], [], ['success' => false]];

        yield 'timeout (native true)' => [['timeout' => true], ['timedOut' => true], []];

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

    public function test_a_false_timeout_does_not_filter(): void
    {
        // Timeout narrows only when true; the MCP tools send a native false, the dashboard sends nothing or '0'.
        $this->writeAll(LogDataFactory::http(), LogDataFactory::http(['timedOut' => true]));

        $this->assertSame(2, $this->store()->search(['timeout' => false])['total']);
        $this->assertSame(2, $this->store()->search(['timeout' => '0'])['total']);
    }

    public function test_empty_filter_values_are_ignored(): void
    {
        $this->writeAll(
            LogDataFactory::http(),
            LogDataFactory::http(['provider' => TestProvider::Payment, 'success' => false, 'timedOut' => true]),
        );

        $filters = array_fill_keys([
            'provider', 'event_type', 'direction', 'status_class', 'entity_id', 'request_id', 'external_id',
            'trace_id', 'service', 'execution_type', 'execution_name', 'success', 'timeout', 'from', 'to', 'timezone',
        ], '');

        $this->assertSame(2, $this->store()->search($filters)['total']);
    }

    public function test_time_range_is_read_in_the_filter_timezone(): void
    {
        $inRange = LogDataFactory::http(['timestamp' => '2026-12-16T10:00:00.000Z']);

        $this->writeAll(
            LogDataFactory::http(['timestamp' => '2026-12-16T09:59:00.000Z']),
            $inRange,
            LogDataFactory::http(['timestamp' => '2026-12-16T12:00:00.000Z']),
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
        $older   = LogDataFactory::http(['provider' => TestProvider::Delivery, 'timestamp' => '2026-12-16T10:00:00.000Z']);
        $newer   = LogDataFactory::http(['provider' => TestProvider::Delivery, 'timestamp' => '2026-12-16T11:00:00.000Z']);
        $payment = LogDataFactory::http(['provider' => TestProvider::Payment, 'timestamp' => '2026-12-16T09:00:00.000Z']);

        $this->writeAll($older, $newer, $payment);

        $this->assertSame(
            [$newer->eventId, $older->eventId, $payment->eventId],
            $this->eventIds($this->store()->search([], sortField: 'provider', sortDir: 'asc')['hits']),
        );
        $this->assertSame(
            [$payment->eventId, $newer->eventId, $older->eventId],
            $this->eventIds($this->store()->search([], sortField: 'provider', sortDir: 'desc')['hits']),
        );
    }

    public function test_null_sort_values_come_last_in_both_directions(): void
    {
        // HttpLogData::$latencyMs is not nullable; the status code is the sortable field a timed-out request lacks.
        $ok     = LogDataFactory::http(['httpStatusCode' => 200, 'timestamp' => '2026-12-16T10:00:00.000Z']);
        $failed = LogDataFactory::http([
            'httpStatusCode'  => 500,
            'httpStatusClass' => '5xx',
            'timestamp'       => '2026-12-16T10:01:00.000Z',
        ]);
        $timedOut = LogDataFactory::http([
            'httpStatusCode'  => null,
            'httpStatusClass' => null,
            'timedOut'        => true,
            'success'         => false,
            'timestamp'       => '2026-12-16T10:02:00.000Z',
        ]);

        $this->writeAll($ok, $failed, $timedOut);

        $this->assertSame(
            [$ok->eventId, $failed->eventId, $timedOut->eventId],
            $this->eventIds($this->store()->search([], sortField: 'http.status_code', sortDir: 'asc')['hits']),
        );
        $this->assertSame(
            [$failed->eventId, $ok->eventId, $timedOut->eventId],
            $this->eventIds($this->store()->search([], sortField: 'http.status_code', sortDir: 'desc')['hits']),
        );
    }

    public function test_unknown_sort_falls_back_to_newest_first(): void
    {
        $early  = LogDataFactory::http(['timestamp' => '2026-12-16T09:00:00.000Z']);
        $middle = LogDataFactory::http(['timestamp' => '2026-12-16T10:00:00.000Z']);
        $late   = LogDataFactory::http(['timestamp' => '2026-12-16T11:00:00.000Z']);

        $this->writeAll($middle, $early, $late);

        $newestFirst = [$late->eventId, $middle->eventId, $early->eventId];

        $this->assertSame(
            $newestFirst,
            $this->eventIds($this->store()->search([], sortField: 'request.body', sortDir: 'asc')['hits']),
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
            $rows[] = LogDataFactory::http(['timestamp' => $start->addSeconds($second)->format('Y-m-d\TH:i:s.v\Z')]);
        }

        $this->writeAll(...$rows);

        $capped = $this->store()->search([], perPage: 500);

        $this->assertSame(205, $capped['total']);
        $this->assertCount(200, $capped['hits']);

        $newestFirst = array_reverse(array_map(static fn (HttpLogData $row): string => $row->eventId, $rows));
        $secondPage  = $this->store()->search([], page: 2, perPage: 100);

        $this->assertSame(205, $secondPage['total']);
        $this->assertSame(array_slice($newestFirst, 100, 100), $this->eventIds($secondPage['hits']));
    }

    public function test_find_returns_null_for_a_missing_event(): void
    {
        $this->writeAll(LogDataFactory::http());

        $this->assertNull($this->store()->find('01KMISSINGEVENT0000000000'));
    }

    public function test_filter_options_list_distinct_values(): void
    {
        $this->writeAll(
            LogDataFactory::http(),
            LogDataFactory::http(['eventType' => TestEventType::DeliveryStatusCallback]),
            LogDataFactory::http([
                'provider'  => TestProvider::Payment,
                'eventType' => TestEventType::PaymentCallback,
                'source'    => LogDataFactory::source(serviceName: 'billing-api', executionType: 'queue'),
            ]),
        );

        $options = $this->store()->filterOptions();

        $this->assertEqualsCanonicalizing(['delivery', 'payment'], $options['providers']);
        $this->assertEqualsCanonicalizing(
            ['delivery_order_create', 'delivery_status_callback', 'payment_callback'],
            $options['event_types'],
        );
        $this->assertEqualsCanonicalizing(['orders-api', 'billing-api'], $options['services']);
        $this->assertEqualsCanonicalizing(['http', 'queue'], $options['executions']);
    }

    #[Group('overview')]
    public function test_overview_counts(): void
    {
        $rows = [];

        for ($i = 1; $i <= 10; $i++) {
            $failed = $i > 7;

            $rows[] = LogDataFactory::http([
                'provider'        => $i <= 6 ? TestProvider::Delivery : TestProvider::Payment,
                'direction'       => $i <= 8 ? HttpDirection::Outgoing : HttpDirection::Incoming,
                'httpStatusCode'  => $failed ? 502 : 200,
                'httpStatusClass' => $failed ? '5xx' : '2xx',
                'success'         => ! $failed,
                'timedOut'        => $i >= 9,
                'latencyMs'       => $i * 10,
            ]);
        }

        $this->writeAll(...$rows);

        $overview = $this->store()->overview([]);

        $this->assertSame(10, $overview->total);
        $this->assertEquals(['2xx' => 7, '5xx' => 3], $overview->statusClasses);
        $this->assertSame(7, $overview->successCount);
        $this->assertSame(2, $overview->timeoutCount);
        $this->assertEquals(['outgoing' => 8, 'incoming' => 2], $overview->directions);
        $this->assertEqualsWithDelta(55.0, $overview->latencyAvgMs, 0.001);
        // Elasticsearch interpolates (95.5) and nearest rank gives 100.0; the contract accepts either method.
        $this->assertNotNull($overview->latencyP95Ms);
        $this->assertGreaterThanOrEqual(95.0, $overview->latencyP95Ms);
        $this->assertLessThanOrEqual(100.0, $overview->latencyP95Ms);

        $this->assertSame(['delivery', 'payment'], array_column($overview->providers, 'provider'));
        $this->assertSame([6, 4], array_column($overview->providers, 'count'));
        $this->assertEqualsWithDelta([35.0, 85.0], array_column($overview->providers, 'latency_avg_ms'), 0.001);

        $this->assertCount(1, $overview->buckets);

        $bucket = $overview->buckets[0];

        $this->assertSame('2026-12-16T10:00:00.000+00:00', $bucket->start);
        $this->assertSame(10, $bucket->count);
        $this->assertEquals(['2xx' => 7, '5xx' => 3], $bucket->statusClasses);
        $this->assertEqualsWithDelta(55.0, $bucket->latencyAvgMs, 0.001);
        // A store may leave per-bucket p95 out (the database driver does); when it has one, it must be right.
        $this->assertTrue(
            $bucket->latencyP95Ms === null || ($bucket->latencyP95Ms >= 95.0 && $bucket->latencyP95Ms <= 100.0),
            'Per-bucket p95 must be null or between 95.0 and 100.0, got '.var_export($bucket->latencyP95Ms, true),
        );
    }

    #[Group('overview')]
    public function test_buckets_fill_the_window_with_zeros(): void
    {
        $this->writeAll(
            LogDataFactory::http(['timestamp' => '2026-12-16T10:15:00.000Z']),
            LogDataFactory::http(['timestamp' => '2026-12-16T10:45:00.000Z']),
        );

        $overview = $this->store()->overview([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        $this->assertSame([
            '2026-12-16T09:00:00.000+00:00' => 0,
            '2026-12-16T10:00:00.000+00:00' => 2,
            '2026-12-16T11:00:00.000+00:00' => 0,
        ], $this->bucketCounts($overview));

        foreach ([$overview->buckets[0], $overview->buckets[2]] as $empty) {
            $this->assertSame([], $empty->statusClasses);
            $this->assertNull($empty->latencyAvgMs);
            $this->assertNull($empty->latencyP95Ms);
        }
    }

    #[Group('overview')]
    public function test_a_date_only_to_ends_the_zero_filled_window_at_the_start_of_that_day(): void
    {
        // Elasticsearch reads `extended_bounds` without rounding `to` up, so the filled window stops at 00:00 even
        // though the filter keeps the whole day. Buckets with rows after it are still there.
        $this->writeAll(LogDataFactory::http(['timestamp' => '2026-12-16T02:15:00.000Z']));

        $overview = $this->store()->overview([
            'from'     => '2026-12-15T22:00',
            'to'       => '2026-12-16',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        $this->assertSame([
            '2026-12-15T22:00:00.000+00:00' => 0,
            '2026-12-15T23:00:00.000+00:00' => 0,
            '2026-12-16T00:00:00.000+00:00' => 0,
            '2026-12-16T01:00:00.000+00:00' => 0,
            '2026-12-16T02:00:00.000+00:00' => 1,
        ], $this->bucketCounts($overview));
    }

    #[Group('overview')]
    public function test_hourly_buckets_across_a_dst_change(): void
    {
        // Berlin skips 02:00 on 2026-03-29: 00:30Z is 01:30+01:00 and 01:30Z is 03:30+02:00.
        $this->writeAll(
            LogDataFactory::http(['timestamp' => '2026-03-29T00:30:00.000Z']),
            LogDataFactory::http(['timestamp' => '2026-03-29T01:30:00.000Z']),
        );

        $overview = $this->store()->overview([
            'from'     => '2026-03-29T00:00',
            'to'       => '2026-03-29T05:00',
            'timezone' => 'Europe/Berlin',
            'interval' => '1h',
        ]);

        $this->assertSame([
            '2026-03-29T00:00:00.000+01:00' => 0,
            '2026-03-29T01:00:00.000+01:00' => 1,
            '2026-03-29T03:00:00.000+02:00' => 1,
            '2026-03-29T04:00:00.000+02:00' => 0,
            '2026-03-29T05:00:00.000+02:00' => 0,
        ], $this->bucketCounts($overview));
    }

    #[Group('overview')]
    public function test_daily_buckets_across_a_dst_change(): void
    {
        $this->writeAll(
            LogDataFactory::http(['timestamp' => '2026-03-28T23:30:00.000Z']),
            LogDataFactory::http(['timestamp' => '2026-03-29T22:30:00.000Z']),
        );

        $overview = $this->store()->overview(['timezone' => 'Europe/Berlin', 'interval' => '1d']);

        $this->assertSame([
            '2026-03-29T00:00:00.000+01:00' => 1,
            '2026-03-30T00:00:00.000+02:00' => 1,
        ], $this->bucketCounts($overview));
    }

    #[Group('overview')]
    public function test_hourly_buckets_in_a_half_hour_offset_zone(): void
    {
        $this->writeAll(LogDataFactory::http(['timestamp' => '2026-12-16T00:10:00.000Z']));

        $overview = $this->store()->overview(['timezone' => 'Asia/Kolkata', 'interval' => '1h']);

        $this->assertSame(['2026-12-16T05:00:00.000+05:30' => 1], $this->bucketCounts($overview));
    }

    #[Group('prune')]
    public function test_prune_deletes_expired_records_and_keeps_forever_ones(): void
    {
        $twoDaysAgo = CarbonImmutable::now('UTC')->subDays(2)->format('Y-m-d\TH:i:s.v\Z');

        $expired = LogDataFactory::http(['retentionDays' => 1, 'timestamp' => $twoDaysAgo]);
        $kept    = LogDataFactory::http(['retentionDays' => 30, 'timestamp' => $twoDaysAgo]);
        $forever = LogDataFactory::http([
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

    abstract protected function store(): HttpLogStore;

    /**
     * Runs after the suite writes or prunes and before it reads. Elasticsearch refreshes its index here.
     */
    protected function afterWrite(): void {}

    private function writeAll(HttpLogData ...$rows): void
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
     * @return array<string, int> bucket start => count, in bucket order
     */
    private function bucketCounts(HttpLogOverview $overview): array
    {
        $counts = [];

        foreach ($overview->buckets as $bucket) {
            $counts[$bucket->start] = $bucket->count;
        }

        return $counts;
    }
}
