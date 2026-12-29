<?php

use App\ApiRoutes;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Http\Middleware\EnsureFeatureExists;
use App\Http\Middleware\HideInstanceRoutes;
use App\Http\Middleware\RequireInstanceAdministrator;
use App\Http\Middleware\RequireTokenAbility;
use App\Mail\PlanNotice;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\CommunityPlan;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;

/*
 * The routes of the administrators of the instance about the plans (#1910, ADR 0090). An administrator reads what was given to a
 * community, gives a plan and ends it. For everybody else, the addresses do not exist
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    plansConfigured();
    Mail::fake();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Garden Club', 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->administrator = User::factory()->withUserProfile()->create(['name' => 'Ada Lind', 'email' => 'operator@example.com']);
    config()->set(['communities.reserved_names_owners' => ['operator@example.com', 'later@example.com'], 'app.name' => 'Example Site']);
    CommunityPlan::settle($this->community);
});

function planGrants(?Community $community = null, ?CommunityPlanGrant $grant = null): string
{
    $params = [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid];

    return '/'.($grant === null
        ? ApiRoutes::path(ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANTS, $params)
        : ApiRoutes::path(ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANT, [...$params, ApiRoutes::PARAM_PLAN_GRANT => $grant->cuid]));
}

/**
 * A request with any body, with the cookies of the browser of the test
 *
 * @param  array<string, string>  $server
 */
