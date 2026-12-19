<?php

use Tsitsishvili\ElasticAudit\Http\Middleware\AuthenticateMcp;

return [
    /*
     * Optional read-only MCP server (requires laravel/mcp). Off by default.
     * Access is decided per source by ElasticAuditMcp::auth(); without a
     * callback only the local environment is allowed.
     */
    'enabled' => env('ELASTIC_AUDIT_MCP_ENABLED', false),
    'path'    => 'mcp/elastic-audit',
    /*
     * The auth guard AuthenticateMcp logs people in with. Left empty, it uses
     * the application's `api` guard, or else `sanctum`. With neither defined,
     * every request is refused until this names a guard from config/auth.php.
     */
    'guard'      => env('ELASTIC_AUDIT_MCP_GUARD'),
    'middleware' => [AuthenticateMcp::class, 'throttle:60,1'],
    // Request and response bodies of HTTP logs are left out unless this is on.
    'include_http_bodies' => env('ELASTIC_AUDIT_MCP_INCLUDE_HTTP_BODIES', false),
];
