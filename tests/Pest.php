<?php

use App\Memory\Domain\Observation;
use App\Memory\Infrastructure\Persistence\EloquentMemoryRepository;
use App\Models\OAuthUser;
use App\Models\User;
use App\Team\Application\ProvisionPersonalTeam;
use App\Team\Domain\AccessContext;
use App\Team\Domain\AccessContextResolver;
use App\Team\Domain\ProjectAccess;
use App\Team\Domain\ProjectAccessPolicy;
use App\Team\Domain\Role;
use App\Team\Infrastructure\Persistence\TeamRecord;
use App\Usage\Application\OtlpMetricsParser;
use App\Usage\Domain\ParsedUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/*
 * Exact response text of a successful MCP tool result, for goldens
 * (assertSee only matches substrings). An error result never passes.
 */
TestResponse::macro('assertExactText', function (string $text) {
    /** @var TestResponse $this */
    $this->assertHasNoErrors();
    Assert::assertSame([$text], $this->content(), 'The MCP response text does not match exactly.');

    return $this;
});

/*
 * Exact text of an MCP error result: pins that today's response IS an error.
 */
TestResponse::macro('assertExactError', function (string $text) {
    /** @var TestResponse $this */
    $this->assertHasErrors();
    Assert::assertSame([$text], $this->errors(), 'The MCP error text does not match exactly.');

    return $this;
});

/*
 * Thin wrappers over the repositories, so a later slice that changes their
 * signatures only touches these helpers, never the test bodies.
 */
function contextFor(User $user): AccessContext
{
    return app(AccessContextResolver::class)->resolve($user);
}

/*
 * Characterization tests save through the repository without a team, so they read back as
 * legacy rows: system context, narrowed to the user, as the reads were before team scoping.
 * Tenant isolation is covered with real contexts in ScopedReadsTest.
 */
function recall(User $user, int $id): ?Observation
{
    return (new EloquentMemoryRepository)->find(contextFor($user), $id);
}

/**
 * @return list<Observation>
 */
function searchFor(User $user, string $query, int $limit = 10, ?string $project = null): array
{
    return (new EloquentMemoryRepository)->search(contextFor($user), $query, $limit, $project);
}

function remember(User $user, string $title, string $content, string $project = 'dbmcp', string $type = 'decision', ?string $topicKey = null): Observation
{
    return (new EloquentMemoryRepository)->save(new Observation(
        userId: $user->id,
        sessionId: 'session-1',
        type: $type,
        title: $title,
        content: $content,
        project: $project,
        scope: 'project',
        topicKey: $topicKey,
        teamId: contextFor($user)->teamId,
    ));
}

function teamMemory(int $teamId, User $author, string $title, string $project = 'dbmcp'): Observation
{
    return (new EloquentMemoryRepository)->save(new Observation(
        userId: $author->id, sessionId: 's', type: 'decision', title: $title, content: 'sanctum content',
        project: $project, scope: 'project', topicKey: null, teamId: $teamId,
    ));
}

function sharedTeamOf(User $user): int
{
    return TeamRecord::factory()->create(['owner_id' => $user->id])->id;
}

/*
 * observations.team_id and user_prompts.team_id are NOT NULL. Tests of the backfill and of the
 * legacy-row contract need rows without a team, so they relax both columns for the test (the
 * DDL rolls back with the test transaction).
 */
function allowRowsWithoutTeam(): void
{
    foreach (['set_observations_team_id_not_null', 'set_user_prompts_team_id_not_null'] as $name) {
        (require collect(glob(database_path("migrations/*_{$name}.php")))->sole())->down();
    }
}

/*
 * Dashboard read helpers.
 */
function bearerOf(User $user): array
{
    return ['Authorization' => 'Bearer '.$user->createTeamToken('cli', contextFor($user)->teamId)->plainTextToken];
}

/*
 * The app instance is reused across requests inside one test, so the guard would keep the first caller.
 */
function readAs(array $headers, string $uri): Illuminate\Testing\TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders($headers)->getJson($uri);
}

function deleteAs(array $headers, string $uri): Illuminate\Testing\TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders($headers)->deleteJson($uri);
}