function planCall(string $method, string $address, array $server = [], ?string $body = null): TestResponse
{
    $case = test()->target;
    $cookies = Closure::bind(fn (): array => $this->prepareCookiesForRequest(), $case, $case::class)();

    return test()->call($method, $address, cookies: $cookies, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', ...$server], content: $body);
}

/**
 * What a page of the application sends with its requests: the session of the person, and the token of its forms
 *
 * @return array{array<string, string>, array<string, string>} The headers and the cookies
 */
function planSession(User $user): array
{
    // The limit of the form is not a part of these tests
    cache()->store()->flush();
    $cookies = signInWithForm($user)['session'];
    $token = session()->token();

    return [['HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/dashboard', 'HTTP_X_CSRF_TOKEN' => $token], $cookies];
}

/**
 * All that an answer tells. The date and the nonce of the policy are of each answer by itself
 *
 * @return array{int, array<string, list<string|null>>, string}
 */
function planAnswer(TestResponse $answer): array
{
    $headers = array_diff_key($answer->headers->all(), array_flip(['date', 'content-security-policy']));
    ksort($headers);

    return [$answer->status(), $headers, (string) $answer->getContent()];
}

// ---------------------------------------------------------------------------------------------------------------------
// Everybody else
// ---------------------------------------------------------------------------------------------------------------------

// How a person comes: the headers of the request, and the cookies. The host of the stateful requests is one of config/sanctum.php
dataset('ways', [
    'without an account' => [static fn (User $user): array => [[], []]],
    'with a token that is not valid' => [static fn (User $user): array => [['HTTP_AUTHORIZATION' => 'Bearer 1|nothing'], []]],
    'with a token for everything' => [static fn (User $user): array => [['HTTP_AUTHORIZATION' => 'Bearer '.$user->createToken('All', ['*'])->plainTextToken], []]],
    'with a token for the instance' => [static fn (User $user): array => [['HTTP_AUTHORIZATION' => 'Bearer '.$user->createToken('Instance', ['instance:read', 'instance:write'])->plainTextToken], []]],
    'with a token for something else' => [static fn (User $user): array => [['HTTP_AUTHORIZATION' => 'Bearer '.$user->createToken('Posts', ['posts:read'])->plainTextToken], []]],
    'with a session' => [planSession(...)],
    'with a session, and no token of a form' => [static fn (User $user): array => [array_diff_key(planSession($user)[0], ['HTTP_X_CSRF_TOKEN' => 1]), signInWithForm($user)['session']]],
    'with a page of the application and no session' => [static fn (User $user): array => [['HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/'], []]],
]);

test('for everybody else each address of the operator answers as one that does not exist, with the same body and the same headers', function (string $who, Closure $way) {
    $user = match ($who) {
        'the owner' => $this->c['owner'],
        'a member' => $this->c['member'],
        'an outsider' => $this->c['outsider'],
        // The address is in the setting, and nobody proved it
        'an administrator without a verified address' => User::factory()->withUserProfile()->unverified()->create(['email' => 'later@example.com']),
    };
    $grant = app(GivesCommunityPlans::class)->giveFromTheServer($this->community, ['plan' => 'oak', 'reason' => 'Pilot']);
    $gone = (new Community)->forceFill(['cuid' => 'nothing0nothing0nothing0']);
    $before = [DB::table('community_plan_grants')->get()->all(), DB::table('communities')->orderBy('id')->get()->all()];

    $calls = [
        ['GET', planGrants(), null], ['HEAD', planGrants(), null], ['OPTIONS', planGrants(), null], ['PUT', planGrants(), '{}'], ['GET', planGrants($gone), null],
        ['POST', planGrants(), '{"plan":"forest","reason":"Mine"}'], ['POST', planGrants(), 'not json'], ['POST', planGrants($gone), '{}'],
        ['DELETE', planGrants(null, $grant), '{"reason":"Mine"}'], ['GET', planGrants(null, $grant), null],
    ];
    [$server, $cookies] = $way($user);
    // Also what the person sees on the page of the tokens: the token was not used
    $tokens = DB::table('personal_access_tokens')->get()->all();
    foreach ($calls as [$method, $address, $body]) {
        browserWith($cookies);
        $expected = planAnswer(planCall($method, '/api/v1/no-such-thing', $server, $body));
        browserWith($cookies);

        $reads = [];
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            $reads[] = $query->sql;
        });
        expect(planAnswer(planCall($method, $address, $server, $body)))->toBe($expected, "{$method} {$address}")
            ->and($expected[0])->toBe(404)
            // Nothing of the address is read
            ->and(preg_grep('/community_plan_grants|"communities"/', $reads))->toBe([], "{$method} {$address}");
    }

    expect([DB::table('community_plan_grants')->get()->all(), DB::table('communities')->orderBy('id')->get()->all()])->toEqual($before)
        ->and(DB::table('personal_access_tokens')->get()->all())->toEqual($tokens);
})->with(['the owner', 'a member', 'an outsider', 'an administrator without a verified address'])->with('ways');

