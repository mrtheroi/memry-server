<?php

namespace App\Http\Middleware;

use App\Models\OAuthUser;
use Closure;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Registrar;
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
            abort_unless($request->user()->tokenCan(Registrar::OAUTH_SCOPE), 403);

            return $next($request);
        }

        return $this->checkAbilities->handle($request, $next, '*');
    }
}
