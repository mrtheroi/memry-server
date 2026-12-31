<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use League\OAuth2\Server\Exception\OAuthServerException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // There is no login page to send guests to; the OAuth pages set their own in OAuthServiceProvider.
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['abilities' => CheckAbilities::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'mcp/*') || $request->expectsJson(),
        );
        // Passport reports every bad token it reads. Those are the client's mistakes, and anyone can send them.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof OAuthServerException && $e->getHttpStatusCode() < 500);
    })->create();
