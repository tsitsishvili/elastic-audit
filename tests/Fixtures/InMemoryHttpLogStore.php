<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Fixtures;

use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;

/**
 * Test double that keeps records in memory, keyed by event_id.
 */
final class InMemoryHttpLogStore implements HttpLogStore
{
    /** @var array<string, array<string, mixed>> */
    public array $records = [];

    public ?HttpLogOverview $overview = null;

    public int $pruneResult = 0;

    public function write(HttpLogData $data): void
    {
        $this->records[$data->eventId] = HttpLogRecord::fromData($data) + ['_id' => $data->eventId];
    }

    public function writeMany(iterable $items): void
    {
        foreach ($items as $item) {
            $this->write($item);
        }
    }

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        $paths = [
            'request_id' => 'request_id',
            'trace_id'   => 'trace.id',
            'event_id'   => 'event_id',
            'provider'   => 'provider',
        ];

        $hits = array_filter($this->records, function (array $record) use ($filters, $paths): bool {
            foreach ($paths as $key => $path) {
                $wanted = $filters[$key] ?? null;

                if ($wanted === null || $wanted === '' || $wanted === []) {
                    continue;
                }

                if ((string) data_get($record, $path) !== (string) $wanted) {
                    return false;
                }
            }

            return true;
        });

        usort($hits, fn (array $a, array $b): int => strcmp((string) $b['@timestamp'], (string) $a['@timestamp']));

        return [
            'hits'  => array_slice($hits, (max($page, 1) - 1) * $perPage, $perPage),
            'total' => count($hits),
        ];
    }

    public function find(string $eventId): ?array
    {
        return $this->records[$eventId] ?? null;
    }

    public function overview(array $filters): HttpLogOverview
    {
        return $this->overview ?? HttpLogOverview::empty();
    }

    public function filterOptions(): array
    {
        return ['providers' => [], 'event_types' => [], 'services' => [], 'executions' => []];
    }

    public function prune(): int
    {
        return $this->pruneResult;
    }
}
