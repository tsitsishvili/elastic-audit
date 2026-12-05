<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Mcp\DocumentShaper;

#[IsReadOnly]
final class SearchActivityTool extends AuditTool
{
    private const STRING_FILTERS = [
        'entity_type', 'entity_id', 'action', 'actor_type', 'actor_id',
        'service', 'execution_type', 'execution_name', 'trace_id', 'request_id',
    ];

    protected string $name = 'search_activity';

    protected string $description = 'Search the activity log: who changed which record, when, what changed and whether it succeeded. '
        .'For the history of one record, pass entity_type and entity_id with order=asc. All filters are exact matches.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'entity_type'    => $schema->string()->description('Entity type, for example order.'),
            'entity_id'      => $schema->string()->description('Entity ID, as a string.'),
            'action'         => $schema->string()->description('Action name, for example order.updated.'),
            'actor_type'     => $schema->string()->description('Actor type, for example user or system.'),
            'actor_id'       => $schema->string()->description('Actor ID, as a string.'),
            'service'        => $schema->string()->description('Service that recorded the entry.'),
            'execution_type' => $schema->string()->description('Where it ran, for example http, queue, schedule or console.'),
            'execution_name' => $schema->string()->description('Route, job or command name.'),
            'trace_id'       => $schema->string()->description('Trace ID, to see the entries of one request.'),
            'request_id'     => $schema->string()->description('Request ID, to see the entries of one request.'),
            'success'        => $schema->boolean()->description('Only successful (true) or failed (false) entries.'),
            'from'           => $schema->string()->description('Earliest time. ISO 8601. Times without an offset are read in the application timezone; include the offset (e.g. Z) to be exact.'),
            'to'             => $schema->string()->description('Latest time. ISO 8601. Times without an offset are read in the application timezone; include the offset (e.g. Z) to be exact. A bare date includes the whole day.'),
            'order'          => $schema->string()->enum(['asc', 'desc'])->description('By time; desc (newest first) by default.'),
            'page'           => $schema->integer()->min(1)->description('Page number, from 1.'),
            'per_page'       => $schema->integer()->min(1)->max(50)->description('Results per page, 25 by default.'),
        ];
    }

    protected function sources(): array
    {
        return [DashboardAccess::ACTIVITY];
    }

    protected function rules(): array
    {
        return array_fill_keys(self::STRING_FILTERS, 'nullable|string|max:200') + [
            'success'  => 'nullable|boolean',
            'from'     => 'nullable|string|date',
            'to'       => 'nullable|string|date|after_or_equal:from',
            'order'    => 'nullable|in:asc,desc',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ];
    }

    protected function answer(array $arguments, array $allowed): array
    {
        [$page, $perPage] = $this->pagination($arguments);

        $found = app(ActivityDashboardQuery::class)->search(
            ['exclude_action_prefix' => self::EXCLUDED_ACTION_PREFIX, 'timezone' => config('app.timezone')]
                + $this->dateRange($arguments)
                + Arr::only($arguments, [...self::STRING_FILTERS, 'success']),
            $page,
            $perPage,
            '@timestamp',
            $arguments['order'] ?? 'desc',
        );

        return [
            'result' => [
                'total'    => $found['total'],
                'page'     => $page,
                'per_page' => $perPage,
                'results'  => array_map(DocumentShaper::activity(...), $found['hits']),
            ],
            'count'  => count($found['hits']),
            'hidden' => [],
        ];
    }
}
