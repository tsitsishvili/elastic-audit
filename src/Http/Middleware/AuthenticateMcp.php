<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;

/**
 * Laravel's auth middleware for the MCP route, with the guard chosen by ElasticAuditMcp::guard():
 * elastic_audit_mcp.guard, else the application's api guard, else sanctum. When none of them is
 * defined it throws, so the route never answers without a login. Guards given as parameters
 * (AuthenticateMcp::class.':web') are used as they are, as with auth:web.
 */
class AuthenticateMcp extends Authenticate
{
    /**
     * @param  Request  $request
     * @param  string  ...$guards
     */
    public function handle($request, Closure $next, ...$guards)
    {
        if ($guards === []) {
            $problem = ElasticAuditMcp::guardProblem();

            if ($problem !== null) {
                throw new InvalidArgumentException('Elastic Audit MCP: '.$problem);
            }

            $guards = [(string) ElasticAuditMcp::guard()];
        }

        return parent::handle($request, $next, ...$guards);
    }
}
