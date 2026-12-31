<?php

use App\Models\OAuthUser;
use App\Models\User;
use App\Team\Application\ProvisionPersonalTeam;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

const PKCE_VERIFIER = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

beforeEach(function () {
    bootWithOAuth();
    usePassportKeys();
});

afterEach(function () {
    unset($_SERVER['MEMRY_OAUTH_ENABLED']);
});

function userWithTeam(): User
{
    return tap(User::factory()->create(), fn (User $user) => app(ProvisionPersonalTeam::class)->forUser($user->id));
}

function askForAccess(User $user, string $clientId, string $redirectUri, string $scope = 'mcp:use'): TestResponse
{
    // Routes keep their controller, and with it the guard of the previous user, for the life of the process.
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app('auth')->forgetGuards();
    test()->flushSession()->flushHeaders();

    return test()->actingAs(OAuthUser::find($user->id), 'oauth-web')->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirectUri, 'scope' => $scope, 'state' => 's',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', PKCE_VERIFIER, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
    ]));
}

/** The whole flow an MCP client runs: register, ask for access, get allowed, exchange the code. */
function connectWithOAuth(User $user, string $registered = 'https://claude.ai/api/mcp/auth_callback', ?string $used = null, string $scope = 'mcp:use'): array
{
    $used ??= $registered;
    $clientId = test()->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$registered]])->assertCreated()->json('client_id');

    askForAccess($user, $clientId, $used, $scope)->assertOk();
    $location = test()->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith($used);

    return ['client_id' => $clientId] + test()->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => $used,
        'code' => Request::create($location)->query('code'), 'code_verifier' => PKCE_VERIFIER,
    ])->assertOk()->json();
}

