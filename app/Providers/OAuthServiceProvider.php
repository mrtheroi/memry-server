<?php

namespace App\Providers;

use App\Http\Middleware\ProtectOAuthPages;
use App\Models\OAuthUser;
use Carbon\CarbonInterval;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;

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
            'passport.guard' => 'oauth-web',
            'passport.middleware' => [ProtectOAuthPages::class],
            'auth.providers.oauth_users' => ['driver' => 'eloquent', 'model' => OAuthUser::class],
            'auth.guards.oauth-web' => ['driver' => 'session', 'provider' => 'oauth_users'],
            // Passport looks its token provider up under this exact name.
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'oauth_users'],
        ]);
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
        $signInPage = fn (Request $request) => $request->is('oauth/*') ? route('oauth.login') : route('login');
        AuthenticationException::redirectUsing($signInPage);
        Authenticate::redirectUsing($signInPage);
    }
}