test('a session without the token of a form gets the same answer, and gives nothing, also for an administrator', function (string $who) {
    [$server, $cookies] = planSession($who === 'an administrator' ? $this->administrator : $this->c['member']);
    // The framework does not ask for this token in tests
    app()->bind(PreventRequestForgery::class, static fn (): PreventRequestForgery => new class(app(), app('encrypter')) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
    $post = static function (string $address, array $server) use ($cookies): TestResponse {
        browserWith($cookies);

        return planCall('POST', $address, $server, '{"plan":"oak","reason":"Pilot"}');
    };
    $withoutToken = array_diff_key($server, ['HTTP_X_CSRF_TOKEN' => 1]);

    expect(planAnswer($post(planGrants(), $withoutToken)))->toBe(planAnswer($post('/api/v1/no-such-thing', $withoutToken)))
        ->and($post(planGrants(), $withoutToken)->status())->toBe(404)
        ->and(CommunityPlanGrant::query()->count())->toBe(0)
        ->and($post(planGrants(), $server)->status())->toBe($who === 'an administrator' ? 201 : 404);
})->with(['an administrator', 'a member']);

test('another type of request gets the same answer: no JSON, and no word about JSON', function (string $accept) {
    $server = ['HTTP_ACCEPT' => $accept, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->c['owner']->createToken('All', ['*'])->plainTextToken];
    $expected = planAnswer(planCall('POST', '/api/v1/no-such-thing', $server, 'plan=oak'));

    expect(planAnswer(planCall('POST', planGrants(), $server, 'plan=oak')))->toBe($expected)->and($expected[0])->toBe(404);
})->with(['*/*', 'text/html']);

test('with two slashes at the start, the address is another one', function () {
    $answers = [];
    foreach (['/instance/communities/x/plan-grants', '/no-such-thing'] as $path) {
        $answer = planCall('GET', 'http://localhost//api/v1'.$path);
        // Each answer starts its own session
        $answer->headers->remove('set-cookie');
        $answers[] = planAnswer($answer);
    }

    expect($answers[0])->toBe($answers[1])->and($answers[0][0])->toBe(404);
});

test('an address with encoded letters is the same address, and gets the same answer', function (string $address, Closure $way) {
    $path = '/communities/'.$this->community->cuid.'/plan-grants';
    [$server] = $way($this->c['owner']);
    $tokens = DB::table('personal_access_tokens')->get()->all();

    expect(planAnswer(planCall('GET', $address.$path, $server)))->toBe($expected = planAnswer(planCall('GET', '/api/v1/no-such-thing'.$path, $server)))
        ->and($expected[0])->toBe(404)
        // The token was not used
        ->and(DB::table('personal_access_tokens')->get()->all())->toEqual($tokens);
    // The router reads it as the address of the operator
    newBrowser();
    planCall('GET', $address.$path, ['HTTP_AUTHORIZATION' => 'Bearer '.$this->administrator->createToken('All', ['*'])->plainTextToken])->assertOk();
})->with(['a letter' => ['/api/v1/instanc%65'], 'a slash' => ['/api/v1%2Finstance']])->with([
    'without an account' => [static fn (User $user): array => [[]]],
    'with a token for everything' => [static fn (User $user): array => [['HTTP_AUTHORIZATION' => 'Bearer '.$user->createToken('All', ['*'])->plainTextToken]]],
]);

test('on every other address an empty text is still no value', function () {
    $empty = [];
    RouteFacade::post('/api/v1/instances', static function (Request $request) use (&$empty): string {
        $empty[] = $request->input('until');

        return 'read';
    });
    RouteFacade::post('/another-page', static function (Request $request) use (&$empty): string {
        $empty[] = $request->input('until');

        return 'read';
    });

    $this->postJson('/api/v1/instances', ['until' => ''])->assertOk();
    $this->postJson('/another-page', ['until' => ''])->assertOk();
    expect($empty)->toBe([null, null]);
});

test('an administrator who sends a form reads that the API takes JSON', function () {
    $token = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->administrator->createToken('All', ['*'])->plainTextToken];

    planCall('POST', planGrants(), $token, 'plan=oak&reason=Pilot')->assertStatus(415);
    expect(CommunityPlanGrant::query()->count())->toBe(0);
});

test('an administrator whose address leaves the setting, or changes, loses the routes at once', function () {
    $token = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->administrator->createToken('All', ['*'])->plainTextToken];
    planCall('GET', planGrants(), $token)->assertOk();
    expect($this->administrator->tokens()->sole()->last_used_at)->not->toBeNull();

    config()->set('communities.reserved_names_owners', ['somebody@example.com']);
    newBrowser();
    planCall('GET', planGrants(), $token)->assertNotFound();

    config()->set('communities.reserved_names_owners', ['operator@example.com']);
    $this->administrator->forceFill(['email' => 'other@example.com'])->save();
    newBrowser();
    planCall('GET', planGrants(), $token)->assertNotFound();
});

