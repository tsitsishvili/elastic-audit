<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthenticateMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class McpAuthenticationTest extends TestCase
{
    private const GUARDS = ['api', 'sanctum', 'custom'];

    protected function setUp(): void
    {
        parent::setUp();

        // A guard defined by defineGuards() accepts only the bearer token named after it, for example "api-token".
        foreach (self::GUARDS as $guard) {
            Auth::viaRequest("token-{$guard}", fn (Request $request): ?GenericUser => $request->bearerToken() === "{$guard}-token"
                ? new GenericUser(['id' => $guard])
                : null);
        }
    }

    public function test_the_default_middleware_is_the_package_authenticator(): void
    {
        $this->assertSame([AuthenticateMcp::class, 'throttle:60,1'], config('elastic_audit_mcp.middleware'));
        $this->assertNull(config('elastic_audit_mcp.guard'));
    }

    public function test_every_mcp_route_carries_the_package_authenticator(): void
    {
        $routes = array_filter(
            iterator_to_array($this->app['router']->getRoutes()),
            fn (Route $route): bool => str_starts_with($route->uri(), 'mcp/elastic-audit'),
        );

        $this->assertCount(3, $routes);

        foreach ($routes as $route) {
            $this->assertContains(AuthenticateMcp::class, $route->gatherMiddleware());
        }
    }

    public function test_the_guard_comes_from_the_environment(): void
    {
        $_SERVER['ELASTIC_AUDIT_MCP_GUARD'] = 'custom';

        try {
            $config = require __DIR__.'/../../../packages/core/config/elastic_audit_mcp.php';
        } finally {
            unset($_SERVER['ELASTIC_AUDIT_MCP_GUARD']);
        }

        $this->assertSame('custom', $config['guard']);
    }

    public function test_it_uses_the_api_guard_when_the_application_defines_one(): void
    {
        $this->defineGuards('api', 'sanctum');

        $this->assertSame('api', ElasticAuditMcp::guard());
        $this->initialize('sanctum-token')->assertUnauthorized();
        $this->initialize('api-token')->assertOk();
    }

    public function test_it_uses_the_sanctum_guard_without_an_api_guard(): void
    {
        $this->defineGuards('sanctum');

        $this->assertSame('sanctum', ElasticAuditMcp::guard());
        $this->initialize(null)->assertUnauthorized();
        $this->initialize('api-token')->assertUnauthorized();
        $this->initialize('sanctum-token')->assertOk();
    }

    public function test_the_configured_guard_wins(): void
    {
        $this->defineGuards('api', 'sanctum', 'custom');
        config(['elastic_audit_mcp.guard' => 'custom']);

        $this->assertSame('custom', ElasticAuditMcp::guard());
        $this->initialize('api-token')->assertUnauthorized();
        $this->initialize('custom-token')->assertOk();
    }

    public function test_it_refuses_every_request_when_no_guard_can_be_chosen(): void
    {
        $this->assertNull(ElasticAuditMcp::guard());
        $this->initialize('api-token')->assertServerError();

        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Elastic Audit MCP: no auth guard for the route: config/auth.php defines neither an api nor a sanctum guard. Set ELASTIC_AUDIT_MCP_GUARD to one of its guards.');

        $this->initialize('api-token');
    }

    public function test_it_refuses_every_request_when_the_configured_guard_is_not_defined(): void
    {
        $this->defineGuards('sanctum');
        config(['elastic_audit_mcp.guard' => 'missing']);

        $this->initialize('sanctum-token')->assertServerError();

        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Elastic Audit MCP: ELASTIC_AUDIT_MCP_GUARD names auth guard [missing], which config/auth.php does not define.');

        $this->initialize('sanctum-token');
    }

    public function test_a_guard_given_as_a_parameter_is_used_as_is(): void
    {
        $this->defineGuards('api', 'custom');
        config(['elastic_audit_mcp.guard' => 'api']);
        $this->registerRouteWith([AuthenticateMcp::class.':custom']);

        $this->postJson('/mcp-custom')->assertUnauthorized();
        $this->postJson('/mcp-custom', [], ['Authorization' => 'Bearer api-token'])->assertUnauthorized();
        $this->postJson('/mcp-custom', [], ['Authorization' => 'Bearer custom-token'])->assertOk();
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('elastic_audit_mcp.enabled', true);
    }

    private function defineGuards(string ...$guards): void
    {
        foreach ($guards as $guard) {
            config(["auth.guards.{$guard}" => ['driver' => "token-{$guard}"]]);
        }
    }

    /** @param  list<string>  $middleware */
    private function registerRouteWith(array $middleware): void
    {
        $this->app['router']->post('mcp-custom', fn () => 'ok')->middleware($middleware);
    }

    private function initialize(?string $token): TestResponse
    {
        return $this->postJson('/mcp/elastic-audit', [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'initialize',
            'params'  => [
                'protocolVersion' => '2025-06-18',
                'capabilities'    => [],
                'clientInfo'      => ['name' => 'test', 'version' => '1.0'],
            ],
        ], $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
    }
}
