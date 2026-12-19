<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use InvalidArgumentException;
use Laravel\Mcp\Server;
use Throwable;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthenticateMcp;

/**
 * Holds the callback that decides who may read each source through MCP.
 *
 * Independent of dashboard access. By default only the local environment is allowed:
 *
 *   ElasticAuditMcp::auth(fn ($request, $source) => $request->user()?->isAdmin() === true);
 */
final class ElasticAuditMcp
{
    /** Source => [config key that switches capture on, default]. */
    private const CAPTURE = [
        DashboardAccess::ACTIVITY => ['activity_logs.enabled', true],
        DashboardAccess::HTTP     => ['http_logs.enabled', false],
        DashboardAccess::METRICS  => ['elastic_audit_metrics.enabled', false],
    ];

    /** The guards AuthenticateMcp tries, in order, when elastic_audit_mcp.guard is empty. */
    private const DEFAULT_GUARDS = ['api', 'sanctum'];

    private static ?Closure $authUsing = null;

    /** Pass null to reset to the default (local-environment-only) behaviour. */
    public static function auth(?Closure $callback): void
    {
        self::$authUsing = $callback;
    }

    /** laravel/mcp ^1.3 is installed; an older copy (for example through Boost) lacks APIs the tools use. */
    public static function laravelMcpSupported(): bool
    {
        if (! class_exists(Server::class) || ! InstalledVersions::isInstalled('laravel/mcp')) {
            return false;
        }

        return self::laravelMcpVersionSupported(InstalledVersions::getVersion('laravel/mcp'));
    }

    /**
     * Plain version_compare, because composer/semver is not a runtime dependency of this package.
     *
     * @internal
     */
    public static function laravelMcpVersionSupported(?string $normalizedVersion): bool
    {
        // Branch installs (dev-main, path repositories) carry no comparable number; trust them.
        if ($normalizedVersion === null || str_starts_with($normalizedVersion, 'dev-')) {
            return true;
        }

        return version_compare($normalizedVersion, '1.3.0', '>=') && version_compare($normalizedVersion, '2.0.0', '<');
    }

    public static function captured(string $source): bool
    {
        if (! isset(self::CAPTURE[$source])) {
            throw new InvalidArgumentException("Unknown Elastic Audit source [{$source}].");
        }

        [$key, $default] = self::CAPTURE[$source];

        return (bool) config($key, $default);
    }

    public static function allows(Request $request, string $source): bool
    {
        try {
            if (! self::captured($source)) {
                return false;
            }

            return self::$authUsing !== null
                ? (bool) (self::$authUsing)($request, $source)
                : App::environment('local');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $sources
     * @return list<string>
     */
    public static function allowedSources(Request $request, array $sources): array
    {
        return array_values(array_filter($sources, fn (string $s) => self::allows($request, $s)));
    }

    /**
     * The guard AuthenticateMcp logs people in with: elastic_audit_mcp.guard, else the first of api and sanctum that
     * config/auth.php defines. Null when the setting is empty and neither guard is defined.
     */
    public static function guard(): ?string
    {
        $configured = config('elastic_audit_mcp.guard');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        foreach (self::DEFAULT_GUARDS as $guard) {
            if (self::guardDefined($guard)) {
                return $guard;
            }
        }

        return null;
    }

    /** Why AuthenticateMcp cannot log anyone in, or null when its guard is defined. */
    public static function guardProblem(): ?string
    {
        $guard = self::guard();

        return match (true) {
            $guard === null              => 'no auth guard for the route: config/auth.php defines neither an api nor a sanctum guard. Set ELASTIC_AUDIT_MCP_GUARD to one of its guards.',
            ! self::guardDefined($guard) => "ELASTIC_AUDIT_MCP_GUARD names auth guard [{$guard}], which config/auth.php does not define.",
            default                      => null,
        };
    }

    /**
     * The auth guards the route's middleware log people in with, and what is wrong with them. Every Authenticate
     * middleware in elastic_audit_mcp.middleware counts: auth (the default guard), auth:api,
     * Authenticate::using('api') and AuthenticateMcp. Both lists are empty when the route has no auth middleware.
     *
     * @return array{guards: list<string>, problems: list<string>}
     */
    public static function routeAuth(): array
    {
        // In the console the HTTP kernel may not have given the router its aliases, so auth is known here too.
        $aliases  = ['auth' => Authenticate::class, ...app('router')->getMiddleware()];
        $guards   = [];
        $problems = [];

        foreach ((array) config('elastic_audit_mcp.middleware', []) as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');
            $class               = $aliases[$name] ?? $name;

            if (! is_string($class) || ! is_a($class, Authenticate::class, true)) {
                continue;
            }

            if ($parameters === '' && is_a($class, AuthenticateMcp::class, true)) {
                $problem = self::guardProblem();

                if ($problem === null) {
                    $guards[] = (string) self::guard();
                } else {
                    $problems[] = $problem;
                }

                continue;
            }

            // The same split Laravel's pipeline makes; without parameters the default guard is used.
            foreach ($parameters === '' ? [(string) config('auth.defaults.guard')] : explode(',', $parameters) as $guard) {
                if (self::guardDefined($guard)) {
                    $guards[] = $guard;
                } else {
                    $problems[] = "middleware [{$middleware}] names auth guard [{$guard}], which config/auth.php does not define, so every request fails.";
                }
            }
        }

        return ['guards' => array_values(array_unique($guards)), 'problems' => $problems];
    }

    /** The same lookup Laravel's AuthManager makes before it throws "Auth guard [...] is not defined". */
    private static function guardDefined(string $guard): bool
    {
        return $guard !== '' && config("auth.guards.{$guard}") !== null;
    }
}
