<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts\Storage;

use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;

interface ActivityLogStore
{
    public function write(ActivityLogData $data): void;

    /**
     * @param  iterable<ActivityLogData>  $items
     */
    public function writeMany(iterable $items): void;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array;

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $eventId): ?array;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function overview(array $filters): ActivityLogOverview;

    /**
     * @return array{actions: list<string>, actor_types: list<string>, entity_types: list<string>, services: list<string>, executions: list<string>}
     */
    public function filterOptions(): array;

    /**
     * Deletes records whose retention has expired; returns the number deleted.
     */
    public function prune(): int;
}
