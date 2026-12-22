<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Fixtures;

use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClient;

/**
 * The package's client on the real Elasticsearch PHP client, which answers from a list of responses instead of a
 * server and keeps what it would have sent. For tests of what reaches the wire and of how a response is read, which
 * FakeLogElasticsearchClient stands in for.
 */
final class RecordedElasticsearch
{
    public readonly LogElasticsearchClient $client;

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    /**
     * @param  string  ...$responses  the JSON body of each answer, in the order the requests are made
     */
    public function __construct(string ...$responses)
    {
        $stack = HandlerStack::create(new MockHandler(array_map(
            static fn (string $json): Response => new Response(200, [
                'X-Elastic-Product' => 'Elasticsearch',
                'Content-Type'      => 'application/json',
            ], $json),
            $responses,
        )));
        $stack->push(Middleware::history($this->history));

        $this->client = new LogElasticsearchClient(
            ClientBuilder::create()
                ->setHosts(['http://localhost:9200'])
                ->setHttpClient(new GuzzleClient(['handler' => $stack]))
                ->build(),
        );
    }

    /**
     * A search response holding these records, each four levels down as Elasticsearch answers.
     *
     * @param  array<string, mixed>  ...$records
     */
    public static function hits(array ...$records): string
    {
        $hits = array_map(static fn (array $record): string => sprintf(
            '{"_index":"logs-000001","_id":%s,"_score":null,"_source":%s}',
            json_encode($record['event_id'], JSON_THROW_ON_ERROR),
            json_encode($record, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR, 4096),
        ), $records);

        return sprintf(
            '{"took":1,"timed_out":false,"hits":{"total":{"value":%d,"relation":"eq"},"max_score":null,"hits":[%s]}}',
            count($records),
            implode(',', $hits),
        );
    }

    /**
     * JSON text as an array, however deep it nests.
     */
    public static function decoded(string $json): mixed
    {
        return json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
    }

    /**
     * The body of every request sent, in order.
     *
     * @return list<string>
     */
    public function sent(): array
    {
        return array_values(array_map(
            static fn (array $entry): string => (string) $entry['request']->getBody(),
            $this->history,
        ));
    }
}
