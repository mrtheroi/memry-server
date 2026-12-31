<?php

namespace App\Providers;

use App\Http\Controllers\Auth\AuthorizeOAuthAppController;
use App\Http\Controllers\Auth\IssueOAuthTokenController;
use App\Http\Middleware\ProtectOAuthPages;
use App\Models\OAuthUser;
use App\OAuth\LoopbackAuthCodeGrant;
use Carbon\CarbonInterval;
use DateInterval;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;

/**
 * Registers OAuth (Passport) only when memry.oauth.enabled is on.
 */
class OAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $enabled = (bool) config('memry.oauth.enabled');

        // Package providers boot after every register(), so this decides whether Passport adds its routes.
        Passport::$registersRoutes = $enabled;

        if (! $enabled) {
            return;
        }

        Passport::$deviceCodeGrantEnabled = false;
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));

        config([
            // Where apps may send the access; the package allows any domain. http://localhost covers every loopback address and port.
            'mcp.redirect_domains' => ['https://claude.ai', 'http://localhost'],
            'passport.guard' => 'oauth-web',
            'passport.middleware' => [ProtectOAuthPages::class],
            'auth.providers.oauth_users' => ['driver' => 'eloquent', 'model' => OAuthUser::class],
            'auth.guards.oauth-web' => ['driver' => 'session', 'provider' => 'oauth_users'],
            // Passport looks its token provider up under this exact name.
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'oauth_users'],
        ]);

        $this->app->bind(AccessTokenController::class, IssueOAuthTokenController::class);
        $this->app->bind(AuthorizationController::class, AuthorizeOAuthAppController::class);
        $this->app->when(AuthorizeOAuthAppController::class)->needs(StatefulGuard::class)->give(fn () => Auth::guard('oauth-web'));

        // Replaces Passport's grant of the same name, with the same lifetimes.
        $this->app->extend(AuthorizationServer::class, function (AuthorizationServer $server) {
            $grant = new LoopbackAuthCodeGrant($this->app->make(AuthCodeRepository::class), $this->app->make(RefreshTokenRepository::class), new DateInterval('PT10M'));
            $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
            $server->enableGrantType($grant, Passport::tokensExpireIn());

            return $server;
        });
    }

    public function boot(): void
    {
        if (! config('memry.oauth.enabled')) {
            return;
        }

        $this->loadRoutesFrom(base_path('routes/oauth.php'));

        Passport::tokensCan([Registrar::OAUTH_SCOPE => 'Search, read and save your memories']);
        Passport::authorizationView('oauth.authorize');

        // Only the OAuth pages have somewhere to sign in; every other route keeps its own answer.
        $signInPage = fn (Request $request) => $request->is('oauth/*') ? route('oauth.login') : null;
        AuthenticationException::redirectUsing($signInPage);
        Authenticate::redirectUsing($signInPage);
    }
}
