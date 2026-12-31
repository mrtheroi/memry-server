<?php

use App\Models\OAuthUser;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    bootWithOAuth();
    usePassportKeys();
});

afterEach(function () {
    unset($_SERVER['MEMRY_OAUTH_ENABLED']);
});

test('apps may register only addresses on claude.ai or on the user\'s computer', function (string $uri, bool $allowed) {
    $response = $this->postJson('/oauth/register', ['client_name' => 'App', 'redirect_uris' => [$uri]]);

    $allowed ? $response->assertCreated() : $response->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    expect(DB::table('oauth_clients')->count())->toBe($allowed ? 1 : 0);
})->with([
    ['https://claude.ai/api/mcp/auth_callback', true],
    ['http://localhost/callback', true],
    ['http://localhost:3118/callback', true],
    ['http://127.0.0.1/callback', true],
    ['http://[::1]:3118/callback', true],
    ['https://evil.test/cb', false],
    ['https://claude.ai.evil.test/cb', false],
    ['https://evil.test/https://claude.ai/', false],
    ['https://claude.ai@evil.test/cb', false],
    ['https://evil.test\\@claude.ai/cb', false],
    ['http://claude.ai/cb', false],
    ['http://localhost.evil.test/cb', false],
    ['myapp://claude.ai/cb', false],
]);

test('one bad address refuses the whole registration', function () {
    $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/cb', 'https://evil.test/cb']])->assertStatus(400);

    expect(DB::table('oauth_clients')->count())->toBe(0);
});

test('registration is limited per IP, and discovery is not', function () {
    $register = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/cb']]);

    foreach (range(1, 60) as $i) {
        $register('203.0.113.1')->assertCreated();
    }

    $register('203.0.113.1')->assertTooManyRequests();
    $register('203.0.113.2')->assertCreated();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('registration_endpoint', url('/oauth/register'));
});

function oauthClient(int $daysOld, ?string $secret = null): string
{
    DB::table('oauth_clients')->insert(['id' => $id = (string) Str::uuid(), 'name' => 'Claude', 'secret' => $secret, 'redirect_uris' => '["https://claude.ai/cb"]', 'grant_types' => '["authorization_code","refresh_token"]', 'revoked' => false, 'created_at' => now()->subDays($daysOld), 'updated_at' => now()->subDays($daysOld)]);

    return $id;
}

/** A sign-in renewed for the last time so many days ago: its access lasted an hour and its renewal 30 days. */
function oauthSignIn(string $clientId, int $daysAgo): void
{
    $issued = now()->subDays($daysAgo);
    DB::table('oauth_access_tokens')->insert(['id' => $id = Str::random(80), 'user_id' => User::factory()->create()->id, 'client_id' => $clientId, 'revoked' => false, 'expires_at' => $issued->copy()->addHour()]);
    DB::table('oauth_refresh_tokens')->insert(['id' => Str::random(80), 'access_token_id' => $id, 'revoked' => false, 'expires_at' => $issued->copy()->addDays(30)]);
}

function oauthSignInOverHttp(bool $cleanBeforeExchange = false): array
{
    $clientId = test()->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/cb']])->assertCreated()->json('client_id');
    $verifier = str_repeat('v', 64);
    test()->actingAs(OAuthUser::find(User::factory()->create()->id), 'oauth-web')->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/cb', 'scope' => 'mcp:use',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
    ]))->assertOk();
    $location = test()->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect()->headers->get('Location');

    if ($cleanBeforeExchange) {
        DB::table('oauth_clients')->update(['created_at' => now()->subDays(60)]);
        Artisan::call('memory:prune-oauth');
    }

    return ['client_id' => $clientId] + test()->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/cb',
        'code' => Request::create($location)->query('code'), 'code_verifier' => $verifier,
    ])->assertOk()->json();
}

test('the daily cleanup deletes apps nobody uses and ended sign-ins, and keeps the rest', function () {
    $abandoned = oauthClient(daysOld: 8);
    $recent = oauthClient(daysOld: 6);
    $byOperator = oauthClient(daysOld: 400, secret: 'hash');
    oauthSignIn($active = oauthClient(daysOld: 60), daysAgo: 29);
    oauthSignIn($ended = oauthClient(daysOld: 60), daysAgo: 38);

    // The app of an ended sign-in goes one run later than its tokens.
    $this->artisan('memory:prune-oauth')->expectsOutput('Pruned 1 OAuth apps.')->assertSuccessful();
    expect(DB::table('oauth_clients')->pluck('id'))->toContain($ended)->not->toContain($abandoned);
    $this->artisan('memory:prune-oauth')->expectsOutput('Pruned 1 OAuth apps.')->assertSuccessful();

    expect(DB::table('oauth_clients')->pluck('id')->all())->toEqualCanonicalizing([$recent, $byOperator, $active])
        ->and(DB::table('oauth_access_tokens')->pluck('client_id')->all())->toBe([$active])
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(1);

    $this->artisan('memory:prune-oauth')->expectsOutput('Pruned 0 OAuth apps.')->assertSuccessful();
});

test('a cleanup in the middle of a renewal does not end the sign-in', function () {
    $signIn = oauthSignInOverHttp();
    DB::table('oauth_clients')->update(['created_at' => now()->subDays(60)]);

    // A renewal revokes the old tokens before it stores the new ones, and the cleanup deletes revoked tokens.
    $cleaned = false;
    DB::listen(function ($query) use (&$cleaned) {
        if (! $cleaned && str_starts_with($query->sql, 'update "oauth_refresh_tokens"')) {
            $cleaned = true;
            Artisan::call('memory:prune-oauth');
        }
    });

    $renewed = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $signIn['client_id'], 'refresh_token' => $signIn['refresh_token']])->assertOk()->json();

    expect($cleaned)->toBeTrue();
    app('auth')->forgetGuards();
    $this->withToken($renewed['access_token'])->postJson('/mcp/memory', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
});

test('the cleanup keeps an app whose user has just allowed access', function () {
    $signIn = oauthSignInOverHttp(cleanBeforeExchange: true);

    expect($signIn)->toHaveKey('access_token');
});

test('an app that was cleaned up is told to register again', function () {
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => (string) Str::uuid(), 'refresh_token' => 'x'])
        ->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
});

test('the cleanup runs daily only while OAuth is on', function () {
    $due = fn () => collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => str_contains($event->command, 'memory:prune-oauth') && $event->expression === '0 0 * * *' && $event->filtersPass(app()))
        ->count();

    expect($due())->toBe(1);

    bootWithOAuth('false');

    expect($due())->toBe(0);
});
