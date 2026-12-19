<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Illuminate\Queue\NullQueue;
use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\Jobs\LogMetricBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogProfileJob;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class QueuedJobEncryptionTest extends TestCase
{
    public function test_every_queued_job_payload_is_encrypted(): void
    {
        $metric = MetricData::make(
            type: MetricData::TYPE_DB_QUERY,
            name: 'select mysql',
            outcome: MetricData::OUTCOME_SUCCESS,
            durationMs: 1.25,
        );
        $profile = new ProfileData(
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
            source: new AuditSource('orders', 'production', ExecutionOrigin::manual('test')),
        );

        $jobs = [
            new LogMetricBatchJob([$metric]),
            new LogProfileJob($profile),
        ];

        foreach ($jobs as $job) {
            $command = $this->queuedCommand($job);

            $this->assertStringStartsNotWith('O:', $command, $job::class.' is queued in clear text');
            $this->assertInstanceOf($job::class, unserialize($this->app['encrypter']->decrypt($command)));
        }
    }

    /** The command a real queue driver would store for a job, without a queue backend. */
    private function queuedCommand(object $job): string
    {
        $queue = new class extends NullQueue
        {
            public function payloadFor(object $job): string
            {
                return $this->createPayload($job, 'default');
            }
        };
        $queue->setContainer($this->app);

        return json_decode($queue->payloadFor($job), true, flags: JSON_THROW_ON_ERROR)['data']['command'];
    }
}
