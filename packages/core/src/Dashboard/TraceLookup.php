<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Dashboard;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;

/** Resolves a pasted trace ID, traceparent or request ID to a trace ID or to the audit entries that carry it. */
final class TraceLookup
{
    private const TRACEPARENT = '/^[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}$/i';

    private const TRACE_ID = '/^[0-9a-f]{32}$/i';

    public function __construct(
        private readonly Container $container,
    ) {}

    /** The lower-case trace ID of a traceparent or a 32-hex value, otherwise null. */
    public static function traceId(string $id): ?string
    {
        if (preg_match(self::TRACEPARENT, $id, $parts) === 1) {
            $id = $parts[1];
        }

        return preg_match(self::TRACE_ID, $id) === 1 ? strtolower($id) : null;
    }

    /**
     * @param  list<string>  $sources  DashboardAccess::HTTP and/or ACTIVITY, searched in this order
     * @return array{matches: list<array{source: string, doc: array<string, mixed>}>, failed: list<string>}
     */
    public function matches(string $id, array $sources, int $perSource = 25): array
    {
        $found  = [];
        $failed = [];

        foreach ([DashboardAccess::HTTP => HttpLogStore::class, DashboardAccess::ACTIVITY => ActivityLogStore::class] as $source => $contract) {
            if (! in_array($source, $sources, true)) {
                continue;
            }

            try {
                // Resolved here, so a driver that no installed package provides fails this source only.
                $query = $this->container->make($contract);
                $docs  = $query->search(['request_id' => $id], 1, $perSource)['hits'];

                if (($event = $query->find($id)) !== null && ! in_array($event['event_id'] ?? null, array_column($docs, 'event_id'), true)) {
                    $docs[] = $event;
                }
            } catch (Throwable $exception) {
                // One failing source must not break the search of the other.
                Log::error('Elastic Audit trace search query failed', ['source' => $source, 'error' => $exception->getMessage()]);
                $failed[] = $source;

                continue;
            }

            foreach ($docs as $doc) {
                $found[] = ['source' => $source, 'doc' => $doc];
            }
        }

        return ['matches' => $found, 'failed' => $failed];
    }

    /**
     * Explicit trace ids may be any string, but only a W3C id has a trace page; others count as untraced.
     *
     * @param  list<array{source: string, doc: array<string, mixed>}>  $matches
     */
    public static function firstTraceId(array $matches): ?string
    {
        $traced = array_filter($matches, static fn (array $match): bool => is_string($match['doc']['trace']['id'] ?? null)
            && preg_match(self::TRACE_ID, $match['doc']['trace']['id']) === 1);
        usort($traced, static fn (array $a, array $b): int => strcmp((string) ($a['doc']['@timestamp'] ?? ''), (string) ($b['doc']['@timestamp'] ?? '')));

        return $traced === [] ? null : strtolower($traced[0]['doc']['trace']['id']);
    }
}
