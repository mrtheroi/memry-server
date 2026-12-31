<?php

use App\Mail\LoginCodeMail;
use App\Models\OAuthUser;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
const CODE_VERIFIER = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

beforeEach(function () {
    static $keys = null;

    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $keys = [$private, openssl_pkey_get_details($key)['key']];
    }

    bootWithOAuth();
    config(['passport.private_key' => $keys[0], 'passport.public_key' => $keys[1]]);
    Mail::fake();
});

afterEach(function () {
    unset($_SERVER['MEMRY_OAUTH_ENABLED']);
});

function authorizeUrl(string $clientName = 'Claude', string $redirectUri = CLAUDE_CALLBACK): string
{
    DB::table('oauth_clients')->insert([
        'id' => $clientId = (string) Str::uuid(),
        'name' => $clientName,
        'redirect_uris' => json_encode([$redirectUri]),
        'grant_types' => json_encode(['authorization_code', 'refresh_token']),
        'revoked' => false,
    ]);

    return '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'scope' => 'mcp:use',
        'state' => 'client-state',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', CODE_VERIFIER, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]);
}

test('an app that asks for access sends a signed-out user to the sign-in page', function () {
    $this->get(authorizeUrl())->assertRedirect('/oauth/login');

    $this->get('/oauth/login')->assertOk()->assertSee('Sign in to memry')->assertSee('name="email"', false);
});

test('the sign-in page emails a code and asks for it', function () {
    $this->post('/oauth/login', ['email' => ' Ada@Example.com '])->assertRedirect('/oauth/login/code');

    Mail::assertSentCount(1);
    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => $mail->hasTo('ada@example.com'));
    $this->get('/oauth/login/code')->assertOk()->assertSee('ada@example.com')->assertSee('name="code"', false);
});

function requestOAuthCode(string $email = 'ada@example.com'): string
{
    test()->post('/oauth/login', ['email' => $email])->assertRedirect('/oauth/login/code');

    return Mail::sent(LoginCodeMail::class)->last()->code;
}

test('a valid code signs the user in, creates the account and returns to the app\'s request', function () {
    $this->get($url = authorizeUrl());
    $code = requestOAuthCode();
    $sessionBefore = session()->getId();

    $location = $this->post('/oauth/login/code', ['code' => $code])->assertRedirect()->headers->get('Location');

    expect(Request::create($location)->getPathInfo())->toBe('/oauth/authorize')
        ->and(Request::create($location)->query())->toEqual(Request::create($url)->query());

    $user = User::where('email', 'ada@example.com')->sole();
    expect(contextFor($user)->teamId)->toBeInt()
        ->and(Auth::guard('oauth-web')->id())->toBe($user->id)
        ->and(Auth::guard('web')->check())->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionBefore)
        ->and($user->tokens()->count())->toBe(0);

    $this->get('/oauth/login/code')->assertRedirect('/oauth/login');
});

test('a wrong or malformed code says so and signs nobody in', function (?string $code) {
    $right = requestOAuthCode();

    $this->from('/oauth/login/code')->post('/oauth/login/code', ['code' => $code === 'wrong' ? ($right === '000000' ? '111111' : '000000') : $code])
        ->assertRedirect('/oauth/login/code');

    $this->get('/oauth/login/code')->assertSee('role="alert"', false);
    expect(Auth::guard('oauth-web')->check())->toBeFalse()->and(User::count())->toBe(0);
})->with(['wrong', '12ab', null]);

test('the code page without a requested code goes back to the start', function (string $method) {
    $this->{$method}('/oauth/login/code', ['code' => '123456'])->assertRedirect('/oauth/login');
})->with(['get', 'post']);

test('the sign-in pages share the rate limits of the API sign-in', function () {
    foreach (range(1, 2) as $i) {
        $this->postJson('/api/auth/code', ['email' => 'ada@example.com'])->assertAccepted();
    }
    $this->post('/oauth/login', ['email' => 'ada@example.com'])->assertRedirect();
    $this->post('/oauth/login', ['email' => 'ada@example.com'])->assertTooManyRequests();

    foreach (range(1, 20) as $i) {
        $this->post('/oauth/login/code', ['code' => '12ab'])->assertRedirect();
    }
    $this->post('/oauth/login/code', ['code' => '12ab'])->assertTooManyRequests();
});

function openConsent(User $user, string ...$client): TestResponse
{
    // Routes keep their controller, and with it the guard of the previous user, for the life of the process.
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }

    return test()->actingAs(OAuthUser::find($user->id), 'oauth-web')->get(authorizeUrl(...$client));
}

test('the consent page shows which app, which account and where the access goes', function (string $redirectUri, string $destination) {
    $user = User::factory()->create(['email' => 'ada@example.com']);

    openConsent($user, '<b>Claude</b>', $redirectUri)->assertOk()
        ->assertSee('<b>Claude</b>')
        ->assertDontSee('<b>Claude</b>', false)
        ->assertSee('ada@example.com')
        ->assertSee('Search, read and save your memories')
        ->assertSee($destination);
})->with([
    'website' => [CLAUDE_CALLBACK, 'claude.ai'],
    'local app' => ['http://127.0.0.1:3118/callback', 'an app on this computer (127.0.0.1:3118)'],
]);

