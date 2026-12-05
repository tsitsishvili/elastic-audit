<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Mcp\McpAuditTrail;

#[IsReadOnly]
final class ListFilterValuesTool extends AuditTool
{
    protected string $name = 'list_filter_values';

    protected string $description = 'List the values that exist for the filters of search_activity and search_http_logs: actions, actor types, entity types, providers, event types, services and execution types, per log.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function sources(): array
    {
        return [DashboardAccess::ACTIVITY, DashboardAccess::HTTP];
    }

    protected function rules(): array
    {
        return [];
    }

    protected function answer(array $arguments, array $allowed): array
    {
        $result = [];

        foreach ($allowed as $source) {
            $result[$source] = $source === DashboardAccess::ACTIVITY
                ? app(ActivityDashboardQuery::class)->filterOptions()
                : app(HttpLogDashboardQuery::class)->filterOptions();
        }

        if (isset($result[DashboardAccess::ACTIVITY]['actions'])) {
            $result[DashboardAccess::ACTIVITY]['actions'] = array_values(array_filter(
                $result[DashboardAccess::ACTIVITY]['actions'],
                fn ($action): bool => ! str_starts_with((string) $action, self::EXCLUDED_ACTION_PREFIX),
            ));
        }

        if (isset($result[DashboardAccess::ACTIVITY]['entity_types'])) {
            $result[DashboardAccess::ACTIVITY]['entity_types'] = array_values(array_filter(
                $result[DashboardAccess::ACTIVITY]['entity_types'],
                fn ($type): bool => $type !== McpAuditTrail::ENTITY_TYPE,
            ));
        }

        $hidden = $this->hiddenSources($allowed);

        return [
            'result' => $result + ['hidden' => $hidden],
            'count'  => count($result),
            'hidden' => $hidden,
        ];
    }
}
