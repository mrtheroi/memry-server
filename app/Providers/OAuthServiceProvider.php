<?php

namespace App\Providers;

use App\Models\OAuthUser;
use Carbon\CarbonInterval;
use Illuminate\Support\ServiceProvider;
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
            'auth.providers.oauth_users' => ['driver' => 'eloquent', 'model' => OAuthUser::class],
            'auth.guards.oauth-web' => ['driver' => 'session', 'provider' => 'oauth_users'],
            // Passport looks its token provider up under this exact name.
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'oauth_users'],
        ]);
    }
}