/** Submits a form exactly as the page renders it: tests skip the CSRF check, so a missing field would go unnoticed. */
function submitForm(TestResponse $page, string $button, array $typed = []): TestResponse
{
    $document = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    $form = collect($document->querySelectorAll('form'))->sole(fn ($form) => trim($form->querySelector('button')->textContent) === $button);
    $fields = collect($form->querySelectorAll('input[type=hidden]'))->mapWithKeys(fn ($input) => [$input->getAttribute('name') => $input->getAttribute('value')]);

    expect($form->getAttribute('method'))->toBe('POST')->and($fields['_token'] ?? null)->toBe(session()->token());

    return test()->post($form->getAttribute('action'), [...$fields->all(), ...$typed]);
}

test('allowing access gives the app a token of the signed-in user', function () {
    [$user] = User::factory()->count(2)->create();
    $page = openConsent($user);

    $location = submitForm($page, 'Allow access')->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith(CLAUDE_CALLBACK.'?');
    $answer = Request::create($location);
    expect($answer->query('state'))->toBe('client-state');

    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => DB::table('oauth_clients')->value('id'),
        'redirect_uri' => CLAUDE_CALLBACK,
        'code' => $answer->query('code'),
        'code_verifier' => CODE_VERIFIER,
    ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);

    expect(DB::table('oauth_access_tokens')->sole())->user_id->toBe($user->id)->scopes->toBe('["mcp:use"]');
});

test('cancelling gives the app nothing', function () {
    $page = openConsent(User::factory()->create());

    $location = submitForm($page, 'Cancel')->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith(CLAUDE_CALLBACK.'?')
        ->and(Request::create($location)->query('error'))->toBe('access_denied')
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

test('the user can switch to another account without leaving the dashboard', function () {
    config(['sanctum.stateful' => ['app.memry.test']]);
    $dashboardUser = User::factory()->create();
    Auth::guard('web')->login($dashboardUser);
    $page = openConsent(User::factory()->create(['email' => 'work@example.com']));

    // The dashboard shares the session, so its requests must not change where the switch returns to.
    $this->get('/api/me', ['Origin' => 'https://app.memry.test', 'Accept' => 'application/json'])->assertOk();

    $authorize = submitForm($page, 'Use another account')->assertRedirect()->headers->get('Location');
    expect(Request::create($authorize)->getPathInfo())->toBe('/oauth/authorize')
        ->and(Request::create($authorize)->query('state'))->toBe('client-state');
    $this->get($authorize)->assertRedirect('/oauth/login');
    expect(Auth::guard('web')->id())->toBe($dashboardUser->id);

    submitForm($this->get('/oauth/login'), 'Send code', ['email' => 'home@example.com']);
    $code = Mail::sent(LoginCodeMail::class)->last()->code;
    $location = submitForm($this->get('/oauth/login/code'), 'Sign in', ['code' => $code])->assertRedirect()->headers->get('Location');

    $this->get($location)->assertOk()->assertSee('home@example.com')->assertDontSee('work@example.com');
});

test('the consent page never names a site the access does not go to', function (string $redirectUri, string $destination) {
    $page = openConsent(User::factory()->create(), 'App', $redirectUri)->assertOk();

    expect(HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('#destination')->textContent)->toBe($destination);
})->with([
    'backslash before the real-looking host' => ['https://evil.test\\@claude.ai/cb', 'https://evil.test\\@claude.ai/cb'],
    'user info' => ['https://claude.ai@evil.test/cb', 'https://claude.ai@evil.test/cb'],
    'app scheme' => ['myapp://claude.ai/cb', 'myapp://claude.ai/cb'],
    'app scheme on localhost' => ['cursor://localhost/cb', 'cursor://localhost/cb'],
    'text that reads backwards' => ["https://\u{202E}ia.edualc@evil.test/cb", 'https://%E2%80%AEia.edualc@evil.test/cb'],
    'no slashes' => ['https:evil.test/cb', 'https:evil.test/cb'],
    'host that starts like this computer' => ['http://127.0.0.1.evil.test/cb', '127.0.0.1.evil.test'],
    'port' => ['https://claude.ai:8443/cb', 'claude.ai:8443'],
    'IPv6 loopback' => ['http://[::1]:3118/cb', 'an app on this computer ([::1]:3118)'],
]);

test('the consent page shows the requested address of an app that registered several', function () {
    $url = authorizeUrl();
    DB::table('oauth_clients')->update(['redirect_uris' => json_encode(['https://first.test/cb', CLAUDE_CALLBACK])]);

    $this->actingAs(OAuthUser::find(User::factory()->create()->id), 'oauth-web')->get($url)->assertOk()->assertSee('claude.ai')->assertDontSee('first.test');
});

test('the consent page lists the access even when the app names no scope', function (string $scope) {
    $url = str_replace('scope=mcp%3Ause', "scope={$scope}", authorizeUrl());

    $this->actingAs(OAuthUser::find(User::factory()->create()->id), 'oauth-web')->get($url)->assertOk()->assertSee('Search, read and save your memories');
})->with(['', '*']);

test('answering a consent page after the session ended asks to sign in, and only OAuth pages do', function () {
    $this->post('/oauth/authorize', ['auth_token' => 'x'])->assertRedirect('/oauth/login');

    expect($this->get('/api/me')->headers->get('Location'))->toBeNull();
});

test('the OAuth pages cannot be framed by another site', function (string $page) {
    $response = $page === 'consent' ? openConsent(User::factory()->create()) : $this->get($page);

    $response->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    expect($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")->toContain("default-src 'none'");
})->with(['consent', '/oauth/login']);
