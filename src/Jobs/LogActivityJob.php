<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Support\AuditFailureReporter;
use Tsitsishvili\ElasticAudit\Support\LogJobOptions;

// Encrypted: payloads wait in the queue store, and in failed_jobs when Elasticsearch is down.
class LogActivityJob implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30, 120];

    public int $timeout = 30;

    public function __construct(
        public readonly ActivityLogData $data,
    ) {
        $this->queue   = config('activity_logs.queue', 'default');
        $this->tries   = LogJobOptions::tries('activity_logs.job');
        $this->backoff = LogJobOptions::backoff('activity_logs.job');
        $this->timeout = LogJobOptions::timeout('activity_logs.job', 30);
    }

    public function handle(ActivityLogStore $store): void
    {
        $store->write($this->data);
    }

    public function failed(Throwable $e): void
    {
        AuditFailureReporter::reportUsingContainer(
            subsystem: AuditOperationFailed::SUBSYSTEM_ACTIVITY,
            stage: AuditOperationFailed::STAGE_INDEXING,
            exception: $e,
            context: [
                'action'     => $this->data->action,
                'event_id'   => $this->data->eventId,
                'request_id' => $this->data->requestId,
            ],
            logMessage: 'LogActivityJob failed',
        );
    }
}
