<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

final class DashboardPrefix
{
    /**
     * Build a dashboard route prefix from an optional shared group segment and
     * the dashboard's own subpath, tolerating empty/slash-padded values.
     *
     * @param  array<string, mixed>  $dashboard
     */
    public static function resolve(array $dashboard, string $defaultPath): string
    {
        $prefix = trim((string) ($dashboard['prefix'] ?? ''), '/');
        $path   = trim((string) ($dashboard['path'] ?? $defaultPath), '/');

        return trim($prefix.'/'.$path, '/');
    }
}
