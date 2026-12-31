<?php

namespace App\Http\Middleware;

use App\Models\OAuthUser;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\AccessToken;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sanctum tokens need full access, as in the rest of the API; OAuth tokens need the MCP permission.
 */
class EnsureMcpAccess
{
    public function __construct(private readonly CheckAbilities $checkAbilities) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() instanceof OAuthUser) {
            // Passport also signs in a browser through a cookie, whose stand-in token passes every permission check.
            if (! $request->user()->currentAccessToken() instanceof AccessToken) {
                throw new AuthenticationException;
            }

            abort_unless($request->user()->tokenCan(Registrar::OAUTH_SCOPE), 403);

            return $next($request);
        }

        return $this->checkAbilities->handle($request, $next, '*');
    }
}
