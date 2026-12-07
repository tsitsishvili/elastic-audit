<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Mcp;

use Tsitsishvili\ElasticAudit\Mcp\DocumentShaper;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class DocumentShaperTest extends TestCase
{
    private const MARKER = '…[truncated]';

    public function test_activity_keeps_the_audit_fields_and_flattens_the_trace_id(): void
    {
        $shaped = DocumentShaper::activity([
            '_id'            => 'doc-1',
            'event_id'       => 'ev-1',
            '@timestamp'     => '2026-12-01T10:00:00.000Z',
            'schema_version' => 4,
            'request_id'     => 'req-1',
            'actor'          => ['type' => 'user', 'id' => '7'],
            'action'         => 'order.updated',
            'entity'         => ['type' => 'order', 'id' => '123'],
            'changes'        => ['status' => ['old' => 'new', 'new' => 'paid']],
            'metadata'       => ['reason' => 'webhook'],
            'success'        => true,
            'error'          => ['class' => null, 'message' => null],
            'execution'      => ['type' => 'http', 'name' => 'orders.update', 'action' => null],
            'trace'          => ['id' => 'trace-1', 'span_id' => 'span-1', 'traceparent' => '00-x'],
            'retention_days' => 360,
        ]);

        $this->assertSame('trace-1', $shaped['trace_id']);
        $this->assertSame(['type' => 'order', 'id' => '123'], $shaped['entity']);
        $this->assertSame(['status' => ['old' => 'new', 'new' => 'paid']], $shaped['changes']);
        $this->assertArrayHasKey('error', $shaped);
        $this->assertArrayHasKey('execution', $shaped);

        foreach (['_id', 'trace', 'schema_version', 'request_id', 'retention_days'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $shaped);
        }
    }

    public function test_http_summary_drops_url_headers_and_bodies(): void
    {
        $shaped = DocumentShaper::httpSummary($this->httpDoc());

        $this->assertSame(
            ['method' => 'POST', 'host' => 'api.example.com', 'path' => '/charges', 'status_code' => 502, 'latency_ms' => 812, 'timed_out' => false],
            $shaped['http'],
        );
        $this->assertSame('trace-9', $shaped['trace_id']);
        $this->assertSame('stripe', $shaped['provider']);
        $this->assertSame(['id' => 'ch_1'], $shaped['external']);
        $this->assertSame(['class' => 'RuntimeException', 'message' => 'bad gateway'], $shaped['error']);

        foreach (['_id', 'request', 'response', 'trace', 'user_id'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $shaped);
        }

        $json = json_encode($shaped);
        $this->assertStringNotContainsString('secret-token', $json);
        $this->assertStringNotContainsString('card_number', $json);
        $this->assertStringNotContainsString('https://api.example.com', $json);
    }

    public function test_http_detail_strips_bodies_unless_asked(): void
    {
        $without = DocumentShaper::httpDetail($this->httpDoc(), false);

        $this->assertArrayNotHasKey('_id', $without);
        $this->assertArrayNotHasKey('request', $without);
        $this->assertArrayNotHasKey('response', $without);
        $this->assertSame('https://api.example.com/charges?x=1', $without['http']['url']);

        $with = DocumentShaper::httpDetail($this->httpDoc(), true);

        $this->assertArrayNotHasKey('_id', $with);
        $this->assertSame('{"card_number":"4242"}', $with['request']['body']);
        $this->assertSame('{"error":"bad gateway"}', $with['response']['body']);
    }

    public function test_span_keeps_children_and_drops_db_statement(): void
    {
        $shaped = DocumentShaper::span([
            'kind'        => 'job',
            'type'        => 'app.job',
            'at'          => 1000.0,
            'offset_ms'   => 5.0,
            'duration_ms' => 40.0,
            'doc'         => ['name' => 'SyncInvoice', 'outcome' => 'success', 'type' => 'app.job'],
            'children'    => [[
                'kind'        => 'span',
                'type'        => 'db.query',
                'at'          => 1010.0,
                'offset_ms'   => 15.0,
                'duration_ms' => 3.5,
                'doc'         => [
                    'name'    => 'select invoices',
                    'outcome' => 'failure',
                    'db'      => ['statement' => 'select * from invoices where token = ?'],
                ],
                'children' => [],
            ]],
        ]);

        $this->assertSame([
            'kind'        => 'job',
            'type'        => 'app.job',
            'name'        => 'SyncInvoice',
            'outcome'     => 'success',
            'offset_ms'   => 5.0,
            'duration_ms' => 40.0,
            'children'    => [[
                'kind'        => 'span',
                'type'        => 'db.query',
                'name'        => 'select invoices',
                'outcome'     => 'failure',
                'offset_ms'   => 15.0,
                'duration_ms' => 3.5,
                'children'    => [],
            ]],
        ], $shaped);

        $this->assertStringNotContainsString('select * from invoices', json_encode($shaped));
    }

    public function test_truncate_cuts_long_strings_with_marker(): void
    {
        $result = DocumentShaper::truncate([
            'long'   => str_repeat('a', 3000),
            'short'  => 'kept',
            'number' => 42,
            'nested' => ['deeper' => [str_repeat('b', 3000)]],
            'euro'   => str_repeat('€', 1000),
        ]);

        $this->assertSame(str_repeat('a', 2048).self::MARKER, $result['long']);
        $this->assertSame('kept', $result['short']);
        $this->assertSame(42, $result['number']);
        $this->assertSame(str_repeat('b', 2048).self::MARKER, $result['nested']['deeper'][0]);

        // '€' is 3 bytes; 2048 bytes would split the 683rd character, so the cut keeps 682 whole ones.
        $this->assertSame(str_repeat('€', 682).self::MARKER, $result['euro']);
        $this->assertTrue(mb_check_encoding($result['euro'], 'UTF-8'));
    }

    public function test_truncate_leaves_a_string_at_the_limit_alone(): void
    {
        $this->assertSame(['v' => str_repeat('a', 2048)], DocumentShaper::truncate(['v' => str_repeat('a', 2048)]));
        $this->assertSame(['v' => 'abc'.self::MARKER], DocumentShaper::truncate(['v' => 'abcdef'], 3));
    }

    /** @return array<string, mixed> */
    private function httpDoc(): array
    {
        return [
            '_id'        => 'doc-9',
            'event_id'   => 'ev-9',
            '@timestamp' => '2026-12-01T10:00:00.000Z',
            'provider'   => 'stripe',
            'event_type' => 'charge',
            'direction'  => 'outgoing',
            'user_id'    => '7',
            'success'    => false,
            'trace'      => ['id' => 'trace-9', 'span_id' => 'span-9'],
            'http'       => [
                'method'       => 'POST',
                'url'          => 'https://api.example.com/charges?x=1',
                'host'         => 'api.example.com',
                'path'         => '/charges',
                'status_code'  => 502,
                'status_class' => '5xx',
                'latency_ms'   => 812,
                'timed_out'    => false,
            ],
            'entity'    => ['type' => 'order', 'id' => '123'],
            'external'  => ['id' => 'ch_1'],
            'execution' => ['type' => 'queue', 'name' => 'ChargeJob', 'action' => null],
            'request'   => ['headers' => ['authorization' => 'secret-token'], 'body' => '{"card_number":"4242"}'],
            'response'  => ['headers' => [], 'body' => '{"error":"bad gateway"}'],
            'error'     => ['class' => 'RuntimeException', 'message' => 'bad gateway'],
        ];
    }
}
