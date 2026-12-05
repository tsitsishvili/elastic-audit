<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Traits;

use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Services\ActivityLogger;
use Tsitsishvili\ElasticAudit\Support\AuditFailureReporter;
use Tsitsishvili\ElasticAudit\Support\RetentionDays;

trait ActivityLoggable
{
    public static function bootActivityLoggable(): void
    {
        static::created(function (self $model): void {
            $model->logActivityEvent('created', $model->activityChangesForCreate());
        });

        static::updated(function (self $model): void {
            $changes = $model->activityChangesForUpdate();

            if (! empty($changes)) {
                $model->logActivityEvent('updated', $changes);
            }
        });

        static::deleted(function (self $model): void {
            if (method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
                return;
            }

            $model->logActivityEvent('deleted', $model->activityChangesForDelete());
        });

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::restored(function (self $model): void {
                $model->logActivityEvent('restored', []);
            });

            static::forceDeleted(function (self $model): void {
                $model->logActivityEvent('force_deleted', $model->activityChangesForDelete());
            });
        }
    }

    /**
     * Extra contextual data attached to every auto-logged activity event.
     *
     * Override in the model to enrich events (e.g. request IP, tenant id,
     * tags, arbitrary arrays). Redacted by key name like `changes` before
     * queueing; stored but not indexed in Elasticsearch.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    protected function activityMetadata(string $event, array $changes): array
    {
        return [];
    }

    protected function activityEntityType(): string
    {
        return property_exists($this, 'activityEntityType')
            ? $this->activityEntityType
            : Str::snake(class_basename($this));
    }

    protected function activityEntityId(): string
    {
        return (string) $this->getKey();
    }

    /**
     * @return array{0: string, 1: int|string|null}
     */
    protected function activityActor(): array
    {
        if (Auth::check()) {
            return ['user', Auth::id()];
        }

        return ['system', null];
    }

    private function logActivityEvent(string $event, array $changes): void
    {
        try {
            $entityType = $this->activityEntityType();

            [$actorType, $actorId] = $this->resolveActivityActor();

            $context = new ActivityLogContext(
                actorType: $actorType,
                actorId: $actorId,
                entityType: $entityType,
                entityId: $this->activityEntityId(),
                requestId: (string) Str::ulid(),
                retentionDays: RetentionDays::resolve(
                    days: null,
                    retainForever: false,
                    configuredDays: config('activity_logs.retention_days', 360),
                    configuredRetainForever: (bool) config('activity_logs.retain_forever', false),
                ),
                traceParent: app()->bound('request') ? request()->headers->get('traceparent') : null,
            );

            app(ActivityLogger::class)->record(
                action: $entityType.'.'.$event,
                context: $context,
                changes: $changes,
                metadata: $this->activityMetadata($event, $changes),
            );
        } catch (Throwable $e) {
            AuditFailureReporter::reportUsingContainer(
                subsystem: AuditOperationFailed::SUBSYSTEM_ACTIVITY,
                stage: AuditOperationFailed::STAGE_CAPTURE,
                exception: $e,
                context: [
                    'event'       => $event,
                    'model_class' => static::class,
                    'entity_id'   => $this->activityEntityIdSafely(),
                ],
            );
        }
    }

    private function activityEntityIdSafely(): ?string
    {
        try {
            return $this->activityEntityId();
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveActivityActor(): array
    {
        [$actorType, $actorId] = $this->activityActor();

        if (! is_int($actorId) && ! is_string($actorId)) {
            $actorId = null;
        }

        if (is_string($actorId) && trim($actorId) === '') {
            $actorId = null;
        }

        return [(string) $actorType, $actorId];
    }

    private function activityChangesForCreate(): array
    {
        return $this->maskSecretActivityFields(array_map(
            fn ($value) => ['old' => null, 'new' => $value],
            $this->filterActivityFields($this->getAttributes()),
        ));
    }

    private function activityChangesForUpdate(): array
    {
        $dirty   = $this->filterActivityFields($this->getDirty());
        $changes = [];

        foreach ($dirty as $field => $newValue) {
            $changes[$field] = [
                // Raw like 'new': getOriginal() applies casts, which decrypts `encrypted` attributes.
                'old' => $this->getRawOriginal($field),
                'new' => $newValue,
            ];
        }

        return $this->maskSecretActivityFields($changes);
    }

    /**
     * The row as it was stored, so a deletion shows what was removed. Raw
     * originals rather than attributes: no casts or accessors run, and edits
     * that were never saved are left out.
     */
    private function activityChangesForDelete(): array
    {
        return $this->maskSecretActivityFields(array_map(
            fn ($value) => ['old' => $value, 'new' => null],
            $this->filterActivityFields($this->getRawOriginal()),
        ));
    }

    /**
     * Hidden and encrypted-cast attributes are declared secrets: record that
     * they changed, never their value, unless listed in $activityLogOnly.
     */
    private function maskSecretActivityFields(array $changes): array
    {
        $only = property_exists($this, 'activityLogOnly') ? $this->activityLogOnly : [];

        foreach (array_keys($changes) as $field) {
            if (! in_array($field, $only, true) && $this->isSecretActivityField((string) $field)) {
                $changes[$field] = ['old' => '[REDACTED]', 'new' => '[REDACTED]'];
            }
        }

        return $changes;
    }

    private function isSecretActivityField(string $field): bool
    {
        return in_array($field, $this->getHidden(), true)
            || $this->isEncryptedCastable($field)
            || Str::startsWith(
                (string) ($this->getCasts()[$field] ?? ''),
                [AsEncryptedArrayObject::class, AsEncryptedCollection::class],
            );
    }

    private function filterActivityFields(array $attrs): array
    {
        $except = property_exists($this, 'activityLogExcept')
            ? $this->activityLogExcept
            : ['created_at', 'updated_at', 'deleted_at'];

        $only = property_exists($this, 'activityLogOnly')
            ? $this->activityLogOnly
            : [];

        if (! empty($only)) {
            $attrs = array_intersect_key($attrs, array_flip($only));
        }

        foreach ($except as $field) {
            unset($attrs[$field]);
        }

        return $attrs;
    }
}
