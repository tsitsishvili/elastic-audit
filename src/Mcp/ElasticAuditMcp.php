<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use InvalidArgumentException;
use Laravel\Mcp\Server;
use Throwable;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;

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
}
