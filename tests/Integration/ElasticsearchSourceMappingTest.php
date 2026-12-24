<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Integration;

use Elastic\Elasticsearch\Exception\ClientResponseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ActivityLogMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\HttpLogMapping;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchIndexTemplate;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Integration\Concerns\UsesElasticsearchContractIndex;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/** What the strict mappings do with `source` during an upgrade, when old and new code and indexes meet. */
#[Group('integration')]
final class ElasticsearchSourceMappingTest extends TestCase
{
    use UsesElasticsearchContractIndex;

    protected function tearDown(): void
    {
        try {
            $this->tearDownElasticsearchIndex();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('subsystems')]
    public function test_an_index_from_before_the_source_fields_rejects_a_document_that_has_them(string $subsystem): void
    {
        $this->setUpElasticsearchIndex($subsystem, $this->createIndexCommand($subsystem));
        $this->rollOverToTheMappingWithoutSource($subsystem);

        $document = $this->document($subsystem);
        $this->assertSame(['app' => 'orders', 'runtime' => 'http', 'name' => 'orders:http'], $document['source']);

        // The same document without the object is accepted, so `source` alone is what the index refuses.
        $this->index('without-source', array_diff_key($document, ['source' => true]));
        $this->assertArrayNotHasKey('source', $this->stored('without-source'));

        $this->expectException(ClientResponseException::class);
        $this->expectExceptionMessageMatches('/strict_dynamic_mapping_exception.*\[source\]/s');

        $this->index('with-source', $document);
    }

    #[DataProvider('subsystems')]
    public function test_the_current_mapping_accepts_a_document_without_source(string $subsystem): void
    {
        $this->setUpElasticsearchIndex($subsystem, $this->createIndexCommand($subsystem));

        $this->index('without-source', array_diff_key($this->document($subsystem), ['source' => true]));

        $this->assertArrayNotHasKey('source', $this->stored('without-source'));
    }

    #[DataProvider('subsystems')]
    public function test_the_current_mapping_accepts_a_source_of_three_nulls(string $subsystem): void
    {
        $this->setUpElasticsearchIndex($subsystem, $this->createIndexCommand($subsystem));

        $source = ['app' => null, 'runtime' => null, 'name' => null];
        $this->index('null-source', ['source' => $source] + $this->document($subsystem));

        $this->assertSame($source, $this->stored('null-source')['source']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function subsystems(): iterable
    {
        yield 'HTTP logs' => [AuditStores::HTTP];

        yield 'activity logs' => [AuditStores::ACTIVITY];
    }

    private function createIndexCommand(string $subsystem): string
    {
        return $subsystem === AuditStores::HTTP ? 'http-logs:create-index' : 'activity-logs:create-index';
    }

    /** The template goes first: a new index takes its mapping from the template that matches its name. */
    private function rollOverToTheMappingWithoutSource(string $subsystem): void
    {
        $mapping = $subsystem === AuditStores::HTTP ? HttpLogMapping::get() : ActivityLogMapping::get();

        unset($mapping['properties']['source']);
        $mapping['_meta']['elastic_audit']['schema_version']--;

        $client     = $this->app->make(LogElasticsearchClientInterface::class);
        $writeAlias = "{$this->readAlias}_write";

        $client->putIndexTemplate(
            ElasticsearchIndexTemplate::name($this->readAlias),
            ElasticsearchIndexTemplate::body($this->readAlias, $writeAlias, $mapping),
        );

        $this->assertTrue($client->rollover($writeAlias, [], "{$this->readAlias}-000002")['rolled_over'] ?? false);
        $this->assertSame(["{$this->readAlias}-000002"], array_keys($client->getAlias($writeAlias)));
    }

    /** @return array<string, mixed> */
    private function document(string $subsystem): array
    {
        return $subsystem === AuditStores::HTTP
            ? HttpLogRecord::fromData(LogDataFactory::http())
            : ActivityLogRecord::fromData(LogDataFactory::activity());
    }

    /** @param array<string, mixed> $document */
    private function index(string $id, array $document): void
    {
        $this->app->make(LogElasticsearchClientInterface::class)->index([
            'index'   => "{$this->readAlias}_write",
            'id'      => $id,
            'refresh' => 'wait_for',
            'body'    => $document,
        ]);
    }

    /** @return array<string, mixed> */
    private function stored(string $id): array
    {
        $result = $this->app->make(LogElasticsearchClientInterface::class)->search([
            'index' => $this->readAlias,
            'body'  => ['query' => ['ids' => ['values' => [$id]]]],
        ]);

        $this->assertSame(1, $result['hits']['total']['value'] ?? null);

        return $result['hits']['hits'][0]['_source'];
    }
}
