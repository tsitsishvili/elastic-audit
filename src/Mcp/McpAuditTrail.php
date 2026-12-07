<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\Services\ActivityLogger;

/**
 * Records every MCP tool call: to the activity log when it is captured, otherwise to the Laravel log.
 */
final class McpAuditTrail
{
    public const ACTION = 'elastic_audit.mcp.tool_called';

    public const ENTITY_TYPE = 'elastic_audit_mcp';

    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $hidden
     */
    public function record(string $tool, array $arguments, bool $success, int $count, array $hidden, ?string $client): void
    {
        [$actorType, $actorId] = $this->actor(Auth::user());

        $metadata = [
            'arguments'      => $arguments,
            'result_count'   => $count,
            'hidden_sources' => $hidden,
            'client'         => $client,
        ];

        if (! ElasticAuditMcp::captured(DashboardAccess::ACTIVITY)) {
            Log::info('Elastic Audit MCP tool call', ['tool' => $tool, 'success' => $success, ...$metadata, 'actor' => ['type' => $actorType, 'id' => $actorId]]);

            return;
        }

        $this->logger->record(
            self::ACTION,
            ActivityLogContext::forActor($actorType, $actorId, self::ENTITY_TYPE, $tool),
            metadata: $metadata,
            success: $success,
        );
    }

    /** @return array{string, int|string|null} */
    private function actor(?Authenticatable $user): array
    {
        if ($user === null) {
            return ['guest', null];
        }

        return [$user instanceof Model ? $user->getMorphClass() : $user::class, $user->getAuthIdentifier()];
    }
}
