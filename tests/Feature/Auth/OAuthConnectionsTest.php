<?php

use App\Models\User;
use App\OAuth\OAuthConnections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    bootWithOAuth();
    usePassportKeys();
});

afterEach(function () {
    unset($_SERVER['MEMRY_OAUTH_ENABLED']);
});

function connectionsOf(User $user): TestResponse
{
    test()->flushSession()->flushHeaders();

    return readAs(bearerOf($user), '/api/auth/connections');
}

function disconnect(User $user, string $id): TestResponse
{
    test()->flushSession()->flushHeaders();

    return deleteAs(bearerOf($user), "/api/auth/connections/{$id}");
}

function renewOAuth(array $signIn): TestResponse
{
    return test()->flushHeaders()->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $signIn['client_id'], 'refresh_token' => $signIn['refresh_token']]);
}

test('it lists the apps connected to the account, and nobody else\'s, without secrets', function () {
    [$ana, $bob] = [userWithTeam(), userWithTeam()];
    $claude = connectWithOAuth($ana);
    $local = connectWithOAuth($ana, 'http://localhost:3118/callback');
    connectWithOAuth($bob);

    $response = connectionsOf($ana)->assertOk();

    $rows = collect($response->json('data'))->keyBy('id');
    expect($rows->keys()->all())->toEqualCanonicalizing([$claude['client_id'], $local['client_id']])
        ->and(array_keys($rows->first()))->toBe(['id', 'name', 'destination', 'created_at', 'last_active_at', 'expires_at'])
        ->and($rows[$claude['client_id']])->toMatchArray(['name' => 'Claude', 'destination' => 'claude.ai'])
        ->and($rows[$local['client_id']]['destination'])->toBe('an app on your computer (localhost:3118)')
        ->and(now()->diffInDays($rows[$claude['client_id']]['expires_at']))->toBeBetween(29.9, 30.1);
});

test('a renewed app is still one connection, and an ended one is not listed', function () {
    $user = userWithTeam();
    $renewed = connectWithOAuth($user);
    renewOAuth($renewed)->assertOk();
    $ended = connectWithOAuth($user);
    DB::table('oauth_access_tokens')->where('client_id', $ended['client_id'])->update(['expires_at' => now()->subDays(31)]);
    DB::table('oauth_refresh_tokens')->whereIn('access_token_id', DB::table('oauth_access_tokens')->where('client_id', $ended['client_id'])->select('id'))->update(['expires_at' => now()->subDay()]);

    expect(connectionsOf($user)->json('data.*.id'))->toBe([$renewed['client_id']]);
});

test('an app whose access expired but can renew is still connected', function () {
    $user = userWithTeam();
    connectWithOAuth($user);
    DB::table('oauth_access_tokens')->update(['expires_at' => now()->subDay()]);

    expect(connectionsOf($user)->json('data'))->toHaveCount(1);
});

test('removing a connection cuts its access and renewal at once, and only its own', function () {
    $user = userWithTeam();
    $removed = connectWithOAuth($user);
    $kept = connectWithOAuth($user);

    disconnect($user, $removed['client_id'])->assertNoContent();

    callMcp($removed['access_token'])->assertUnauthorized();
    renewOAuth($removed)->assertClientError();
    callMcp($kept['access_token'])->assertOk();
    expect(connectionsOf($user)->json('data.*.id'))->toBe([$kept['client_id']]);
});

test('removing a connection leaves other accounts of the same app connected', function () {
    [$ana, $bob] = [userWithTeam(), userWithTeam()];
    $signIn = connectWithOAuth($ana);
    DB::table('oauth_access_tokens')->insert(['id' => $id = Str::random(80), 'user_id' => $bob->id, 'client_id' => $signIn['client_id'], 'revoked' => false, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHour()]);

    disconnect($ana, $signIn['client_id'])->assertNoContent();

    expect(DB::table('oauth_access_tokens')->pluck('id')->all())->toBe([$id])
        ->and(connectionsOf($bob)->json('data'))->toHaveCount(1);
});

test('someone else\'s connection and an unknown one get the same 404', function () {
    $signIn = connectWithOAuth(userWithTeam());
    $user = userWithTeam();

    $foreign = disconnect($user, $signIn['client_id'])->assertNotFound();
    $unknown = disconnect($user, (string) Str::uuid())->assertNotFound();
    disconnect($user, 'not-a-uuid')->assertNotFound();

    expect($foreign->getContent())->toBe($unknown->getContent());
    callMcp($signIn['access_token'])->assertOk();
});

// Two real connections cannot see each other's rows inside a test transaction, so this pins the locks that make them take turns.
test('a renewal and a removal of the same app take turns', function () {
    $user = userWithTeam();
    $signIn = connectWithOAuth($user);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (preg_match('/"oauth_(clients|access_tokens|refresh_tokens|auth_codes)"/', $query->sql)) {
            $locks[] = preg_match('/for (share|update)$/', $query->sql, $match) ? $match[1] : 'none';
        }
    });

    renewOAuth($signIn)->assertOk();
    expect($locks[0])->toBe('share');

    $locks = [];
    app(OAuthConnections::class)->disconnect($user->id, $signIn['client_id']);
    expect($locks[0])->toBe('update');
});

