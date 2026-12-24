<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Dashboard;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

/**
 * Read-side queries for the dashboard. Builds Elasticsearch requests against the
 * read alias and normalizes the responses into plain arrays for the views.
 */
class HttpLogDashboardQuery
{
    /** Hard cap on page size to protect Elasticsearch from large deep pages. */
    private const MAX_PER_PAGE = 200;

    /**
     * Sortable fields mapped to their type, sent as `unmapped_type` so older indexes
     * behind the read alias that predate a field do not fail the whole search.
     */
    private const SORT_FIELDS = [
        '@timestamp'       => 'date',
        'service.name'     => 'keyword',
        'provider'         => 'keyword',
        'event_type'       => 'keyword',
        'direction'        => 'keyword',
        'http.method'      => 'keyword',
        'http.path'        => 'keyword',
        'http.status_code' => 'short',
        'http.latency_ms'  => 'integer',
        'entity.type'      => 'keyword',
        'success'          => 'boolean',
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

    /**
     * Paginated list of logs matching the given filters, newest first.
     *
     * @param  array<string, mixed>  $filters
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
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

    /**
     * Fetch a single log document by its unique event id.
     *
     * @return array<string, mixed>|null
     */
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

    /**
     * Aggregated metrics for the overview page.
     *
     * @param  array<string, mixed>  $filters
     * @return array{total: int, aggs: array<string, mixed>}
     */
    public function metrics(array $filters): array
    {
        // `calendar_interval` (with `time_zone`) aligns buckets to local wall-clock
        // hour/day boundaries, so the chart axis and tooltip match the app timezone.
        $dateHistogram = [
            'field'             => '@timestamp',
            'calendar_interval' => in_array($filters['interval'] ?? null, ['1h', '1d'], true) ? $filters['interval'] : '1h',
            'min_doc_count'     => 0,
            'time_zone'         => $filters['timezone'] ?? 'UTC',
        ];

        // Stretch the histogram to the full selected window so dates before the first
        // matching document render as zeros instead of being omitted. `min_doc_count: 0`
        // alone only fills gaps between the first and last matching document.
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
                    'by_status_class' => ['terms' => ['field' => 'http.status_class', 'size' => 10]],
                    'by_provider'     => [
                        'terms' => ['field' => 'provider', 'size' => 20],
                        'aggs'  => ['latency_avg' => ['avg' => ['field' => 'http.latency_ms']]],
                    ],
                    'by_direction' => ['terms' => ['field' => 'direction', 'size' => 5]],
                    'by_source'    => ['terms' => ['field' => 'source.name', 'size' => 20]],
                    'success'      => ['terms' => ['field' => 'success', 'size' => 2]],
                    'timeouts'     => ['filter' => ['term' => ['http.timed_out' => true]]],
                    'latency'      => ['stats' => ['field' => 'http.latency_ms']],
                    'latency_pct'  => ['percentiles' => ['field' => 'http.latency_ms', 'percents' => [50, 95, 99]]],
                    'over_time'    => [
                        'date_histogram' => $dateHistogram,
                        'aggs'           => [
                            'by_status_class' => ['terms' => ['field' => 'http.status_class', 'size' => 10]],
                            'latency_avg'     => ['avg' => ['field' => 'http.latency_ms']],
                            'latency_p95'     => ['percentiles' => ['field' => 'http.latency_ms', 'percents' => [95]]],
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

    /**
     * Distinct provider, event, service, execution, and source values for filter dropdowns.
     *
     * @return array{
     *     providers: list<string>,
     *     event_types: list<string>,
     *     services: list<string>,
     *     executions: list<string>,
     *     source_names: list<string>,
     *     source_apps: list<string>,
     *     source_runtimes: list<string>
     * }
     */
    public function filterOptions(): array
    {
        $result = $this->client->search([
            'index' => $this->readAlias,
            'body'  => [
                'size' => 0,
                'aggs' => [
                    'providers'       => ['terms' => ['field' => 'provider', 'size' => 50]],
                    'event_types'     => ['terms' => ['field' => 'event_type', 'size' => 100]],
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
            'providers'       => array_column($aggs['providers']['buckets'] ?? [], 'key'),
            'event_types'     => array_column($aggs['event_types']['buckets'] ?? [], 'key'),
            'services'        => array_column($aggs['services']['buckets'] ?? [], 'key'),
            'executions'      => array_column($aggs['executions']['buckets'] ?? [], 'key'),
            'source_names'    => array_column($aggs['source_names']['buckets'] ?? [], 'key'),
            'source_apps'     => array_column($aggs['source_apps']['buckets'] ?? [], 'key'),
            'source_runtimes' => array_column($aggs['source_runtimes']['buckets'] ?? [], 'key'),
        ];
    }

    /**
     * Translate dashboard filters into Elasticsearch bool `filter` clauses.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function filterClauses(array $filters): array
    {
        $clauses = [];

        $termFields = [
            'provider'       => 'provider',
            'event_type'     => 'event_type',
            'direction'      => 'direction',
            'status_class'   => 'http.status_class',
            'entity_id'      => 'entity.id',
            'request_id'     => 'request_id',
            'external_id'    => 'external.id',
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

        // Timeout is a one-way filter: a truthy value narrows to timed-out requests;
        // an absent/empty value leaves the full result set unfiltered.
        if (isset($filters['timeout']) && filter_var($filters['timeout'], FILTER_VALIDATE_BOOL)) {
            $clauses[] = ['term' => ['http.timed_out' => true]];
        }

        $range = [];

        if (! empty($filters['from'])) {
            $range['gte'] = $filters['from'];
        }

        if (! empty($filters['to'])) {
            $range['lte'] = $filters['to'];
        }

        if ($range !== []) {
            // Interpret zone-less datetimes (e.g. from the `datetime-local` filter inputs)
            // in the app timezone. Values carrying an explicit offset are used as-is by ES.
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
