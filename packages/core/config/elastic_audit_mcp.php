<?php

return [
    /*
     * Optional read-only MCP server (requires laravel/mcp). Off by default.
     * Access is decided per source by ElasticAuditMcp::auth(); without a
     * callback only the local environment is allowed.
     */
    'enabled'    => env('ELASTIC_AUDIT_MCP_ENABLED', false),
    'path'       => 'mcp/elastic-audit',
    'middleware' => ['auth:api', 'throttle:60,1'],
    // Request and response bodies of HTTP logs are left out unless this is on.
    'include_http_bodies' => env('ELASTIC_AUDIT_MCP_INCLUDE_HTTP_BODIES', false),
];
