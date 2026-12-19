<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Records;

use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

final class ProfileRecordTest extends TestCase
{
    public function test_a_profile_record_has_the_stored_layout(): void
    {
        $data = new ProfileData(
            profileId: 'profile-1',
            timestamp: '2026-08-12T10:00:00Z',
            traceId: str_repeat('a', 32),
            transactionId: str_repeat('b', 16),
            transactionName: 'GET orders.index',
            transactionType: 'http.server',
            durationMs: 25,
            driver: 'excimer',
            mode: 'sampling',
            format: 'speedscope',
            sampleRateHz: 99,
            sampleCount: 2,
            truncated: false,
            payload: ['profiles' => []],
            hotFrames: [],
            retentionDays: 7,
            source: new AuditSource('orders', 'production', new ExecutionOrigin('http', 'GET orders.index', 'index')),
        );

        $this->assertSame([
            '@timestamp'     => '2026-08-12T10:00:00Z',
            'profile_id'     => 'profile-1',
            'schema_version' => ProfileData::SCHEMA_VERSION,
            'service'        => ['name' => 'orders', 'environment' => 'production'],
            'execution'      => ['type' => 'http', 'name' => 'GET orders.index', 'action' => 'index'],
            'trace'          => ['id' => str_repeat('a', 32), 'transaction_id' => str_repeat('b', 16)],
            'transaction'    => ['name' => 'GET orders.index', 'type' => 'http.server'],
            'duration_ms'    => 25.0,
            'driver'         => 'excimer',
            'mode'           => 'sampling',
            'format'         => 'speedscope',
            'sample_rate_hz' => 99.0,
            'sample_count'   => 2,
            'truncated'      => false,
            'hot_frames'     => [],
            'payload'        => ['profiles' => []],
            'retention_days' => 7,
        ], ProfileRecord::fromData($data));
    }
}
