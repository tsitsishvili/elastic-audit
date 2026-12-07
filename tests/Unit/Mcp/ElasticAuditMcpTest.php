<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Mcp;

use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticAuditMcpTest extends TestCase
{
    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_without_a_callback_only_local_is_allowed(): void
    {
        $this->app['env'] = 'production';
        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'activity'));

        $this->app['env'] = 'local';
        $this->assertTrue(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
    }

    public function test_callback_decides_per_source(): void
    {
        $this->app['env'] = 'production';
        config(['http_logs.enabled' => true]);
        ElasticAuditMcp::auth(fn ($r, $s) => $s === 'activity');

        $this->assertTrue(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'http'));
    }

    public function test_source_that_is_not_captured_is_never_allowed(): void
    {
        config(['http_logs.enabled' => false]);
        ElasticAuditMcp::auth(fn () => true);

        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'http'));
    }

    public function test_throwing_callback_denies(): void
    {
        ElasticAuditMcp::auth(fn () => throw new RuntimeException('boom'));

        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
    }

    public function test_unknown_source_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ElasticAuditMcp::captured('kibana');
    }

    public function test_allowed_sources_filters_the_list(): void
    {
        $this->app['env'] = 'production';
        config(['http_logs.enabled' => true, 'elastic_audit_metrics.enabled' => true]);
        ElasticAuditMcp::auth(fn ($r, $s) => $s === 'activity');

        $this->assertSame(
            ['activity'],
            ElasticAuditMcp::allowedSources(Request::create('/'), ['activity', 'http', 'metrics'])
        );
    }

    public function test_laravel_mcp_version_check_follows_caret_one_three(): void
    {
        $this->assertTrue(ElasticAuditMcp::laravelMcpSupported());

        foreach (['1.3.0.0', '1.9.2.0', '1.9999999.9999999.9999999-dev', 'dev-main', null] as $version) {
            $this->assertTrue(ElasticAuditMcp::laravelMcpVersionSupported($version), (string) $version);
        }

        foreach (['1.2.5.0', '1.2.9999999.9999999-dev', '0.9.0.0', '2.0.0.0', '2.0.0.0-beta1'] as $version) {
            $this->assertFalse(ElasticAuditMcp::laravelMcpVersionSupported($version), $version);
        }
    }
}
