<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class TestEnvironmentTest extends TestCase
{
    /**
     * The suite runs queued jobs inline, so a test that writes a model before
     * Bus::fake() indexes through the real client. If phpunit.xml pointed that
     * client at a cluster a developer has running, every run would write to it.
     */
    public function test_the_suite_cannot_reach_an_elasticsearch_cluster(): void
    {
        $this->assertFalse(
            $this->app->make(LogElasticsearchClientInterface::class)->ping(),
            'phpunit.xml points the suite at a reachable Elasticsearch cluster; tests would index real documents into it.',
        );
    }
}
