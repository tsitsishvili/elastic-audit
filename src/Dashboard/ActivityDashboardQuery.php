<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Dashboard;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

class ActivityDashboardQuery
{
    private const MAX_PER_PAGE = 200;

    /**
     * Sortable fields mapped to their type, sent as `unmapped_type` so older indexes
     * behind the read alias that predate a field do not fail the whole search.
     */
    private const SORT_FIELDS = [
        '@timestamp'   => 'date',
        'service.name' => 'keyword',
        'actor.type'   => 'keyword',
        'action'       => 'keyword',
        'entity.type'  => 'keyword',
        'success'      => 'boolean',
    ];

    /**
     * Elasticsearch refuses a search where `from + size` exceeds
     * `index.max_result_window` (10000 by default). Deep pages are clamped to
     * the last reachable one so browsing far into a large result set stops
     * paging instead of raising a query error.
     */
    private const MAX_RESULT_WINDOW = 10000;

    /**
     * Search params that make a missing index or alias answer with no hits instead of index_not_found,
     * so a log type that was never enabled reads as empty rather than as a failure.
     */
    private const MISSING_INDEX_IS_EMPTY = ['ignore_unavailable' => true, 'allow_no_indices' => true];

    public function __construct(
        private readonly LogElasticsearchClientInterface $client,
        private readonly string $readAlias,
    ) {}

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        $page    = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        // An unknown field falls back to newest first, whatever direction came with it.
        $known     = isset(self::SORT_FIELDS[$sortField]);
        $sortField = $known ? $sortField : '@timestamp';
        $sortDir   = $known && in_array($sortDir, ['asc', 'desc'], true) ? $sortDir : 'desc';

        $sort = [[$sortField => ['order' => $sortDir, 'unmapped_type' => self::SORT_FIELDS[$sortField]]]];

        // Newest first within ties, so pages stay stable when many rows share a value.
        if ($sortField !== '@timestamp') {
            $sort[] = ['@timestamp' => ['order' => 'desc']];
        }

        $result = $this->client->search([
            'index' => $this->readAlias,
            ...self::MISSING_INDEX_IS_EMPTY,
            'body' => [
                'track_total_hits' => true,
                'from'             => ($this->offsetPage($page, $perPage) - 1) * $perPage,
                'size'             => $perPage,
                'sort'             => $sort,
                'query'            => ['bool' => ['filter' => $this->filterClauses($filters)]],
            ],
        ]);

