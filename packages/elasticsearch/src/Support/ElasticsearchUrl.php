<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use InvalidArgumentException;

final class ElasticsearchUrl
{
    /**
     * @return array{host: string, port: int, scheme: string}
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $url): array
    {
        $url   = trim($url);
        $parts = parse_url(str_contains($url, '://') ? $url : 'https://'.$url);

        $scheme = strtolower($parts['scheme'] ?? '');
        $host   = $parts['host'] ?? '';

        if ($url === '' || $host === '') {
            throw new InvalidArgumentException('Enter an Elasticsearch URL with a host, for example https://localhost:9200.');
        }

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('The Elasticsearch URL must start with http:// or https://.');
        }

        if (($parts['path'] ?? '/') !== '/' || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The Elasticsearch URL must be only a scheme, host and port, without a path, query or fragment.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Do not put a username or password in the Elasticsearch URL; enter the login separately.');
        }

        return ['host' => $host, 'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80), 'scheme' => $scheme];
    }
}
