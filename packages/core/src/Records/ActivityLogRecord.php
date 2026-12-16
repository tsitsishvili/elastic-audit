<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Records;

use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;

final class ActivityLogRecord
{
    /**
     * @return array<string, mixed>
     */
    public static function fromData(ActivityLogData $d): array
    {
        $source = isset($d->source) ? $d->source : null;

        return [
            '@timestamp'     => $d->timestamp,
            'event_id'       => $d->eventId,
            'schema_version' => ActivityLogData::SCHEMA_VERSION,
            'request_id'     => $d->requestId,
            'service'        => [
                'name'        => $source?->serviceName,
                'environment' => $source?->serviceEnvironment,
            ],
            'execution' => [
                'type'   => $source?->execution->type,
                'name'   => $source?->execution->name,
                'action' => $source?->execution->action,
            ],
            'trace' => [
                // isset() guards serialized jobs queued before trace fields existed.
                'id'          => isset($d->traceId) ? $d->traceId : null,
                'span_id'     => isset($d->spanId) ? $d->spanId : null,
                'traceparent' => isset($d->traceParent) ? $d->traceParent : null,
            ],
            'actor' => [
                'type' => $d->actorType,
                'id'   => $d->actorId !== null ? (string) $d->actorId : null,
            ],
            'action' => $d->action,
            'entity' => [
                'type' => $d->entityType,
                'id'   => $d->entityId,
            ],
            'changes'  => $d->changes,
            'metadata' => $d->metadata,
            'success'  => $d->success,
            'error'    => [
                'class'   => $d->errorClass,
                'message' => $d->errorMessage,
            ],
            'retention_days' => $d->retentionDays,
        ];
    }
}
