<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchServiceProvider;
use Tsitsishvili\ElasticAudit\Testing\TestCase as KitTestCase;

abstract class TestCase extends KitTestCase
{
    protected static function driverProviders(): array
    {
        return [ElasticsearchServiceProvider::class];
    }
}
