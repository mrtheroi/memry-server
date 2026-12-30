<?php

use App\Models\OAuthUser;
use App\Models\User;
use App\Providers\OAuthServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

// Providers read the flag while the application boots, so it has to boot again with it on.
function bootWithOAuth(string $flag = 'true'): void
{
    $_SERVER['MEMRY_OAUTH_ENABLED'] = $flag;
    test()->refreshApplication();
    test()->refreshDatabase();
}

afterEach(function () {
    unset($_SERVER['MEMRY_OAUTH_ENABLED']);
});

function oauthRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->filter(fn (string $uri) => str_starts_with($uri, 'oauth/') || str_contains($uri, 'oauth-'))
        ->values()
        ->all();
}

test('OAuth is off by default: no routes and no guard that could read a bearer token', function () {
    expect(config('memry.oauth.enabled'))->toBeFalse()
        ->and(oauthRoutes())->toBe([])
        ->and(config('auth.guards'))->toHaveKeys(['web'])->not->toHaveKeys(['api']);
});

test('with OAuth on, Passport signs users in through its own guards and leaves the web guard alone', function () {
    $webGuard = config('auth.guards.web');

    bootWithOAuth();

    expect(oauthRoutes())->toContain('oauth/authorize', 'oauth/token')
        ->and(config('auth.guards.web'))->toBe($webGuard)
        ->and(config('auth.guards.api.driver'))->toBe('passport')
        ->and(config('passport.guard'))->toBe('oauth-web');

    $user = User::factory()->create();

    foreach (['oauth-web', 'api'] as $guard) {
        $oauthUser = Auth::createUserProvider(config("auth.guards.{$guard}.provider"))->retrieveById($user->id);

        expect($oauthUser)->toBeInstanceOf(OAuthUser::class)->and($oauthUser->email)->toBe($user->email);
    }
});

test('OAuth access lasts an hour, its renewal 30 days, without device, password or implicit grants', function () {
    bootWithOAuth();

    $now = now();

    expect((int) $now->diffInMinutes($now->copy()->add(Passport::tokensExpireIn())))->toBe(60)
        ->and((int) $now->diffInDays($now->copy()->add(Passport::refreshTokensExpireIn())))->toBe(30)
        ->and(array_filter(oauthRoutes(), fn (string $uri) => str_contains($uri, 'device')))->toBe([])
        ->and(Passport::$passwordGrantEnabled)->toBeFalse()
        ->and(Passport::$implicitGrantEnabled)->toBeFalse();
});

test('deleting a user deletes their OAuth tokens and codes, and nobody else\'s', function () {
    [$ana, $bob] = User::factory()->count(2)->create();
    $clientId = (string) Str::uuid();
    DB::table('oauth_clients')->insert(['id' => $clientId, 'name' => 'Claude', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false]);

    foreach (['oauth_access_tokens', 'oauth_auth_codes'] as $table) {
        foreach ([$ana, $bob] as $user) {
            DB::table($table)->insert(['id' => "{$table}-{$user->id}", 'user_id' => $user->id, 'client_id' => $clientId, 'revoked' => false]);
        }
    }

    foreach ([$ana, $bob] as $user) {
        DB::table('oauth_refresh_tokens')->insert(['id' => "refresh-{$user->id}", 'access_token_id' => "oauth_access_tokens-{$user->id}", 'revoked' => false]);
    }

    $ana->delete();

    expect(DB::table('oauth_access_tokens')->pluck('user_id')->all())->toBe([$bob->id])
        ->and(DB::table('oauth_auth_codes')->pluck('user_id')->all())->toBe([$bob->id])
        ->and(DB::table('oauth_refresh_tokens')->pluck('id')->map(fn (string $id) => trim($id))->all())->toBe(["refresh-{$bob->id}"]);
});

test('words that mean off keep OAuth off', function (string $flag) {
    bootWithOAuth($flag);

    expect(config('memry.oauth.enabled'))->toBeFalse()->and(oauthRoutes())->toBe([]);
})->with(['off', 'no', '0', '']);

test('a config cached before the flag existed keeps OAuth off', function () {
    config(['memry' => ['tokens' => ['idle_days' => 30]]]);

    (new OAuthServiceProvider(app()))->register();

    expect(Passport::$registersRoutes)->toBeFalse();
});

test('a bad bearer token gets a 401 from the MCP server without Passport keys', function (string $token) {
    $this->withToken($token)->postJson('/mcp/memory', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
})->with(['1|unknown', 'aaaa.bbbb.cccc']);

test('turning OAuth on leaves CLI tokens and dashboard sessions working', function () {
    bootWithOAuth();
    $user = User::factory()->create();

    $this->withToken($user->createToken('cli')->plainTextToken)
        ->postJson('/mcp/memory', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk();

    $this->flushHeaders();
    app('auth')->forgetGuards();

    $this->actingAs($user, 'web')->getJson('/api/me')->assertOk();
});
