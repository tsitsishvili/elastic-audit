<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use Elastic\Elasticsearch\ClientInterface;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchJson;

/**
 * The Elasticsearch PHP client as this driver uses it. Documents go to the client as JSON text and search responses
 * are read from their text, because the client's own encoding and decoding stop at 512 levels (see ElasticsearchJson).
 */
class LogElasticsearchClient implements LogElasticsearchClientInterface, LogElasticsearchSchemaInspectorInterface
{
    public function __construct(
        private readonly ClientInterface $client,
    ) {}

    public function ping(): bool
    {
        try {
            return $this->client->ping()->asBool();
        } catch (Throwable $e) {
            $this->logError('LogES: ping failed', $e);

            return false;
        }
    }

    public function index(array $params): void
    {
        try {
            $this->client->index($this->encoded($params, ElasticsearchJson::document(...)));
        } catch (Throwable $e) {
            $this->logError('LogES: index failed', $e);

            throw $e;
        }
    }

    public function bulk(array $params): void
    {
        try {
            $result = $this->client->bulk($this->encoded($params, ElasticsearchJson::lines(...)))->asArray();

            if (($result['errors'] ?? false) === true) {
                throw new RuntimeException($this->bulkErrorMessage($result));
            }
        } catch (Throwable $e) {
            $this->logError('LogES: bulk failed', $e);

            throw $e;
        }
    }

    public function search(array $params): array
    {
        try {
            return ElasticsearchJson::response($this->client->search($params)->asString());
        } catch (Throwable $e) {
            $this->logError('LogES: search failed', $e);

            throw $e;
        }
    }

    public function deleteByQuery(array $params): array
    {
        try {
            return $this->client->deleteByQuery($params)->asArray();
        } catch (Throwable $e) {
            $this->logError('LogES: delete_by_query failed', $e);

            throw $e;
        }
    }

    public function createIndex(array $params): array
    {
        return $this->client->indices()->create($params)->asArray();
    }

    public function putIndexTemplate(string $name, array $template): void
    {
        $this->client->indices()->putIndexTemplate([
            'name' => $name,
            'body' => $template,
        ]);
    }

    public function existsIndex(string $index): bool
    {
        try {
            return $this->client->indices()->exists(['index' => $index])->asBool();
        } catch (NoNodeAvailableException $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }

    public function putAlias(string $index, string $name, array $params = []): void
    {
        $this->client->indices()->putAlias(array_merge([
            'index' => $index,
            'name'  => $name,
        ], $params));
    }

    public function existsAlias(string $name): bool
    {
        try {
            return $this->client->indices()->existsAlias(['name' => $name])->asBool();
        } catch (NoNodeAvailableException $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }

    public function getAlias(string $name): array
    {
        try {
            return $this->client->indices()->getAlias(['name' => $name])->asArray();
        } catch (Throwable $e) {
            $this->logError('LogES: get alias failed', $e);

            throw $e;
        }
    }

    public function getMapping(string $index): array
    {
        try {
            return $this->client->indices()->getMapping(['index' => $index])->asArray();
        } catch (Throwable $e) {
            $this->logError('LogES: get mapping failed', $e);

            throw $e;
        }
    }

    public function getIndexTemplate(string $name): array
    {
        try {
            return $this->client->indices()->getIndexTemplate(['name' => $name])->asArray();
        } catch (Throwable $e) {
            $this->logError('LogES: get index template failed', $e);

            throw $e;
        }
    }

    public function updateAliases(array $actions): void
    {
        $this->client->indices()->updateAliases(['body' => ['actions' => $actions]]);
    }

    public function putLifecyclePolicy(string $name, array $policy): void
    {
        $this->client->ilm()->putLifecycle([
            'policy' => $name,
            'body'   => ['policy' => $policy],
        ]);
    }

    public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
    {
        $params = ['alias' => $alias];

        // Omitting conditions asks Elasticsearch for an unconditional rollover.
        // Sending an empty conditions object is not equivalent on every supported
        // client/server combination.
        if ($conditions !== []) {
            $params['body'] = ['conditions' => $conditions];
        }

        if ($newIndex !== null) {
            $params['new_index'] = $newIndex;
        }

        return $this->client->indices()->rollover($params)->asArray();
    }

    /**
     * The params with an array `body` as the JSON text $encode makes of it, which the client sends as it is. A body
     * that is text already, or empty, is left to the client.
     *
     * @param  array<string, mixed>  $params
     * @param  callable(array<array-key, mixed>): string  $encode
     * @return array<string, mixed>
     */
    private function encoded(array $params, callable $encode): array
    {
        $body = $params['body'] ?? null;

        if (is_array($body) && $body !== []) {
            $params['body'] = $encode($body);
        }

        return $params;
    }

    private function logError(string $message, Throwable $e): void
    {
        Log::error($message, [
            'error' => $e->getMessage(),
            'code'  => $e->getCode(),
        ]);
    }

    private function bulkErrorMessage(array $result): string
    {
        foreach ($result['items'] ?? [] as $item) {
            foreach ($item as $operation => $details) {
                if (! isset($details['error'])) {
                    continue;
                }

                $error  = $details['error'];
                $type   = is_array($error) ? ($error['type'] ?? 'unknown') : 'unknown';
                $reason = is_array($error) ? ($error['reason'] ?? '') : (string) $error;

                return trim("Bulk {$operation} failed: {$type} {$reason}");
            }
        }

        return 'Bulk request failed for one or more items.';
    }
}
