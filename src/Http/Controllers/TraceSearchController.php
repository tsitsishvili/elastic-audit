<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tsitsishvili\ElasticAudit\Dashboard\ActivityDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Dashboard\HttpLogDashboardQuery;
use Tsitsishvili\ElasticAudit\Dashboard\TraceLookup;

/** Resolves a pasted trace ID, traceparent, request ID or event ID to the page that shows it. */
final class TraceSearchController
{
    private const SOURCES = [
        DashboardAccess::HTTP     => ['show' => 'http-logs.logs.show', 'index' => 'http-logs.logs.index'],
        DashboardAccess::ACTIVITY => ['show' => 'activity-logs.logs.show', 'index' => 'activity-logs.logs.index'],
    ];

    public function __invoke(
        Request $request,
        HttpLogDashboardQuery $http,
        ActivityDashboardQuery $activity,
        DashboardAccess $access,
    ): Response {
        $raw = $request->query('id');
        $id  = is_string($raw) ? trim($raw) : '';

        if ($id === '') {
            return redirect()->route('elastic-audit-metrics.overview');
        }

        if (($traceId = TraceLookup::traceId($id)) !== null) {
            return redirect()->route('elastic-audit-metrics.traces.show', $traceId);
        }

        // Only sources the viewer could open themselves are searched; a match never leads into a closed dashboard.
        $allowed = array_values(array_filter(
            [DashboardAccess::HTTP, DashboardAccess::ACTIVITY],
            static fn (string $source): bool => $access->allows($request, $source),
        ));

        ['matches' => $found, 'failed' => $failed] = (new TraceLookup($http, $activity))->matches($id, $allowed);

        if (($traceId = TraceLookup::firstTraceId($found)) !== null) {
            return redirect()->route('elastic-audit-metrics.traces.show', $traceId);
        }

        if ($found !== []) {
            $source = $found[0]['source'];
            $inside = array_filter($found, static fn (array $match): bool => $match['source'] === $source);

            return count($inside) === 1
                ? redirect()->route(self::SOURCES[$source]['show'], $found[0]['doc']['event_id'])
                : redirect()->route(self::SOURCES[$source]['index'], ['request_id' => $id]);
        }

        return response()->view('elastic-audit::metrics.search-miss', ['id' => $id, 'incomplete' => $failed !== []], 404);
    }
}
