<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Event;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Facades\ActivityLog;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestJob;
use Tsitsishvili\ElasticAudit\Jobs\LogMetricBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogProfileJob;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class QueuedJobEncryptionTest extends TestCase
{
    public function test_every_queued_job_payload_is_encrypted(): void
    {
        $activity = ActivityLogData::make(
            action: 'order.created',
            context: ActivityLogContext::forActor(actorType: 'user', actorId: 1, entityType: 'order', entityId: '1'),
        );
        $empty = new RedactedHttpPayload([], null, null, null, false);
        $http  = HttpLogData::make(
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryOrderCreate,
            direction: HttpDirection::Outgoing,
            httpMethod: 'POST',
            httpUrl: 'https://delivery.example/orders',
            latencyMs: 50,
            context: HttpLogContext::forEntity(entityType: TestEntityType::Order, entityId: '1'),
            request: $empty,
            response: $empty,
        );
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
            new LogActivityJob($activity),
            new LogActivityBatchJob([$activity]),
            new LogHttpRequestJob($http),
            new LogHttpRequestBatchJob([$http]),
            new LogMetricBatchJob([$metric]),
            new LogProfileJob($profile),
        ];

        foreach ($jobs as $job) {
            $command = $this->queuedCommand($job);

            $this->assertStringStartsNotWith('O:', $command, $job::class.' is queued in clear text');
            $this->assertInstanceOf($job::class, unserialize($this->app['encrypter']->decrypt($command)));
        }
    }

    public function test_capture_without_an_app_key_drops_the_event_and_reports_it(): void
    {
        config(['app.key' => '', 'activity_logs.enabled' => true]);
        $this->app->forgetInstance('encrypter');
        Event::fake([AuditOperationFailed::class]);

        ActivityLog::record(
            action: 'order.created',
            context: ActivityLogContext::forActor(actorType: 'user', actorId: 1, entityType: 'order', entityId: '1'),
        );

        Event::assertDispatched(
            AuditOperationFailed::class,
            fn (AuditOperationFailed $event): bool => $event->stage === AuditOperationFailed::STAGE_CAPTURE,
        );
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