function callMcp(?string $token, string $method = 'tools/list', array $params = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->flushHeaders();

    return test()->withHeaders($token === null ? [] : ['Authorization' => "Bearer {$token}"])
        ->postJson('/mcp/memory', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
}

function callMcpTool(string $token, string $tool, array $arguments): TestResponse
{
    return callMcp($token, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertOk()->assertJsonPath('result.isError', false);
}

test('a browser sign-in and the CLI share the memories of one user, and nobody else sees them', function () {
    [$ana, $bob] = [userWithTeam(), userWithTeam()];
    $cli = $ana->createToken('cli')->plainTextToken;
    $browser = connectWithOAuth($ana)['access_token'];
    $other = connectWithOAuth($bob)['access_token'];

    foreach (['From the CLI' => $cli, 'From the browser' => $browser] as $title => $token) {
        callMcpTool($token, 'save-memory', ['session_id' => 's', 'type' => 'decision', 'title' => $title, 'content' => 'zebra', 'project' => 'p']);
    }

    foreach ([$cli, $browser] as $token) {
        callMcpTool($token, 'search-memory', ['query' => 'zebra'])->assertSee('From the CLI')->assertSee('From the browser');
    }
    callMcpTool($other, 'search-memory', ['query' => 'zebra'])->assertDontSee('From the');
    expect(DB::table('observations')->pluck('team_id')->unique()->all())->toBe([contextFor($ana)->teamId]);
});

test('an OAuth token without the MCP permission is refused', function () {
    callMcp(connectWithOAuth(userWithTeam(), scope: '')['access_token'])->assertForbidden();
});

test('an OAuth token opens nothing but the MCP server', function (string $method, string $uri) {
    $token = connectWithOAuth(userWithTeam())['access_token'];
    app('auth')->forgetGuards();
    $this->flushSession();

    $this->withToken($token)->json($method, $uri)->assertUnauthorized();
})->with([['GET', '/api/me'], ['GET', '/api/context?project=p'], ['GET', '/api/memories'], ['GET', '/api/auth/tokens'], ['POST', '/api/auth/usage-token'], ['DELETE', '/api/account'], ['POST', '/api/otlp/v1/metrics']]);

test('an expired OAuth token is refused', function () {
    // Tokens carry their own expiry, read against the real clock, so this one is issued already expired.
    Passport::tokensExpireIn(CarbonInterval::minutes(-1));

    callMcp(connectWithOAuth(userWithTeam())['access_token'])->assertUnauthorized();
});

test('a revoked OAuth token or one of a deleted account is refused', function (Closure $end) {
    $token = connectWithOAuth(userWithTeam())['access_token'];
    callMcp($token)->assertOk();

    $end->call($this);

    callMcp($token)->assertUnauthorized();
})->with([
    'revoked' => fn () => DB::table('oauth_access_tokens')->update(['revoked' => true]),
    'account deleted' => fn () => User::query()->delete(),
]);

test('renewing gives a working token and the old renewal stops working', function () {
    $first = connectWithOAuth(userWithTeam());
    $renew = fn (string $refreshToken) => $this->flushHeaders()->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $first['client_id'], 'refresh_token' => $refreshToken]);

    $second = $renew($first['refresh_token'])->assertOk()->json();

    callMcp($second['access_token'])->assertOk();
    callMcp($first['access_token'])->assertUnauthorized();
    $renew($first['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

test('CLI tokens keep their rules with OAuth on', function () {
    $user = userWithTeam();

    callMcp($user->createToken('cli')->plainTextToken)->assertOk();
    callMcp($user->createToken('usage', ['usage:write'])->plainTextToken)->assertForbidden();
    callMcp('1|unknown')->assertUnauthorized();
});

test('a client without a token is told where to sign in', function () {
    $header = callMcp(null)->assertUnauthorized()->headers->get('WWW-Authenticate');
    preg_match('/resource_metadata="([^"]+)"/', $header, $match);

    $resource = $this->getJson($match[1])->assertOk()->assertJsonPath('resource', url('/mcp/memory'))->assertJsonPath('scopes_supported', ['mcp:use'])->json();
    $this->getJson($resource['authorization_servers'][0].'/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
        ->assertJsonPath('token_endpoint', url('/oauth/token'))
        ->assertJsonPath('registration_endpoint', url('/oauth/register'))
        ->assertJsonPath('code_challenge_methods_supported', ['S256']);
});

test('an app on this computer may use another port each time', function (string $host) {
    $token = connectWithOAuth(userWithTeam(), "http://{$host}:3118/callback", "http://{$host}:49152/callback")['access_token'];

    callMcp($token)->assertOk();
})->with(['localhost', '127.0.0.1', '[::1]']);

test('an address that differs in more than the port is refused', function (string $registered, string $used) {
    $clientId = $this->postJson('/oauth/register', ['redirect_uris' => [$registered]])->assertCreated()->json('client_id');

    askForAccess(userWithTeam(), $clientId, $used)->assertUnauthorized();
})->with(['http://localhost:3118/callback'])->with([
    'http://localhost:49152/other', 'http://localhost.evil.test:3118/callback', 'https://localhost:3118/callback',
    'http://127.0.0.1:3118/callback', 'http://localhost@evil.test/callback', 'http://localhost:1@evil.test/callback', 'http://localhost:3118/callback?x=1',
]);

test('the port of a website is never ignored', function () {
    $clientId = $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/cb']])->assertCreated()->json('client_id');

    askForAccess(userWithTeam(), $clientId, 'https://claude.ai:8443/cb')->assertUnauthorized();
});

test('a browser session is not enough to reach the MCP server: it takes a token', function () {
    $this->actingAs(OAuthUser::find(userWithTeam()->id), 'oauth-web');
    $cookie = $this->post('/oauth/token/refresh')->assertOk()->getCookie(Passport::cookie())->getValue();
    app('auth')->forgetGuards();

    $this->withCredentials()->withCookie(Passport::cookie(), $cookie)->withHeader('X-CSRF-TOKEN', session()->token())
        ->postJson('/mcp/memory', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
});

test('an app on this computer has to ask every time, a website may reuse the permission', function (string $redirectUri, bool $asksAgain) {
    $user = userWithTeam();
    $clientId = connectWithOAuth($user, $redirectUri)['client_id'];

    $again = askForAccess($user, $clientId, $redirectUri);

    $asksAgain ? $again->assertOk()->assertSee('Allow access') : $again->assertRedirectContains('code=');
})->with([
    ['http://localhost:3118/callback', true],
    ['http://127.0.0.1:3118/callback', true],
    ['https://claude.ai/api/mcp/auth_callback', false],
]);

test('a bad token does not fill the error log', function () {
    Exceptions::fake();

    callMcp('1|unknown')->assertUnauthorized();
    callMcp('aaaa.bbbb.cccc')->assertUnauthorized();

    Exceptions::assertNothingReported();
});

test('an app without PKCE is refused', function () {
    $clientId = $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/cb']])->assertCreated()->json('client_id');

    $this->actingAs(OAuthUser::find(userWithTeam()->id), 'oauth-web')
        ->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/cb', 'scope' => 'mcp:use']))
        ->assertStatus(400);
});

test('a sign-in code lasts 10 minutes and its renewal 30 days', function () {
    connectWithOAuth(userWithTeam());

    expect(now()->diffInMinutes(DB::table('oauth_auth_codes')->value('expires_at')))->toBeBetween(9, 10)
        ->and(now()->diffInDays(DB::table('oauth_refresh_tokens')->value('expires_at')))->toBeBetween(29.9, 30);
});

test('localhost does not stand in for a registered 127.0.0.1', function () {
    $clientId = $this->postJson('/oauth/register', ['redirect_uris' => ['http://127.0.0.1:3118/callback']])->assertCreated()->json('client_id');

    askForAccess(userWithTeam(), $clientId, 'http://localhost:3118/callback')->assertUnauthorized();
});