test('without plans the addresses do not exist for an administrator either', function (Closure $noPlans) {
    $noPlans();
    $token = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->administrator->createToken('All', ['*'])->plainTextToken];
    foreach (['GET', 'POST', 'PUT'] as $method) {
        $expected = planAnswer(planCall($method, '/api/v1/no-such-thing', $token, '{}'));
        expect(planAnswer(planCall($method, planGrants(), $token, '{}')))->toBe($expected, $method)->and($expected[0])->toBe(404);
    }
})->with([
    'no file' => [static function (): void {
        config()->set('plans', null);
    }],
    'the switch is off' => [static function (): void {
        config()->set('features.off', ['plans']);
    }],
]);

test('each route of the operator asks who the person is, before the ability, the limit and the item of the address', function () {
    $checked = 0;
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        $middleware = array_values(array_filter(app('router')->gatherRouteMiddleware($route), is_string(...)));
        $isOfTheOperator = str_starts_with($route->uri(), ApiRoutes::BASE_PATH.'/'.ApiRoutes::INSTANCE);
        // Also the other way round: an ability of the instance is on no other address
        $hasAbility = preg_grep('/^'.preg_quote(RequireTokenAbility::class).':.*instance:/', $middleware) !== [];
        expect($hasAbility)->toBe($isOfTheOperator, $route->uri())
            ->and(in_array(RequireInstanceAdministrator::class, $middleware, true))->toBe($isOfTheOperator, $route->uri());
        if (! $isOfTheOperator) {
            continue;
        }
        $checked++;
        $order = [];
        foreach ($middleware as $index => $entry) {
            foreach ([EnsureFeatureExists::class, AuthenticatesRequests::class, RequireInstanceAdministrator::class, RequireTokenAbility::class, ThrottleRequests::class, SubstituteBindings::class] as $class) {
                if (is_a(explode(':', $entry, 2)[0], $class, true)) {
                    $order[$class] ??= $index;
                }
            }
        }
        expect(array_keys($order))->toBe([EnsureFeatureExists::class, AuthenticatesRequests::class, RequireInstanceAdministrator::class, RequireTokenAbility::class, ThrottleRequests::class, SubstituteBindings::class], $route->uri());
    }
    expect($checked)->toBe(3);
});

test('an address of the operator that nobody guards answers 404, also for an administrator', function () {
    RouteFacade::get('/api/v1/instance/forgotten', static fn (): string => 'open');
    RouteFacade::get('/api/v1/instances', static fn (): string => 'another address');

    $this->actingAs($this->administrator)->getJson('/api/v1/instance/forgotten')->assertNotFound();
    $this->getJson('/api/v1/instances')->assertOk();
    expect(HideInstanceRoutes::isInstanceAddress(Request::create('/api/v1/instance/forgotten')))->toBeTrue()
        ->and(HideInstanceRoutes::isInstanceAddress(Request::create('/api/v1/instances')))->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// An administrator of the instance
// ---------------------------------------------------------------------------------------------------------------------

test('an administrator gives a plan, reads who gave it, and ends it', function (string $way) {
    [$server, $cookies] = $way === 'a session' ? planSession($this->administrator)
        : [['HTTP_AUTHORIZATION' => 'Bearer '.$this->administrator->createToken('T', $way === 'a token for everything' ? ['*'] : ['instance:read', 'instance:write'])->plainTextToken], []];
    browserWith($cookies);
    // The browser keeps nothing of it, as of each answer to a person who is signed in
    planCall('GET', planGrants(), $server)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
        'category' => 'business', 'type' => 'success', 'message' => 'Plans that were given to the community',
        'data' => ['plan' => ['key' => 'acorn', 'name' => 'Acorn'], 'kept_plan' => null, 'exemption' => null, 'grants' => []],
    ]);

    $given = planCall('POST', planGrants(), $server, '{"plan":"oak","reason":" Pilot of the course ","until":"2027-06-30"}')->assertCreated();
    $grant = CommunityPlanGrant::query()->sole();
    $row = [
        'cuid' => $grant->cuid, 'plan' => ['key' => 'oak', 'name' => 'Oak'], 'reason' => 'Pilot of the course', 'starts_on' => '2027-03-10', 'ends_on' => '2027-06-30',
        'given_by' => ['cuid' => $this->administrator->cuid, 'name' => 'Ada Lind'], 'ended_at' => null, 'end_kind' => null, 'end_reason' => null, 'ended_by' => null,
    ];
    expect($given->json('message'))->toBe('The plan was given. The owner gets an email with the reason.')
        ->and($given->json('data'))->toBe(['plan' => ['key' => 'oak', 'name' => 'Oak'], 'kept_plan' => null, 'exemption' => null, 'grants' => [$row]])
        ->and($this->community->refresh()->plan_key)->toBe('oak');
    Mail::assertQueued(PlanNotice::class, 1);

    $ended = planCall('DELETE', planGrants(null, $grant), $server, '{"reason":"The pilot is over"}')->assertOk();
    expect($ended->json('message'))->toBe('The plan ended. The owner gets an email with the reason.')
        ->and($ended->json('data'))->toBe([
            'plan' => ['key' => 'acorn', 'name' => 'Acorn'],
            // What the community could do is kept for it
            'kept_plan' => ['key' => 'oak', 'name' => 'Oak', 'since' => '2027-03-10'],
            'exemption' => null,
            'grants' => [[...$row, 'ended_at' => '2027-03-10T12:00:00.000000Z', 'end_kind' => 'by_hand', 'end_reason' => 'The pilot is over', 'ended_by' => ['cuid' => $this->administrator->cuid, 'name' => 'Ada Lind']]],
        ])->and(planCall('GET', planGrants(), $server)->assertOk()->json('data'))->toBe($ended->json('data'));
    Mail::assertQueued(PlanNotice::class, 2);
})->with(['a session', 'a token for everything', 'a token for the instance']);