        return [
            'hits' => array_map(
                static fn (array $hit): array => ($hit['_source'] ?? []) + ['_id' => $hit['_id'] ?? null],
                $result['hits']['hits'] ?? [],
            ),
            'total' => (int) ($result['hits']['total']['value'] ?? 0),
        ];
    }

    public function find(string $eventId): ?array
    {
        $result = $this->client->search([
            'index' => $this->readAlias,
            ...self::MISSING_INDEX_IS_EMPTY,
            'body' => [
                'size'  => 1,
                'query' => ['term' => ['event_id' => $eventId]],
            ],
        ]);

        $hit = $result['hits']['hits'][0] ?? null;

        if ($hit === null) {
            return null;
        }

        return ($hit['_source'] ?? []) + ['_id' => $hit['_id'] ?? null];
    }

    public function metrics(array $filters): array
    {
        $dateHistogram = [
            'field'             => '@timestamp',
            'calendar_interval' => in_array($filters['interval'] ?? null, ['1h', '1d'], true) ? $filters['interval'] : '1h',
            'min_doc_count'     => 0,
            'time_zone'         => $filters['timezone'] ?? 'UTC',
        ];

        if (! empty($filters['from']) && ! empty($filters['to'])) {
            $dateHistogram['extended_bounds'] = [
                'min' => $filters['from'],
                'max' => $filters['to'],
            ];
        }

        $result = $this->client->search([
            'index' => $this->readAlias,
            'body'  => [
                'size'             => 0,
                'track_total_hits' => true,
                'query'            => ['bool' => ['filter' => $this->filterClauses($filters)]],
                'aggs'             => [
                    'by_action'        => ['terms' => ['field' => 'action', 'size' => 20]],
                    'distinct_actions' => ['cardinality' => ['field' => 'action']],
                    'by_actor'         => ['terms' => ['field' => 'actor.type', 'size' => 10]],
                    'by_source'        => ['terms' => ['field' => 'source.name', 'size' => 20]],
                    'success'          => ['terms' => ['field' => 'success', 'size' => 2]],
                    'over_time'        => [
                        'date_histogram' => $dateHistogram,
                        'aggs'           => [
                            'success' => ['terms' => ['field' => 'success', 'size' => 2]],
                        ],
                    ],
                ],
            ],
        ]);

        return [
            'total' => (int) ($result['hits']['total']['value'] ?? 0),
            'aggs'  => $result['aggregations'] ?? [],
        ];
    }

    public function filterOptions(): array
    {
        $result = $this->client->search([
            'index' => $this->readAlias,
            'body'  => [
                'size' => 0,
                'aggs' => [
                    'actions'         => ['terms' => ['field' => 'action', 'size' => 100]],
                    'actor_types'     => ['terms' => ['field' => 'actor.type', 'size' => 10]],
                    'entity_types'    => ['terms' => ['field' => 'entity.type', 'size' => 50]],
                    'services'        => ['terms' => ['field' => 'service.name', 'size' => 100]],
                    'executions'      => ['terms' => ['field' => 'execution.type', 'size' => 10]],
                    'source_names'    => ['terms' => ['field' => 'source.name', 'size' => 200]],
                    'source_apps'     => ['terms' => ['field' => 'source.app', 'size' => 50]],
                    'source_runtimes' => ['terms' => ['field' => 'source.runtime', 'size' => 10]],
                ],
            ],
        ]);

        $aggs = $result['aggregations'] ?? [];

        return [
            'actions'         => array_column($aggs['actions']['buckets'] ?? [], 'key'),
            'actor_types'     => array_column($aggs['actor_types']['buckets'] ?? [], 'key'),
            'entity_types'    => array_column($aggs['entity_types']['buckets'] ?? [], 'key'),
            'services'        => array_column($aggs['services']['buckets'] ?? [], 'key'),
            'executions'      => array_column($aggs['executions']['buckets'] ?? [], 'key'),
            'source_names'    => array_column($aggs['source_names']['buckets'] ?? [], 'key'),
            'source_apps'     => array_column($aggs['source_apps']['buckets'] ?? [], 'key'),
            'source_runtimes' => array_column($aggs['source_runtimes']['buckets'] ?? [], 'key'),
        ];
    }

    private function filterClauses(array $filters): array
    {
        $clauses = [];

        $termFields = [
            'action'         => 'action',
            'actor_type'     => 'actor.type',
            'actor_id'       => 'actor.id',
            'entity_type'    => 'entity.type',
            'entity_id'      => 'entity.id',
            'request_id'     => 'request_id',
            'trace_id'       => 'trace.id',
            'service'        => 'service.name',
            'execution_type' => 'execution.type',
            'execution_name' => 'execution.name',
            'source'         => 'source.name',
            'source_app'     => 'source.app',
            'source_runtime' => 'source.runtime',
        ];

        foreach ($termFields as $key => $field) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $clauses[] = ['term' => [$field => (string) $filters[$key]]];
            }
        }

        if (isset($filters['success']) && $filters['success'] !== '') {
            $clauses[] = ['term' => ['success' => filter_var($filters['success'], FILTER_VALIDATE_BOOL)]];
        }

        if (isset($filters['exclude_action_prefix']) && $filters['exclude_action_prefix'] !== '') {
            $clauses[] = ['bool' => ['must_not' => [['prefix' => ['action' => (string) $filters['exclude_action_prefix']]]]]];
        }

        $range = [];

        if (! empty($filters['from'])) {
            $range['gte'] = $filters['from'];
        }

        if (! empty($filters['to'])) {
            $range['lte'] = $filters['to'];
        }

        if ($range !== []) {
            if (! empty($filters['timezone'])) {
                $range['time_zone'] = $filters['timezone'];
            }

            $clauses[] = ['range' => ['@timestamp' => $range]];
        }

        return $clauses;
    }

    /**
     * The highest page whose window Elasticsearch will still serve.
     */
    private function offsetPage(int $page, int $perPage): int
    {
        return max(1, min(max(1, $page), intdiv(self::MAX_RESULT_WINDOW, max(1, $perPage))));
    }
}
