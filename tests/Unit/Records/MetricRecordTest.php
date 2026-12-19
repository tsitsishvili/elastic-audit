<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Records;

use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

final class MetricRecordTest extends TestCase
{
    public function test_a_transaction_record_has_the_stored_layout(): void
    {
        $data = MetricData::make(
            type: MetricData::TYPE_HTTP_SERVER,
            name: 'GET orders.index',
            outcome: MetricData::OUTCOME_SUCCESS,
            durationMs: 12.5,
            traceId: str_repeat('a', 32),
            spanId: str_repeat('b', 16),
            source: new AuditSource('orders-api', 'production', new ExecutionOrigin('http', 'GET orders.index', 'index')),
            http: ['method' => 'GET', 'status_code' => 200],
            kind: MetricData::KIND_TRANSACTION,
            spanCount: 3,
            profileId: 'profile-1',
            timestamp: '2026-08-12T10:00:00.000Z',
        );

        $this->assertSame([
            '@timestamp'     => '2026-08-12T10:00:00.000Z',
            'event_id'       => $data->eventId,
            'schema_version' => MetricData::SCHEMA_VERSION,
            'service'        => ['name' => 'orders-api', 'environment' => 'production'],
            'execution'      => ['type' => 'http', 'name' => 'GET orders.index', 'action' => 'index'],
            'trace'          => ['id' => str_repeat('a', 32), 'span_id' => str_repeat('b', 16), 'parent_span_id' => null],
            'transaction'    => [
                'id'         => str_repeat('b', 16),
                'sampled'    => true,
                'span_count' => 3,
                'profile_id' => 'profile-1',
            ],
            'kind'           => 'transaction',
            'type'           => 'http.server',
            'name'           => 'GET orders.index',
            'outcome'        => 'success',
            'duration_ms'    => 12.5,
            'retention_days' => $data->retentionDays,
            'http'           => ['method' => 'GET', 'status_code' => 200],
        ], MetricRecord::fromData($data));
    }

    public function test_a_span_has_no_span_count_and_drops_top_level_nulls(): void
    {
        $data = MetricData::make(
            type: MetricData::TYPE_DB_QUERY,
            name: 'select mysql',
            outcome: MetricData::OUTCOME_SUCCESS,
            durationMs: 1.0,
            source: new AuditSource('orders-api', 'production', ExecutionOrigin::manual('test')),
            spanCount: 5,
        );

        $record = MetricRecord::fromData($data);

        $this->assertNull($record['transaction']['span_count']);
        $this->assertArrayNotHasKey('db', $record);
        $this->assertArrayNotHasKey('http', $record);
    }
}
