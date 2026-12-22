<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Support;

use Elastic\Transport\Serializer\JsonSerializer;
use Elastic\Transport\Serializer\NDJsonSerializer;
use JsonException;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchJson;

final class ElasticsearchJsonTest extends TestCase
{
    private const TOO_DEEP = '[removed by elastic-audit: nested more than 64 levels deep]';

    public function test_a_document_is_encoded_as_the_elasticsearch_client_encodes_it(): void
    {
        $document = [
            '@timestamp'     => '2026-12-16T10:00:00.000Z',
            'retention_days' => null,
            'amount'         => 2.0,
            'url'            => 'https://delivery.example/orders?a=1&b=2',
            'city'           => 'თბილისი',
            'broken'         => "caf\xE9",
            'headers'        => [],
            'items'          => [1, 'two', [3.5, null]],
        ];

        $this->assertSame(JsonSerializer::serialize($document, ['remove_null' => false]), ElasticsearchJson::document($document));
    }

    public function test_a_document_as_deep_as_elasticsearch_takes_is_encoded_whole(): void
    {
        // The document is the first of the MAX_DEPTH levels.
        $document = ['event_id' => 'deepest', 'value' => self::nested(ElasticsearchJson::MAX_DEPTH - 1)];

        // Compared with ===, because a failed assertSame() would print both.
        $this->assertTrue($document === self::decoded(ElasticsearchJson::document($document)), 'The deepest document was changed.');
    }

    public function test_a_document_json_cannot_hold_is_encoded_without_those_parts(): void
    {
        $this->assertSame(
            '{"amount":"NAN","rates":["INF","-INF",2.0]}',
            ElasticsearchJson::document(['amount' => NAN, 'rates' => [INF, -INF, 2.0]]),
        );

        $deep = self::decoded(ElasticsearchJson::document([
            'value' => self::nested(ElasticsearchJson::MAX_DEPTH),
            'kept'  => ['x' => 1.5],
        ]));

        $this->assertSame(['x' => 1.5], $deep['kept']);

        // The document and 63 levels of the value are kept.
        $levels = 1;
        $value  = $deep['value'];

        while (is_array($value)) {
            $levels++;
            $value = $value[0];
        }

        $this->assertSame(64, $levels);
        $this->assertSame(self::TOO_DEEP, $value);
    }

    public function test_an_object_json_writes_too_deep_becomes_a_note(): void
    {
        // json_encode() writes an object by the object's own rules, so nothing can be taken out of the middle of one.
        $deep = 1;

        for ($i = 0; $i < ElasticsearchJson::MAX_DEPTH; $i++) {
            $deep = (object) ['next' => $deep];
        }

        // An object that fits is encoded as json_encode() writes it.
        $this->assertSame(
            '{"value":"'.self::TOO_DEEP.'","kept":{"empty":{},"list":[],"amount":2.0}}',
            ElasticsearchJson::document([
                'value' => $deep,
                'kept'  => (object) ['empty' => (object) [], 'list' => [], 'amount' => 2.0],
            ]),
        );
    }

    public function test_bulk_rows_are_encoded_one_to_a_line_as_the_elasticsearch_client_encodes_them(): void
    {
        $rows = [
            ['index' => ['_index' => 'logs_write', '_id' => 'a']],
            ['event_id' => 'a', 'retention_days' => null, 'amount' => 2.0, 'url' => 'https://delivery.example/orders'],
            ['delete' => ['_index' => 'logs_write', '_id' => 'b']],
            [],
            '{"already":"text"}',
        ];

        $this->assertSame(NDJsonSerializer::serialize($rows, ['remove_null' => false]), ElasticsearchJson::lines($rows));
    }

    public function test_a_bulk_row_json_cannot_hold_leaves_the_other_rows_as_they_are(): void
    {
        $lines = explode("\n", ElasticsearchJson::lines([
            ['index' => ['_index' => 'logs_write', '_id' => 'a']],
            ['event_id' => 'a', 'amount' => 1.5],
            ['index' => ['_index' => 'logs_write', '_id' => 'b']],
            ['event_id' => 'b', 'amount' => INF, 'value' => self::nested(ElasticsearchJson::MAX_DEPTH)],
            ['index' => ['_index' => 'logs_write', '_id' => 'c']],
            ['event_id' => 'c', 'value' => self::nested(ElasticsearchJson::MAX_DEPTH - 1)],
        ]));

        // One line a row and a newline after the last, which the bulk API requires.
        $this->assertCount(7, $lines);
        $this->assertSame('', $lines[6]);
        $this->assertSame('{"index":{"_index":"logs_write","_id":"a"}}', $lines[0]);
        $this->assertSame('{"event_id":"a","amount":1.5}', $lines[1]);
        $this->assertStringStartsWith('{"event_id":"b","amount":"INF","value":[[', $lines[3]);
        $this->assertStringContainsString('["'.self::TOO_DEEP.'"]', $lines[3]);
        $this->assertTrue(
            ['event_id' => 'c', 'value' => self::nested(ElasticsearchJson::MAX_DEPTH - 1)] === self::decoded($lines[5]),
            'The deepest row was changed.',
        );
    }

    public function test_a_response_holding_the_deepest_document_is_decoded(): void
    {
        $document = ['event_id' => 'deepest', 'value' => self::nested(ElasticsearchJson::MAX_DEPTH - 1)];

        // As a search answers: the document is four levels down.
        $response = ElasticsearchJson::response(
            '{"took":1,"hits":{"total":{"value":1,"relation":"eq"},"hits":[{"_id":"deepest","_source":'
            .json_encode($document, JSON_THROW_ON_ERROR, 4096)
            .'}]}}',
        );

        $this->assertSame(1, $response['hits']['total']['value']);
        $this->assertTrue($document === $response['hits']['hits'][0]['_source'], 'The deepest document was not read as stored.');
    }

    public function test_a_response_that_is_not_json_is_refused(): void
    {
        $this->expectException(JsonException::class);

        ElasticsearchJson::response('<html>502 Bad Gateway</html>');
    }

    /** A value inside $levels arrays. */
    private static function nested(int $levels): mixed
    {
        $value = 1;

        for ($i = 0; $i < $levels; $i++) {
            $value = [$value];
        }

        return $value;
    }

    private static function decoded(string $json): mixed
    {
        return json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
    }
}
