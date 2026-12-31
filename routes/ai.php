<?php

use App\Http\Middleware\EnsureMcpAccess;
use App\Mcp\Servers\MemoryServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

$oauth = (bool) config('memry.oauth.enabled');

if ($oauth) {
    // Public by design: discovery and app registration reveal no memories and no tools.
    Mcp::oauthRoutes(registration: false);
    Route::post('/oauth/register', OAuthRegisterController::class)->middleware('throttle:oauth-register')->name('mcp.oauth.register');
}

// The only route that accepts OAuth tokens. The api guard exists only while OAuth is on.
Mcp::web('/mcp/memory', MemoryServer::class)->middleware([$oauth ? 'auth:sanctum,api' : 'auth:sanctum', EnsureMcpAccess::class, 'throttle:mcp']);
