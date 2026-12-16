<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Fixtures;

use Closure;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ActivityLogMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\HttpLogMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchSchemaInspectorInterface;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\MetricMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ProfileMapping;

/**
 * In-memory test double for the logs Elasticsearch client. Records every search
 * call and returns a configurable response so tests can drive the dashboard
 * without a live cluster.
 */
class FakeLogElasticsearchClient implements LogElasticsearchClientInterface, LogElasticsearchSchemaInspectorInterface
{
    /** @var list<array<string, mixed>> Captured params from every search() call. */
    public array $searchCalls = [];

    /** @var array<string, mixed> Default response returned from search(). */
    public array $searchResponse = [
        'hits' => ['total' => ['value' => 0], 'hits' => []],
    ];

    /** @var list<array<string, mixed>> Captured params from every bulk() call. */
    public array $bulks = [];

    /** @var list<array<string, mixed>> Captured params from every index() call. */
    public array $indexed = [];

    /** @var list<array<string, mixed>> Captured params from every deleteByQuery() call. */
    public array $deleteCalls = [];

    /** @var list<array<string, mixed>> Responses returned from deleteByQuery(), in order. */
    public array $deleteResponses = [];

    /** Optional resolver to return different responses per call. */
    public ?Closure $searchResolver = null;

    public function ping(): bool
    {
        return true;
    }

    public function search(array $params): array
    {
        $this->searchCalls[] = $params;

        if ($this->searchResolver !== null) {
            return ($this->searchResolver)($params);
        }

        return $this->searchResponse;
    }

    public function lastSearch(): array
    {
        return $this->searchCalls[array_key_last($this->searchCalls)] ?? [];
    }

    public function index(array $params): void
    {
        $this->indexed[] = $params;
    }

    public function bulk(array $params): void
    {
        $this->bulks[] = $params;
    }

    public function deleteByQuery(array $params): array
    {
        $this->deleteCalls[] = $params;

        return array_shift($this->deleteResponses) ?? [];
    }

    public function createIndex(array $params): array
    {
        return [];
    }

    public function putIndexTemplate(string $name, array $template): void {}

    public function existsIndex(string $index): bool
    {
        return true;
    }

    public function putAlias(string $index, string $name, array $params = []): void {}

    public function existsAlias(string $name): bool
    {
        return true;
    }

    /**
     * A single-generation alias as this package version provisions it: the
     * write alias carries no explicit is_write_index flag.
     */
    public function getAlias(string $name): array
    {
        $baseName = str_ends_with($name, '_write') ? substr($name, 0, -6) : $name;

        return [
            "{$baseName}-000001" => [
                'aliases' => [
                    $name => [],
                ],
            ],
        ];
    }

    public function getMapping(string $index): array
    {
        return [
            $index => [
                'mappings' => $this->mappingFor($index),
            ],
        ];
    }

    public function getIndexTemplate(string $name): array
    {
        return [
            'index_templates' => [[
                'name'           => $name,
                'index_template' => [
                    'template' => [
                        'mappings' => $this->mappingFor($name),
                    ],
                ],
            ]],
        ];
    }

    public function updateAliases(array $actions): void {}

    public function putLifecyclePolicy(string $name, array $policy): void {}

    public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
    {
        return [];
    }

    private function mappingFor(string $name): array
    {
        if (str_contains($name, 'activity')) {
            return ActivityLogMapping::get();
        }

        if (str_contains($name, 'metrics')) {
            return MetricMapping::get();
        }

        if (str_contains($name, 'profiles')) {
            return ProfileMapping::get();
        }

        return HttpLogMapping::get();
    }
}
