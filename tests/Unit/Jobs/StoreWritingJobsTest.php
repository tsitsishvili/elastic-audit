<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Jobs;

use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestJob;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class StoreWritingJobsTest extends TestCase
{
    public function test_http_job_writes_through_the_configured_store(): void
    {
        $fake = $this->fakeHttpStore();
        $data = LogDataFactory::http();

        LogHttpRequestJob::dispatchSync($data);

        $this->assertArrayHasKey($data->eventId, $fake->records);
    }

    public function test_activity_job_writes_through_the_configured_store(): void
    {
        $fake = $this->fakeActivityStore();
        $data = LogDataFactory::activity();

        LogActivityJob::dispatchSync($data);

        $this->assertArrayHasKey($data->eventId, $fake->records);
    }

    public function test_batch_jobs_write_many(): void
    {
        $http     = $this->fakeHttpStore();
        $activity = $this->fakeActivityStore();

        $httpItems     = [LogDataFactory::http(['eventId' => 'http-1']), LogDataFactory::http(['eventId' => 'http-2'])];
        $activityItems = [LogDataFactory::activity(['eventId' => 'act-1']), LogDataFactory::activity(['eventId' => 'act-2'])];

        LogHttpRequestBatchJob::dispatchSync($httpItems);
        LogActivityBatchJob::dispatchSync($activityItems);

        $this->assertSame(['http-1', 'http-2'], array_keys($http->records));
        $this->assertSame(['act-1', 'act-2'], array_keys($activity->records));
    }

    public function test_jobs_serialized_by_v6_still_run(): void
    {
        $http     = $this->fakeHttpStore();
        $activity = $this->fakeActivityStore();

        $httpJob     = unserialize(file_get_contents(__DIR__.'/../../Fixtures/v6/http-job.txt'));
        $activityJob = unserialize(file_get_contents(__DIR__.'/../../Fixtures/v6/activity-job.txt'));

        $this->assertInstanceOf(LogHttpRequestJob::class, $httpJob);
        $this->assertInstanceOf(LogActivityJob::class, $activityJob);

        app()->call([$httpJob, 'handle']);
        app()->call([$activityJob, 'handle']);

        $this->assertArrayHasKey($httpJob->data->eventId, $http->records);
        $this->assertArrayHasKey($activityJob->data->eventId, $activity->records);
    }

    public function test_failure_listener_registered_by_class_name_still_fires(): void
    {
        $failing = $this->createStub(HttpLogStore::class);
        $failing->method('write')->willThrowException(new RuntimeException('store down'));

        app(AuditStores::class)->extend(AuditStores::HTTP, 'failing', fn () => $failing);
        config(['http_logs.driver' => 'failing']);

        $received = [];
        Event::listen(AuditOperationFailed::class, function (AuditOperationFailed $event) use (&$received): void {
            $received[] = $event;
        });

        $job = new LogHttpRequestJob(LogDataFactory::http());

        try {
            app()->call([$job, 'handle']);
            $this->fail('The store failure should propagate from handle().');
        } catch (RuntimeException $e) {
            $job->failed($e);
        }

        $this->assertCount(1, $received);
        $this->assertSame(AuditOperationFailed::SUBSYSTEM_HTTP, $received[0]->subsystem);
    }

    private function fakeHttpStore(): InMemoryHttpLogStore
    {
        $fake = new InMemoryHttpLogStore;
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $fake);
        config(['http_logs.driver' => 'memory']);

        return $fake;
    }

    private function fakeActivityStore(): InMemoryActivityLogStore
    {
        $fake = new InMemoryActivityLogStore;
        app(AuditStores::class)->extend(AuditStores::ACTIVITY, 'memory', fn () => $fake);
        config(['activity_logs.driver' => 'memory']);

        return $fake;
    }
}
