<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ActivityLogMapping;

class ActivityLogMappingTest extends TestCase
{
    public function test_mapping_has_strict_dynamic(): void
    {
        $mapping = ActivityLogMapping::get();
        $this->assertSame('strict', $mapping['dynamic']);
    }

    public function test_mapping_has_required_top_level_fields(): void
    {
        $props = ActivityLogMapping::get()['properties'];

        foreach (['@timestamp', 'event_id', 'schema_version', 'request_id', 'service', 'execution', 'action', 'success', 'retention_days'] as $field) {
            $this->assertArrayHasKey($field, $props, "Missing field: {$field}");
        }
    }

    public function test_mapping_has_actor_with_type_and_id(): void
    {
        $actor = ActivityLogMapping::get()['properties']['actor']['properties'];
        $this->assertSame('keyword', $actor['type']['type']);
        $this->assertSame('keyword', $actor['id']['type']);
    }

    public function test_mapping_contains_schema_metadata(): void
    {
        $this->assertSame(
            ['subsystem' => 'activity_logs', 'schema_version' => 5],
            ActivityLogMapping::get()['_meta']['elastic_audit'],
        );
    }

    public function test_mapping_indexes_service_and_execution_origin(): void
    {
        $properties = ActivityLogMapping::get()['properties'];

        $this->assertSame('keyword', $properties['service']['properties']['name']['type']);
        $this->assertSame('keyword', $properties['service']['properties']['environment']['type']);
        $this->assertSame('keyword', $properties['execution']['properties']['type']['type']);
        $this->assertSame('keyword', $properties['execution']['properties']['name']['type']);
        $this->assertSame('keyword', $properties['execution']['properties']['action']['type']);
    }

    public function test_mapping_has_entity_with_type_and_id(): void
    {
        $entity = ActivityLogMapping::get()['properties']['entity']['properties'];
        $this->assertSame('keyword', $entity['type']['type']);
        $this->assertSame('keyword', $entity['id']['type']);
    }

    public function test_changes_and_metadata_are_stored_but_not_indexed(): void
    {
        $props = ActivityLogMapping::get()['properties'];
        $this->assertFalse($props['changes']['enabled']);
        $this->assertFalse($props['metadata']['enabled']);
    }

    public function test_mapping_indexes_the_source_after_the_execution(): void
    {
        $properties = ActivityLogMapping::get()['properties'];

        $this->assertSame([
            'properties' => [
                'app'     => ['type' => 'keyword'],
                'runtime' => ['type' => 'keyword'],
                'name'    => ['type' => 'keyword'],
            ],
        ], $properties['source'] ?? null);

        $fields = array_keys($properties);

        $this->assertSame('source', $fields[array_search('execution', $fields, true) + 1]);
    }
}