test('a token of an administrator needs the ability, as on each route', function () {
    $grant = app(GivesCommunityPlans::class)->giveFromTheServer($this->community, ['plan' => 'oak', 'reason' => 'Pilot']);
    $status = function (string $method, string $address, array $abilities): int {
        newBrowser();

        return planCall($method, $address, ['HTTP_AUTHORIZATION' => 'Bearer '.$this->administrator->createToken('T', $abilities)->plainTextToken], '{}')->status();
    };

    expect($status('GET', planGrants(), ['instance:read']))->toBe(200)
        ->and($status('GET', planGrants(), ['instance:write', 'communities:read']))->toBe(403)
        ->and($status('POST', planGrants(), ['instance:read', 'communities:write']))->toBe(403)
        ->and($status('DELETE', planGrants(null, $grant), ['instance:read', 'communities:write']))->toBe(403)
        // The input is refused, so the ability passed
        ->and($status('POST', planGrants(), ['instance:write']))->toBe(400)
        ->and($status('DELETE', planGrants(null, $grant), ['instance:write']))->toBe(400)
        ->and($grant->refresh()->ended_at)->toBeNull();
});

test('the refusals of a plan by hand are the ones of the command', function () {
    $this->actingAs($this->administrator);
    $post = fn (array $input, ?Community $to = null): TestResponse => $this->postJson(planGrants($to), $input);

    $post(['plan' => 'willow'])->assertStatus(400)->assertJsonPath('errors.plan.0', 'This instance has no such plan. It can be: birch, oak, forest, all ("all" is everything, as an exemption)')
        ->assertJsonPath('errors.reason.0', 'Write a reason. The owner of the community reads it');
    $post(['plan' => 'acorn', 'reason' => 'Why not'])->assertStatus(400)->assertJsonPath('errors.plan.0', 'Every community has the plan "acorn" already');
    $post(['plan' => 'oak', 'reason' => 'Why not', 'until' => '2027-03-09'])->assertStatus(400)->assertJsonPath('errors.until.0', 'The last day is today or later, in UTC');
    $post(['plan' => ['oak'], 'reason' => ['x']])->assertStatus(400);
    // An empty text is no way to say "no last day", also when only spaces are in it
    foreach (['', '  '] as $empty) {
        $post(['plan' => 'oak', 'reason' => 'Why not', 'until' => $empty])->assertStatus(400)->assertJsonPath('errors', ['until' => ['Write the last day as 2027-06-30']]);
        $post(['plan' => $empty, 'reason' => $empty])->assertStatus(400)->assertJsonPath('errors.reason.0', 'Write a reason. The owner of the community reads it');
    }
    $personal = communityWithMembers(KnowiiCommunityVisibility::Personal)['community'];
    $post(['plan' => 'oak', 'reason' => 'Why not'], $personal)->assertStatus(400)->assertJsonPath('errors.community.0', 'A personal community has no plan of its own');
    $this->getJson(planGrants($personal))->assertOk()->assertJsonPath('data', ['plan' => null, 'kept_plan' => null, 'exemption' => null, 'grants' => []]);
    $this->getJson(planGrants((new Community)->forceFill(['cuid' => 'nothing0nothing0nothing0'])))->assertNotFound();
    expect(DB::table('community_plan_grants')->count())->toBe(0);

    // A file without a plan that a community needs
    $grant = app(GivesCommunityPlans::class)->giveFromTheServer($this->community, ['plan' => 'oak', 'reason' => 'Pilot']);
    $all = config()->array('plans.plans');
    config()->set('plans.plans', array_values(array_filter($all, static fn (array $plan): bool => $plan['key'] !== 'oak')));
    expect($post(['plan' => 'birch', 'reason' => 'Why not'])->assertUnprocessable()->json('message'))->toStartWith('The plan "oak" is not there');
    $this->getJson(planGrants())->assertOk()->assertJsonPath('data.plan', ['key' => 'oak', 'name' => null])->assertJsonPath('data.grants.0.plan', ['key' => 'oak', 'name' => null]);
    config()->set('plans.plans', $all);

    $this->deleteJson(planGrants(null, $grant), [])->assertStatus(400)->assertJsonPath('errors.reason.0', 'Write a reason. The owner of the community reads it');
    // The plan of another community
    $other = communityWithMembers(KnowiiCommunityVisibility::Public)['community'];
    $this->deleteJson(planGrants($other, $grant), ['reason' => 'Over'])->assertNotFound();
    $this->deleteJson(planGrants(null, $grant), ['reason' => 'Over'])->assertOk();
    $this->deleteJson(planGrants(null, $grant), ['reason' => 'Over again'])->assertConflict()->assertJsonPath('message', 'This plan ended already.');
    expect($grant->refresh()->end_reason)->toBe('Over');
});

