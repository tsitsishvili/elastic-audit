<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchUrl;

class ElasticsearchUrlTest extends TestCase
{
    /** @return array<string, array{string, string, int, string}> */
    public static function accepted(): array
    {
        return [
            'explicit'          => ['https://localhost:9200', 'localhost', 9200, 'https'],
            'no scheme'         => ['es.example.com', 'es.example.com', 443, 'https'],
            'http default port' => ['http://10.0.0.5', '10.0.0.5', 80, 'http'],
            'lone slash'        => ['https://es.example.com:9243/', 'es.example.com', 9243, 'https'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_parses(string $url, string $host, int $port, string $scheme): void
    {
        $this->assertSame(['host' => $host, 'port' => $port, 'scheme' => $scheme], ElasticsearchUrl::parse($url));
    }

    /** @return array<string, array{string}> */
    public static function rejected(): array
    {
        return [
            'empty'       => [''],
            'ftp'         => ['ftp://es.example.com'],
            'path'        => ['https://es.example.com/prefix'],
            'query'       => ['https://es.example.com?x=1'],
            'fragment'    => ['https://es.example.com#x'],
            'credentials' => ['https://user:pw@es.example.com'],
            'no host'     => ['https://:9200'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_rejects(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        ElasticsearchUrl::parse($url);
    }
}
