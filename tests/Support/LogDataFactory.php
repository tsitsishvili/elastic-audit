<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Support;

use Illuminate\Support\Str;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\TestProvider;

/**
 * Builds log data objects with valid defaults. Overrides are keyed by the
 * constructor parameter name of the data object.
 */
final class LogDataFactory
{
    public const TIMESTAMP = '2026-12-16T10:00:00.000Z';

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function http(array $overrides = []): HttpLogData
    {
        $payload = new RedactedHttpPayload(['accept' => ['application/json']], ['ok' => true], null, null, false);

        return new HttpLogData(...array_merge([
            'eventId'         => (string) Str::ulid(),
            'timestamp'       => self::TIMESTAMP,
            'requestId'       => 'req-123',
            'provider'        => TestProvider::Delivery,
            'eventType'       => TestEventType::DeliveryOrderCreate,
            'direction'       => HttpDirection::Outgoing,
            'httpMethod'      => 'POST',
            'httpUrl'         => 'https://delivery.example/orders',
            'httpHost'        => 'delivery.example',
            'httpPath'        => '/orders',
            'httpStatusCode'  => 201,
            'httpStatusClass' => '2xx',
            'latencyMs'       => 120,
            'entityType'      => 'order',
            'entityId'        => '123',
            'externalId'      => 'ext-1',
            'userId'          => 42,
            'attempt'         => 1,
            'success'         => true,
            'retentionDays'   => 30,
            'request'         => $payload,
            'response'        => $payload,
            'errorClass'      => null,
            'errorMessage'    => null,
            'timedOut'        => false,
            'traceId'         => '4bf92f3577b34da6a3ce929d0e0e4736',
            'spanId'          => '00f067aa0ba902b7',
            'traceParent'     => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'source'          => self::source(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function activity(array $overrides = []): ActivityLogData
    {
        return new ActivityLogData(...array_merge([
            'eventId'       => (string) Str::ulid(),
            'timestamp'     => self::TIMESTAMP,
            'requestId'     => 'req-123',
            'actorType'     => 'user',
            'actorId'       => 42,
            'action'        => 'order.updated',
            'entityType'    => 'order',
            'entityId'      => '7',
            'changes'       => ['status' => ['old' => 'pending', 'new' => 'paid']],
            'metadata'      => ['ip' => '127.0.0.1'],
            'success'       => true,
            'retentionDays' => 30,
            'errorClass'    => null,
            'errorMessage'  => null,
            'traceId'       => '4bf92f3577b34da6a3ce929d0e0e4736',
            'spanId'        => '00f067aa0ba902b7',
            'traceParent'   => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'source'        => self::source(),
        ], $overrides));
    }

    /**
     * The default source, with the fields the filters read overridable. Pass it as the `source` override.
     */
    public static function source(
        string $serviceName = 'orders-api',
        string $executionType = 'http',
        string $executionName = 'orders.store',
    ): AuditSource {
        return new AuditSource(
            serviceName: $serviceName,
            serviceEnvironment: 'testing',
            execution: new ExecutionOrigin($executionType, $executionName, 'App\\Http\\Controllers\\OrderController@store'),
        );
    }
}