/*
 * The shipped policy grants members no project yet; pin one to exercise the filter. Null grants every project.
 *
 * @param  list<int>|null  $projectIds
 */
function pinMemberAccess(?array $projectIds = null): void
{
    app()->bind(ProjectAccessPolicy::class, fn () => new class($projectIds) implements ProjectAccessPolicy
    {
        public function __construct(private ?array $projectIds) {}

        public function for(Role $role, int $teamId, int $userId): ProjectAccess
        {
            return $role === Role::Member && $this->projectIds !== null ? ProjectAccess::only(...$this->projectIds) : ProjectAccess::all();
        }
    });
}

/*
 * A dashboard session for the user: a stateful origin plus the web guard, as the SPA cookie resolves to.
 */
function sessionOf(User $user): TestCase
{
    config(['sanctum.stateful' => ['app.memry.test']]);
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->withHeaders(['Origin' => 'https://app.memry.test', 'Referer' => 'https://app.memry.test/']);
}

function personalMemory(User $author, string $title, string $project = 'dbmcp'): Observation
{
    return (new EloquentMemoryRepository)->save(new Observation(
        userId: $author->id, sessionId: 's', type: 'decision', title: $title, content: 'private notes',
        project: $project, scope: 'personal', topicKey: null, teamId: contextFor($author)->teamId,
    ));
}

/*
 * OTLP/HTTP JSON builders shared by the usage parser and ingest tests.
 */
function attrs(array $pairs): array
{
    return collect($pairs)->map(fn ($v, $k) => ['key' => $k, 'value' => is_int($v) ? ['intValue' => (string) $v] : ['stringValue' => $v]])->values()->all();
}

function sumMetric(string $name, array $dataPoints, mixed $temporality = 1): array
{
    return ['name' => $name, 'unit' => 'tokens', 'sum' => ['aggregationTemporality' => $temporality, 'isMonotonic' => true, 'dataPoints' => $dataPoints]];
}

function otlp(array ...$metrics): array
{
    return ['resourceMetrics' => [[
        'resource' => ['attributes' => attrs(['service.name' => 'claude-code'])],
        'scopeMetrics' => [['scope' => ['name' => 'com.anthropic.claude_code'], 'metrics' => $metrics]],
    ]]];
}

function tokenPoint(string $type, string $value, string $model = 'claude-opus-4-7', string $start = '1760000000000000000', string $end = '1760000060000000000'): array
{
    return [
        'attributes' => attrs(['type' => $type, 'model' => $model, 'query_source' => 'main', 'session.id' => 'sess-1']),
        'startTimeUnixNano' => $start,
        'timeUnixNano' => $end,
        'asInt' => $value,
    ];
}

/** Runs the parser on a payload built as a PHP array, decoded the way the controller decodes the body. */
function parseOtlp(array|stdClass $payload): ParsedUsage
{
    return (new OtlpMetricsParser('test-series-key'))(json_decode(json_encode($payload)));
}

// Providers read the flag while the application boots, so it has to boot again with it on.
function bootWithOAuth(string $flag = 'true'): void
{
    $_SERVER['MEMRY_OAUTH_ENABLED'] = $flag;
    test()->refreshApplication();
    test()->refreshDatabase();
}

/** Throwaway signing keys, generated once per run. */
function usePassportKeys(): void
{
    static $keys = null;

    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $keys = [$private, openssl_pkey_get_details($key)['key']];
    }

    config(['passport.private_key' => $keys[0], 'passport.public_key' => $keys[1]]);
}

/*
 * OAuth sign-in helpers.
 */
const PKCE_VERIFIER = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

function userWithTeam(): User
{
    return tap(User::factory()->create(), fn (User $user) => app(ProvisionPersonalTeam::class)->forUser($user->id));
}

function askForAccess(User $user, string $clientId, string $redirectUri, string $scope = 'mcp:use'): Illuminate\Testing\TestResponse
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

function callMcp(?string $token, string $method = 'tools/list', array $params = []): Illuminate\Testing\TestResponse
{
    app('auth')->forgetGuards();
    test()->flushHeaders();

    return test()->withHeaders($token === null ? [] : ['Authorization' => "Bearer {$token}"])
        ->postJson('/mcp/memory', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
}
