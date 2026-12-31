<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps other sites from framing the sign-in and consent pages to trick a user into clicking "Allow".
 */
class ProtectOAuthPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // No form-action: browsers apply it to redirects too, and allowing access redirects to the app.
        $response->headers->set('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
