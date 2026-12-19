<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use Illuminate\Support\Arr;

/**
 * Reduces stored log documents to what an AI client may see: no internal IDs,
 * no full URLs, headers or bodies unless asked, and no SQL statements.
 */
final class DocumentShaper
{
    public const TRUNCATED = '…[truncated]';

    /** @param array<string, mixed> $doc */
    public static function activity(array $doc): array
    {
        return Arr::only($doc, [
            'event_id', '@timestamp', 'actor', 'action', 'entity', 'changes', 'metadata', 'success', 'error', 'execution',
        ]) + ['trace_id' => data_get($doc, 'trace.id')];
    }

    /** @param array<string, mixed> $doc */
    public static function httpSummary(array $doc): array
    {
        return Arr::only($doc, [
            'event_id', '@timestamp', 'provider', 'event_type', 'direction', 'entity', 'external', 'success', 'error', 'execution',
        ]) + [
            'trace_id' => data_get($doc, 'trace.id'),
            'http'     => Arr::only((array) ($doc['http'] ?? []), ['method', 'host', 'path', 'status_code', 'latency_ms', 'timed_out']),
        ];
    }

    /** @param array<string, mixed> $doc */
    public static function httpDetail(array $doc, bool $withBodies): array
    {
        unset($doc['_id']);

        if (! $withBodies) {
            unset($doc['request'], $doc['response']);
        }

        return $doc;
    }

    /** @param array<string, mixed> $row a TraceTimeline row */
    public static function span(array $row): array
    {
        return [
            'kind'        => $row['kind'] ?? null,
            'type'        => $row['type'] ?? null,
            'name'        => $row['doc']['name'] ?? null,
            'outcome'     => $row['doc']['outcome'] ?? null,
            'offset_ms'   => $row['offset_ms'] ?? null,
            'duration_ms' => $row['duration_ms'] ?? null,
            'children'    => array_map(self::span(...), $row['children'] ?? []),
        ];
    }

    public static function truncate(array $value, int $bytes = 2048): array
    {
        array_walk_recursive($value, function (mixed &$item) use ($bytes): void {
            if (is_string($item) && strlen($item) > $bytes) {
                $item = mb_strcut($item, 0, $bytes, 'UTF-8').self::TRUNCATED;
            }
        });

        return $value;
    }
}
