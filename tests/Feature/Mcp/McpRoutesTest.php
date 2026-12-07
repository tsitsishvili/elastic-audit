<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Support\MetricsExclusions;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class McpRoutesTest extends TestCase
{
    public function test_no_routes_by_default(): void
    {
        $this->assertSame([], $this->mcpRoutes());
    }

    public function test_routes_registered_when_enabled(): void
    {
        $post = array_filter($this->mcpRoutes(), fn (Route $r) => in_array('POST', $r->methods(), true));

        $this->assertCount(1, $post);
    }

    public function test_every_mcp_route_carries_the_configured_middleware(): void
    {
        $routes = $this->mcpRoutes();
        $this->assertNotEmpty($routes);

        foreach ($routes as $route) {
            $this->assertContains('auth', $route->gatherMiddleware());
            $this->assertContains('throttle:60,1', $route->gatherMiddleware());
        }
    }

    public function test_unauthenticated_post_is_rejected(): void
    {
        $this->postJson('/mcp/elastic-audit', [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'initialize',
            'params'  => [],
        ])->assertUnauthorized();
    }

    public function test_mcp_path_is_excluded_from_metrics(): void
    {
        $this->assertTrue(app(MetricsExclusions::class)->path('mcp/elastic-audit'));
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if ($this->name() !== 'test_no_routes_by_default') {
            $app['config']->set('elastic_audit_mcp.enabled', true);
        }

        if (in_array($this->name(), ['test_every_mcp_route_carries_the_configured_middleware'], true)) {
            $app['config']->set('elastic_audit_mcp.middleware', ['auth', 'throttle:60,1']);
        }

        if ($this->name() === 'test_unauthenticated_post_is_rejected') {
            $app['config']->set('elastic_audit_mcp.middleware', ['auth']);
        }
    }

    /** @return list<Route> */
    private function mcpRoutes(): array
    {
        return array_values(array_filter(
            iterator_to_array(RouteFacade::getRoutes()),
            fn (Route $r) => str_starts_with($r->uri(), 'mcp/elastic-audit'),
        ));
    }
}