test('an administrator reads an exemption of the file, the newest act first, and says nobody where nobody is named', function () {
    // Another community has its own reasons, and a last day that is over is no reason any more
    $other = communityWithMembers(KnowiiCommunityVisibility::Public)['community'];
    plansConfigured([['community' => $other->cuid, 'reason' => 'A friend of before', 'until' => '2027-03-09'], ['community' => $this->community->cuid, 'reason' => 'Run by the operator', 'until' => '2027-12-31']]);
    CommunityPlan::settle($this->community);
    foreach (['birch' => 'One', 'oak' => 'Two'] as $plan => $reason) {
        app(GivesCommunityPlans::class)->giveFromTheServer($this->community, ['plan' => $plan, 'reason' => $reason]);
    }

    $data = $this->actingAs($this->administrator)->getJson(planGrants())->assertOk()->json('data');
    expect($data['plan'])->toBe(['key' => 'all', 'name' => null])
        ->and($data['exemption'])->toBe(['reason' => 'Run by the operator', 'until' => '2027-12-31'])
        ->and(array_column($data['grants'], 'reason'))->toBe(['Two', 'One'])
        ->and(array_column($data['grants'], 'given_by'))->toBe([null, null]);
    $this->getJson(planGrants($other))->assertOk()->assertJsonPath('data.exemption', null)->assertJsonPath('data.grants', []);
});

