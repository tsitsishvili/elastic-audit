<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Dashboard\TraceLookup;
use Tsitsishvili\ElasticAudit\Dashboard\TraceTimeline;
use Tsitsishvili\ElasticAudit\Mcp\DocumentShaper;

#[IsReadOnly]
final class ExplainTraceTool extends AuditTool
{
    private const AUDIT_ROWS_PER_SOURCE = 50;

    private const MAX_SPANS = 200;

    protected string $name = 'explain_trace';

    protected string $description = 'Show everything that happened in one request: its activity entries, outgoing HTTP calls and timed spans, in order. Accepts a trace ID, a traceparent header or a request ID.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('A 32-character trace ID, a traceparent header value, or a request ID.')->required(),
        ];
    }

    protected function sources(): array
    {
        return [DashboardAccess::ACTIVITY, DashboardAccess::HTTP, DashboardAccess::METRICS];
    }

    protected function rules(): array
    {
        return ['id' => 'required|string|min:1|max:200'];
    }

    protected function answer(array $arguments, array $allowed): array
    {
        $id     = trim($arguments['id']);
        $audit  = array_values(array_intersect([DashboardAccess::HTTP, DashboardAccess::ACTIVITY], $allowed));
        $hidden = $this->hiddenSources($allowed);

        $traceId = TraceLookup::traceId($id);

        if ($traceId === null) {
            $lookup = app(TraceLookup::class)->matches($id, $audit);

            // Every queried source failed: an outage, not an empty answer.
            if ($audit !== [] && count($lookup['failed']) === count($audit)) {
                throw new RuntimeException('Every trace source failed.');
            }

            $found = array_values(array_filter($lookup['matches'], fn (array $match): bool => ! $this->isMcpRecord($match)));

            if (($traceId = TraceLookup::firstTraceId($found)) === null) {
                return [
                    'result' => [
                        'found'    => $found !== [],
                        'trace_id' => null,
                        'matches'  => array_map(fn (array $match): array => [
                            'source' => $match['source'],
                            'doc'    => $match['source'] === DashboardAccess::ACTIVITY
                                ? DocumentShaper::activity($match['doc'])
                                : DocumentShaper::httpSummary($match['doc']),
                        ], $found),
                        'incomplete' => $lookup['failed'] !== [],
                        'failed'     => $lookup['failed'],
                        'hidden'     => $hidden,
                    ],
                    'count'  => count($found),
                    'hidden' => $hidden,
                ];
            }
        }

        return $this->trace($traceId, $allowed, $audit, $hidden);
    }

    /**
     * @param  list<string>  $allowed
     * @param  list<string>  $audit  allowed audit sources
     * @param  list<string>  $hidden
     */
    private function trace(string $traceId, array $allowed, array $audit, array $hidden): array
    {
        $failed       = [];
        $truncated    = [];
        $metrics      = [];
        $metricsTotal = 0;
        $docs         = [DashboardAccess::HTTP => [], DashboardAccess::ACTIVITY => []];

        $attempt = function (string $source, callable $read) use (&$failed): ?array {
            try {
                return $read();
            } catch (Throwable $exception) {
                Log::error('Elastic Audit MCP trace query failed', ['source' => $source, 'error' => $exception->getMessage()]);
                $failed[] = $source;

                return null;
            }
        };

        $spans = in_array(DashboardAccess::METRICS, $allowed, true) && app()->bound(TraceSpanSource::class);

        if ($spans
            && ($result = $attempt(DashboardAccess::METRICS, fn () => app(TraceSpanSource::class)->forTrace($traceId))) !== null) {
            $metrics      = $result['hits'];
            $metricsTotal = $result['total'];

            if ($result['total'] > count($metrics)) {
                $truncated[DashboardAccess::METRICS] = $result['total'];
            }
        }

        foreach ($audit as $source) {
            $filters  = ['trace_id' => $traceId];
            $contract = $source === DashboardAccess::ACTIVITY ? ActivityLogStore::class : HttpLogStore::class;

            if ($source === DashboardAccess::ACTIVITY) {
                $filters['exclude_action_prefix'] = self::EXCLUDED_ACTION_PREFIX;
            }

            // The store is resolved inside the attempt, so a driver that no installed package provides fails this source only.
            if (($result = $attempt($source, fn () => app($contract)->search($filters, 1, self::AUDIT_ROWS_PER_SOURCE, '@timestamp', 'asc'))) === null) {
                continue;
            }

            $docs[$source] = $result['hits'];

            if ($result['total'] > count($result['hits'])) {
                $truncated[$source] = $result['total'];
            }
        }

        $queried = count($audit) + ($spans ? 1 : 0);

        // Nothing could be read at all: that is an outage, not an empty trace.
        if ($queried > 0 && count($failed) === $queried) {
            throw new RuntimeException('Every trace source failed.');
        }

        $timeline = TraceTimeline::build($metrics, $docs[DashboardAccess::HTTP], $docs[DashboardAccess::ACTIVITY]);
        $budget   = self::MAX_SPANS;
        $spanRows = array_sum(array_map(
            static fn (array $row): int => in_array($row['kind'], ['activity', 'http'], true) ? 0 : 1 + count($row['children'] ?? []),
            $timeline['rows'],
        ));
        $rows = [];

        foreach ($timeline['rows'] as $row) {
            if ($row['kind'] === 'activity' || $row['kind'] === 'http') {
                $shaped = $row['kind'] === 'activity' ? DocumentShaper::activity($row['doc']) : DocumentShaper::httpSummary($row['doc']);
                $rows[] = ['kind' => $row['kind'], 'offset_ms' => $row['offset_ms']] + $shaped;

                continue;
            }

            if ($budget > 0) {
                $rows[] = $this->span($row, $budget);
            }
        }

        // The span budget cut spans that Elasticsearch did return: report it like a short fetch.
        if (self::MAX_SPANS - $budget < $spanRows) {
            $truncated[DashboardAccess::METRICS] = max($metricsTotal, count($metrics));
        }

        return [
            'result' => [
                'found'     => $rows !== [],
                'trace_id'  => $traceId,
                'rows'      => $rows,
                'truncated' => $truncated,
                'hidden'    => $hidden,
                'failed'    => $failed,
            ],
            'count'  => count($rows),
            'hidden' => $hidden,
        ];
    }

    /** A metrics row shaped as a span; children beyond the shared budget are dropped. */
    private function span(array $row, int &$budget): array
    {
        $budget--;
        $children        = $row['children'] ?? [];
        $row['children'] = [];
        $shaped          = DocumentShaper::span($row);

        foreach ($children as $child) {
            if ($budget <= 0) {
                break;
            }

            $shaped['children'][] = $this->span($child, $budget);
        }

        return $shaped;
    }

    /** @param array{source: string, doc: array<string, mixed>} $match */
    private function isMcpRecord(array $match): bool
    {
        return $match['source'] === DashboardAccess::ACTIVITY
            && str_starts_with((string) data_get($match['doc'], 'action'), self::EXCLUDED_ACTION_PREFIX);
    }
}
