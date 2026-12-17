<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;

class ActivityDashboardController
{
    /** Selectable time windows for the overview, keyed by query value. */
    private const RANGES = [
        '24h' => ['label' => 'Last 24 hours', 'sub' => 'last 24h', 'since' => '-24 hours'],
        '7d'  => ['label' => 'Last 7 days',   'sub' => 'last 7d',  'since' => '-7 days'],
        '30d' => ['label' => 'Last 30 days',  'sub' => 'last 30d', 'since' => '-30 days'],
        '90d' => ['label' => 'Last 90 days',  'sub' => 'last 90d', 'since' => '-90 days'],
    ];

    /** Selectable histogram bucket sizes for the throughput chart. */
    private const INTERVALS = ['1h' => 'Per hour', '1d' => 'Per day'];

    /** Sortable log columns, mapped from query value to the Elasticsearch field. */
    private const SORTS = [
        'time'   => '@timestamp',
        'source' => 'service.name',
        'actor'  => 'actor.type',
        'action' => 'action',
        'entity' => 'entity.type',
        'result' => 'success',
    ];

    /** Selectable page sizes for the log list. */
    private const PER_PAGE_OPTIONS = [25, 50, 100];

    public function __construct(
        private readonly Container $container,
    ) {}

    public function overview(Request $request): View
    {
        $range    = $request->query->getString('range', '24h');
        $isCustom = $range === 'custom';
        $range    = ($isCustom || isset(self::RANGES[$range])) ? $range : '24h';

        $interval = $request->query->getString('interval', '');
        $interval = isset(self::INTERVALS[$interval]) ? $interval : ($range === '24h' ? '1h' : '1d');

        $filters             = $this->filters($request);
        $filters['interval'] = $interval;
        $filters['timezone'] = (string) (config('app.timezone') ?: 'UTC');

        if (! $isCustom) {
            $now             = Carbon::now();
            $filters['from'] = $now->copy()->modify(self::RANGES[$range]['since'])->toIso8601String();
            $filters['to']   = $now->toIso8601String();
        }

        $error    = null;
        $overview = ActivityLogOverview::empty();

        try {
            $overview = $this->store()->overview($filters);
        } catch (Throwable $e) {
            $error = $this->queryError($e);
        }

        return view('elastic-audit::activity.overview', [
            'filters'   => $filters,
            'overview'  => $overview,
            'timezone'  => $filters['timezone'],
            'error'     => $error,
            'range'     => $range,
            'interval'  => $interval,
            'ranges'    => self::RANGES,
            'intervals' => self::INTERVALS,
        ]);
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $page    = max(1, (int) $request->query('page', 1));

        $sort = $request->query->getString('sort', 'time');
        $sort = isset(self::SORTS[$sort]) ? $sort : 'time';
        $dir  = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        $defaultPerPage = (int) config('activity_logs.dashboard.per_page', 25);
        $perPage        = (int) $request->query('per_page', $defaultPerPage);
        $perPage        = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : $defaultPerPage;

        $timezone = (string) (config('app.timezone') ?: 'UTC');

        $error   = null;
        $logs    = [];
        $total   = 0;
        $options = [
            'actions'      => [],
            'actor_types'  => [],
            'entity_types' => [],
            'services'     => [],
            'executions'   => [],
        ];

        try {
            $store   = $this->store();
            $result  = $store->search([...$filters, 'timezone' => $timezone], $page, $perPage, self::SORTS[$sort], $dir);
            $logs    = $result['hits'];
            $total   = $result['total'];
            $options = $store->filterOptions();
        } catch (Throwable $e) {
            $error = $this->queryError($e);
        }

        return view('elastic-audit::activity.index', [
            'filters'        => $filters,
            'logs'           => $logs,
            'total'          => $total,
            'page'           => $page,
            'perPage'        => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'sort'           => $sort,
            'dir'            => $dir,
            'timezone'       => $timezone,
            'options'        => $options,
            'error'          => $error,
        ]);
    }

    public function show(Request $request, string $eventId): View
    {
        $timezone = (string) (config('app.timezone') ?: 'UTC');

        try {
            $log = $this->store()->find($eventId);
        } catch (Throwable $e) {
            return view('elastic-audit::activity.show', [
                'log'      => null,
                'timezone' => $timezone,
                'error'    => $this->queryError($e),
            ]);
        }

        abort_if($log === null, 404);

        return view('elastic-audit::activity.show', [
            'log'      => $log,
            'timezone' => $timezone,
            'error'    => null,
        ]);
    }

    /**
     * Resolved inside each read's error handling: a driver that no installed package provides
     * then shows the generic store error instead of failing the whole page.
     */
    private function store(): ActivityLogStore
    {
        return $this->container->make(ActivityLogStore::class);
    }

    /**
     * Store errors may expose internal hostnames and index details,
     * so only the application log receives the original message.
     */
    private function queryError(Throwable $e): string
    {
        Log::error('Elastic Audit activity dashboard query failed', ['error' => $e->getMessage()]);

        return 'Failed to query the audit log store. Check the application log for details.';
    }

    /**
     * Extract recognized filter values from the request query string.
     *
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $keys = [
            'action', 'actor_type', 'actor_id', 'entity_type', 'entity_id',
            'request_id', 'trace_id', 'service', 'execution_type',
            'execution_name', 'success', 'from', 'to',
        ];

        $filters = [];

        foreach ($keys as $key) {
            $value = $request->query($key);

            if (is_string($value) && $value !== '') {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }
}