test('a plan without a last day has none, with null and without the field', function (array $until) {
    $this->actingAs($this->administrator)->postJson(planGrants(), ['plan' => 'oak', 'reason' => 'Pilot', ...$until])->assertCreated()->assertJsonPath('data.grants.0.ends_on', null);
})->with(['null' => [['until' => null]], 'left out' => [[]]]);

test('the answer says when the owner gets no email', function () {
    $this->c['owner']->forceFill(['email_verified_at' => null])->save();

    $answer = $this->actingAs($this->administrator)->postJson(planGrants(), ['plan' => 'all', 'reason' => 'A friend of the site'])->assertCreated();
    expect($answer->json('message'))->toBe('The plan was given. The owner gets no email: the address is not verified, or it refuses emails. Tell the owner yourself.')
        ->and($answer->json('data.plan.key'))->toBe('all');
});

// ---------------------------------------------------------------------------------------------------------------------
// The page of the tokens
// ---------------------------------------------------------------------------------------------------------------------

/**
 * @return array{availablePermissions: list<string>, defaultPermissions: list<string>, offPermissions: list<string>}
 */
function planTokenPage(User $user): array
{
    newBrowser();
    $props = test()->withoutVite()->actingAs($user->fresh())->get(route('api-tokens.index'))->assertOk()->inertiaProps();

    return array_map(static fn (array $list): array => array_values(preg_grep('/^instance:/', $list)), array_intersect_key($props, ['availablePermissions' => 1, 'defaultPermissions' => 1, 'offPermissions' => 1]));
}

test('the two abilities are offered to an administrator of an instance with plans, and to nobody else', function () {
    $both = ['instance:read', 'instance:write'];
    $make = function (User $user) use ($both): array {
        newBrowser();
        $this->actingAs($user->fresh())->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post('/user/api-tokens', ['name' => 'New', 'permissions' => ['user:read', ...$both]])->assertSessionHasNoErrors();

        return $user->tokens()->where('name', 'New')->latest('id')->firstOrFail()->abilities;
    };
    $change = function (User $user, array $permissions): array {
        $token = $user->tokens()->where('name', 'New')->latest('id')->firstOrFail();
        newBrowser();
        $this->actingAs($user->fresh())->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->put('/user/api-tokens/'.$token->id, ['permissions' => $permissions])->assertSessionHasNoErrors();

        return $token->refresh()->abilities;
    };

    expect(planTokenPage($this->administrator))->toBe(['availablePermissions' => $both, 'defaultPermissions' => [], 'offPermissions' => []])
        ->and($make($this->administrator))->toBe(['user:read', ...$both]);

    $owner = $this->c['owner'];
    expect(planTokenPage($owner))->toBe(['availablePermissions' => [], 'defaultPermissions' => [], 'offPermissions' => []])
        ->and($make($owner))->toBe(['user:read'])
        ->and($change($owner, ['posts:read', ...$both]))->toBe(['posts:read']);

    // A token of a person who is no administrator any more: they see the ability, keep it or take it away, and get no second one
    config()->set('communities.reserved_names_owners', []);
    expect(planTokenPage($this->administrator))->toBe(['availablePermissions' => [], 'defaultPermissions' => [], 'offPermissions' => $both])
        ->and($change($this->administrator, ['instance:read']))->toBe(['instance:read'])
        ->and(planTokenPage($this->administrator)['offPermissions'])->toBe(['instance:read'])
        ->and($change($this->administrator, $both))->toBe(['instance:read'])
        ->and($change($this->administrator, ['user:read']))->toBe(['user:read'])
        ->and(planTokenPage($this->administrator)['offPermissions'])->toBe([]);
});
