<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Mcp\AccessDenied;
use Tsitsishvili\ElasticAudit\Mcp\DocumentShaper;

#[IsReadOnly]
final class GetEventTool extends AuditTool
{
    protected string $name = 'get_event';

    protected string $description = 'Fetch one activity or HTTP log entry by its event_id, as returned by search_activity or search_http_logs.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'source'   => $schema->string()->enum(['activity', 'http'])->description('Which log the event is in.')->required(),
            'event_id' => $schema->string()->description('The event_id of the entry.')->required(),
        ];
    }

    protected function sources(): array
    {
        return [DashboardAccess::ACTIVITY, DashboardAccess::HTTP];
    }

    protected function rules(): array
    {
        return [
            'source'   => 'required|in:activity,http',
            'event_id' => 'required|string|max:200',
        ];
    }

    protected function answer(array $arguments, array $allowed): array
    {
        $source = $arguments['source'];

        if (! in_array($source, $allowed, true)) {
            throw new AccessDenied;
        }

        $doc = $source === DashboardAccess::ACTIVITY
            ? app(ActivityDashboardQuery::class)->find($arguments['event_id'])
            : app(HttpLogDashboardQuery::class)->find($arguments['event_id']);

        if ($doc !== null && $source === DashboardAccess::ACTIVITY
            && str_starts_with((string) data_get($doc, 'action'), self::EXCLUDED_ACTION_PREFIX)) {
            $doc = null;
        }

        $event = match (true) {
            $doc === null                         => null,
            $source === DashboardAccess::ACTIVITY => DocumentShaper::activity($doc),
            default                               => DocumentShaper::httpDetail($doc, (bool) config('elastic_audit_mcp.include_http_bodies')),
        };

        return [
            'result' => $event === null ? ['found' => false] : ['found' => true, 'source' => $source, 'event' => $event],
            'count'  => $event === null ? 0 : 1,
            'hidden' => $this->hiddenSources($allowed),
        ];
    }
}