test('a renewal takes its turn wherever the client id comes from', function (string $url, bool $basic) {
    $signIn = connectWithOAuth(userWithTeam());
    $first = null;
    DB::listen(function ($query) use (&$first) {
        if (str_contains($query->sql, '"oauth_')) {
            $first ??= $query->sql;
        }
    });

    $body = ['grant_type' => 'refresh_token', 'refresh_token' => $signIn['refresh_token']];
    $headers = $basic ? ['Authorization' => 'Basic '.base64_encode($signIn['client_id'].':')] : [];
    $this->flushHeaders()->post($url, $basic ? $body : $body + ['client_id' => $signIn['client_id']], $headers)->assertOk();

    expect($first)->toEndWith('for share');
})->with([
    'body' => ['/oauth/token', false],
    'basic auth' => ['/oauth/token', true],
    'another id in the query string' => ['/oauth/token?client_id=x', false],
    'basic auth with another id in the query string' => ['/oauth/token?client_id=x', true],
]);

test('a token request with a client id that is not one gets the usual OAuth error', function (?string $clientId) {
    $this->postJson('/oauth/token', array_filter(['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => $clientId]))
        ->assertClientError()->assertJsonStructure(['error']);
})->with(['missing' => null, 'not a uuid' => 'nope', 'unknown' => '01a2cd66-28b9-73b6-b90e-c8c2805987d5']);

test('removing a connection keeps the app while someone else is signing in with it', function () {
    [$ana, $bob] = [userWithTeam(), userWithTeam()];
    $signIn = connectWithOAuth($ana);
    DB::table('oauth_auth_codes')->insert(['id' => Str::random(80), 'user_id' => $bob->id, 'client_id' => $signIn['client_id'], 'revoked' => false, 'expires_at' => now()->addMinutes(5)]);

    disconnect($ana, $signIn['client_id'])->assertNoContent();

    expect(DB::table('oauth_auth_codes')->count())->toBe(1);
});

test('memory:revoke also cancels a sign-in that was allowed but not finished', function () {
    $ana = userWithTeam();
    $signIn = connectWithOAuth($ana);
    DB::table('oauth_access_tokens')->delete();
    DB::table('oauth_auth_codes')->update(['revoked' => false]);

    $this->artisan('memory:revoke', ['email' => $ana->email])->assertSuccessful();

    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
});

test('connections need full access: OAuth and usage tokens cannot see or remove them', function () {
    $user = userWithTeam();
    $signIn = connectWithOAuth($user);
    $usage = $user->createToken('usage', ['usage:write'])->plainTextToken;

    foreach ([[$signIn['access_token'], 401], [$usage, 403], ['junk', 401]] as [$token, $status]) {
        $this->flushSession()->flushHeaders();
        readAs(['Authorization' => "Bearer {$token}"], '/api/auth/connections')->assertStatus($status);
        deleteAs(['Authorization' => "Bearer {$token}"], "/api/auth/connections/{$signIn['client_id']}")->assertStatus($status);
    }
});

test('the dashboard session can list and remove connections', function () {
    $user = userWithTeam();
    $signIn = connectWithOAuth($user);
    $this->flushSession()->flushHeaders();

    expect(sessionOf($user)->getJson('/api/auth/connections')->assertOk()->json('data.*.id'))->toBe([$signIn['client_id']]);
    sessionOf($user)->deleteJson("/api/auth/connections/{$signIn['client_id']}")->assertNoContent();
});

test('connections are throttled per user', function () {
    $headers = bearerOf(userWithTeam());

    foreach (range(1, 10) as $i) {
        readAs($headers, '/api/auth/connections')->assertOk();
    }
    readAs($headers, '/api/auth/connections')->assertTooManyRequests();
});

test('with OAuth off the list still answers, so what was left can be removed', function () {
    $user = userWithTeam();
    $signIn = connectWithOAuth($user);
    config(['memry.oauth.enabled' => false]);

    expect(connectionsOf($user)->assertOk()->json('data'))->toHaveCount(1);
    disconnect($user, $signIn['client_id'])->assertNoContent();
});

test('deleting the account removes its connections', function () {
    [$ana, $bob] = [userWithTeam(), userWithTeam()];
    $gone = connectWithOAuth($ana);
    $kept = connectWithOAuth($bob);
    $this->flushSession()->flushHeaders();
    app('auth')->forgetGuards();

    $this->withHeaders(bearerOf($ana))->deleteJson('/api/account', ['email' => $ana->email])->assertNoContent();

    callMcp($gone['access_token'])->assertUnauthorized();
    renewOAuth($gone)->assertClientError();
    callMcp($kept['access_token'])->assertOk();
});

test('memory:revoke also removes the connections of the user', function () {
    [$ana, $bob] = [userWithTeam(), userWithTeam()];
    $ana->createToken('cli');
    $gone = connectWithOAuth($ana);
    $kept = connectWithOAuth($bob);

    $this->artisan('memory:revoke', ['email' => $ana->email])
        ->expectsOutput('Revoked 1 tokens.')
        ->expectsOutput('Removed 1 OAuth connections.')
        ->assertSuccessful();

    callMcp($gone['access_token'])->assertUnauthorized();
    renewOAuth($gone)->assertClientError();
    callMcp($kept['access_token'])->assertOk();
});
