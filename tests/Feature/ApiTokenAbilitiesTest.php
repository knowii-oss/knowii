<?php

use App\ApiRoutes;
use App\Contracts\Comments\CreatesComments;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Cohort;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\Sanctum;

// The web routes that need no token ability (#1478): their proof is a signature, never a session
const MW_PUBLIC_WEB_ROUTES = [
    'oidc.entitlements.webhook',
    'mail.webhook',
    'rooms.webhook',
    'mail.stop.show',
    'mail.stop.store',
    'mail.stop.undo',
];

beforeEach(function () {
    $this->c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->resources = Space::factory()->create([
        'community_id' => $this->c['community']->id,
        'space_group_id' => $group->id,
        'type' => KnowiiSpaceType::Resources,
    ]);
});

test('every authenticated API route names its token abilities (#689, ADR 0022)', function () {
    $missing = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        $middleware = $route->gatherMiddleware();
        // The routes that visitors may call keep their abilities too (#1387)
        if (! str_starts_with($route->uri(), 'api/v1/') || (! in_array('auth:sanctum', $middleware, true) && ! in_array('auth.optional', $middleware, true))) {
            continue;
        }
        $hasAbility = collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'ability:'));
        if (! $hasAbility) {
            $missing[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($missing)->toBe([]);
});

test('a read-only token reads but never writes (#689)', function () {
    Sanctum::actingAs($this->c['member'], ['communities:read', 'posts:read', 'resources:read']);
    $community = $this->c['community'];

    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]))->assertOk();
    $this->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]), ['name' => 'Taken over'])
        ->assertForbidden();
    $this->postJson(ApiRoutes::path(ApiRoutes::COMMUNITIES), ['name' => 'Another one', 'visibility' => 'private'])->assertForbidden();
});

test('a token of the browser extension only adds resources (#689, ADR 0018)', function () {
    Sanctum::actingAs($this->c['owner'], ['resources:create']);
    $params = [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->resources->cuid];

    // Passes the ability check: the action then validates the input (no URL here)
    $this->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_RESOURCES, $params), [])->assertStatus(400);

    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_RESOURCES, $params))->assertForbidden();
    $this->getJson(ApiRoutes::path(ApiRoutes::USER))->assertForbidden();
});

test('a read-only token reads the lock screen of a space and does not replace it (#1421, ADR 0082)', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_LOCKED_SPACE => $this->resources->cuid]);

    Sanctum::actingAs($this->c['owner'], ['communities:read']);
    $this->getJson($path)->assertOk();
    $this->putJson($path, ['show_locked' => false, 'title' => 'A draft'])->assertForbidden();

    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson($path, ['show_locked' => false, 'title' => 'A draft'])->assertOk();
});

test('a token reads the lesson comments with pages:read, changes them with pages:write, and gets their number with pages:read only (#1440, ADR 0097)', function () {
    $community = $this->c['community'];
    $course = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $question = lessonComment($this->c['member'], Page::factory()->inSpace($course)->create(['author_id' => $this->c['admin']->id]));
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_LESSON_COMMENTS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);
    $settled = ApiRoutes::path(ApiRoutes::COMMUNITY_LESSON_COMMENT_SETTLED, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_COMMENT => $question->cuid]);
    $one = ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);

    Sanctum::actingAs($this->c['owner'], ['communities:read', 'pages:read']);
    $this->getJson($list)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($one)->assertOk()->assertJsonPath('data.lesson_comments_waiting', 1);
    $this->putJson($settled)->assertForbidden();
    $this->deleteJson($settled)->assertForbidden();

    Sanctum::actingAs($this->c['owner'], ['communities:read', 'posts:read', 'pages:write']);
    $this->getJson($list)->assertForbidden();
    $this->getJson($one)->assertOk()->assertJsonMissingPath('data.lesson_comments_waiting');
    $this->putJson($settled)->assertOk();
    $this->deleteJson($settled)->assertOk();
});

test('the "Getting started" card needs user:read to read it and user:write to change it (#1398, ADR 0083)', function () {
    $member = $this->c['member'];
    DB::table('community_members')->where('user_id', $member->id)->update(['getting_started' => 'open']);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_GETTING_STARTED, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);
    $list = ApiRoutes::path(ApiRoutes::USER_GETTING_STARTED);

    Sanctum::actingAs($member, ['communities:read', 'communities:write', 'user:write']);
    $this->getJson($path)->assertForbidden();
    $this->getJson($list)->assertForbidden();

    Sanctum::actingAs($member, ['communities:read', 'communities:write', 'user:read']);
    $this->getJson($path)->assertOk();
    $this->getJson($list)->assertOk()->assertJsonCount(1, 'data');
    $this->patchJson($path, ['state' => 'hidden'])->assertForbidden();

    Sanctum::actingAs($member, ['user:write']);
    $this->patchJson($path, ['state' => 'hidden'])->assertOk();
});

test('a read-only token reads the setting of new members; a change of its groups also needs groups:write (#1398, ADR 0083)', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_ONBOARDING, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);
    $group = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Free tier']);

    Sanctum::actingAs($this->c['owner'], ['communities:read']);
    $this->getJson($path)->assertOk();
    $this->putJson($path, ['access_groups' => [], 'landing_space' => $this->resources->cuid])->assertForbidden();

    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson($path, ['access_groups' => [], 'landing_space' => $this->resources->cuid])->assertOk();
    $this->putJson($path, ['access_groups' => [$group->cuid], 'landing_space' => null])->assertForbidden();

    Sanctum::actingAs($this->c['owner'], ['communities:write', 'groups:write']);
    $this->putJson($path, ['access_groups' => [$group->cuid], 'landing_space' => null])->assertOk();
});

test('a token reads the programs with programs:read and writes them with programs:write; only the first one is in the default set (#1861, ADR 0085)', function () {
    $community = $this->c['community'];
    $program = Program::factory()->published()->create(['community_id' => $community->id]);
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);
    $one = $list.'/'.$program->cuid;
    $writes = [['POST', $list, ['title' => 'Notes that work']], ['PATCH', $one, ['title' => 'Notes that stay']], ['PUT', $one.'/path', ['stages' => []]], ['POST', $one.'/publish', []], ['POST', $one.'/unpublish', []], ['POST', $one.'/archive', []], ['POST', $list.'/reorder', ['programs' => []]],
        ['GET', str_replace('/programs', '/program-targets', $list), []], ['GET', str_replace('/programs', '/program-targets/at', $list), []], ['GET', str_replace('/programs', '/program-targets/course/tz4a98xxat96iws9zmbrgj3a', $list), []], ['DELETE', $one, []]];

    Sanctum::actingAs($this->c['owner'], ['programs:read', 'pages:write', 'communities:write']);
    $this->getJson($list)->assertOk();
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_PROGRAMS))->assertOk();
    $this->getJson($one)->assertOk();
    foreach ($writes as [$method, $url, $body]) {
        $this->json($method, $url, $body)->assertForbidden();
    }

    Sanctum::actingAs($this->c['owner'], ['programs:write', 'communities:read', 'pages:read']);
    $this->getJson($list)->assertForbidden();
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_PROGRAMS))->assertForbidden();
    $this->getJson($one)->assertForbidden();
    foreach ($writes as [$method, $url, $body]) {
        expect($this->json($method, $url, $body)->status())->not->toBe(403, $method.' '.$url);
    }

    // The picker needs the ability to write programs, and gives a kind with the ability to read it only (ProgramTargetsTest). A
    // course has lessons only, so it needs the one of the pages too
    foreach ([['programs:write'], ['pages:read', 'programs:read'], ['programs:write', 'pages:read']] as $abilities) {
        Sanctum::actingAs($this->c['owner'], $abilities);
        foreach (['', '/at?space=no-such-space', '/course/tz4a98xxat96iws9zmbrgj3a'] as $rest) {
            $needed = ['programs:write', ...(str_starts_with($rest, '/course') ? ['pages:read'] : [])];
            expect($this->getJson(str_replace('/programs', '/program-targets', $list).$rest)->status() === 403)->toBe(array_diff($needed, $abilities) !== []);
        }
        // A program from a course (#1865) reads its lessons too
        expect($this->postJson($list.'/from-course/tz4a98xxat96iws9zmbrgj3a')->status())->toBe(array_diff(['programs:write', 'pages:read'], $abilities) === [] ? 404 : 403);
    }

    // The check names the groups of the door (#1867)
    foreach ([['programs:read', 'groups:read'], ['programs:write'], ['groups:read'], ['programs:write', 'groups:read']] as $abilities) {
        Sanctum::actingAs($this->c['owner'], $abilities);
        expect($this->getJson($list.'/tz4a98xxat96iws9zmbrgj3a/check')->status())->toBe(array_diff(['programs:write', 'groups:read'], $abilities) === [] ? 404 : 403);
    }

    expect(Jetstream::$defaultPermissions)->toContain('programs:read')->not->toContain('programs:write')
        ->and(Jetstream::$permissions)->toContain('programs:read', 'programs:write');
});

test('a token reads the cohorts of a program with programs:read and writes them with programs:write (#2062)', function () {
    $cohort = Cohort::factory()->create(['community_id' => $this->c['community']->id]);
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_COHORTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_PROGRAM => $cohort->program->cuid]);
    $one = $list.'/'.$cohort->cuid;
    // A yes lets the hosts read what the person does, so a token that only reads does not say it (#2063)
    $routes = ['programs:read' => [['GET', $list], ['GET', $one], ['GET', $one.'/people'], ['GET', '/api/v1/user/cohorts']],
        'programs:write' => [['POST', $list], ['PATCH', $one], ['PUT', $one.'/hosts'], ['POST', $one.'/open'], ['POST', $one.'/close'], ['POST', $one.'/entry'], ['DELETE', $one.'/entry'], ['POST', $one.'/place/decline'],
            ['POST', $one.'/places'], ['DELETE', $one.'/places/nobody'], ['DELETE', $one.'/people/nobody'],
            // They read and change what a group opens too (#2064)
            ['GET', $list.'/check'], ['GET', $one.'/check'], ['POST', $one.'/open-spaces'], ['DELETE', $one]]];
    foreach ([['groups:write', 'GET', $list.'/check'], ['groups:write', 'GET', $one.'/check'], ['groups:read', 'POST', $one.'/open-spaces']] as [$other, $method, $url]) {
        Sanctum::actingAs($this->c['owner'], ['programs:write', 'programs:read', $other]);
        expect($this->json($method, $url)->status())->toBe(403, "{$other}: {$method} {$url}");
    }

    foreach (['programs:read', 'programs:write'] as $has) {
        Sanctum::actingAs($this->c['owner'], [$has, 'communities:read', 'groups:read', 'groups:write']);
        foreach ($routes as $needed => $calls) {
            foreach ($calls as [$method, $url]) {
                expect($this->json($method, $url)->status() === 403)->toBe($needed !== $has, "{$has}: {$method} {$url}");
            }
        }
    }
});

test('a token starts a program, marks its steps and its results with programs:read: the progress is of the person of the token (#1864)', function () {
    $program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
    $stage = ProgramStage::factory()->ofProgram($program)->create(['result' => 'Ten notes']);
    $step = ProgramStep::factory()->inStage($stage)->create();
    $one = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]).'/'.$program->cuid;
    $routes = [
        ['PUT', '/enrolment', []], ['PUT', '/steps/'.$step->cuid.'/mark', []], ['DELETE', '/steps/'.$step->cuid.'/mark', []],
        ['PUT', '/stages/'.$stage->cuid.'/marks', []], ['DELETE', '/stages/'.$stage->cuid.'/marks', ['steps' => [$step->cuid]]],
        ['PUT', '/stages/'.$stage->cuid.'/result', []], ['DELETE', '/stages/'.$stage->cuid.'/result', []], ['DELETE', '/enrolment', []],
    ];

    foreach ([[['programs:write', 'pages:read', 'user:write'], false], [['programs:read'], true]] as [$abilities, $isAllowed]) {
        Sanctum::actingAs($this->c['member'], $abilities);
        foreach ($routes as [$method, $path, $body]) {
            expect($this->json($method, $one.$path, $body)->status() < 300)->toBe($isAllowed, $method.' '.$path);
        }
    }
});

test('a token without user:write cannot change the avatar (#689)', function () {
    Sanctum::actingAs($this->c['member'], ['user:read']);

    $this->getJson(ApiRoutes::path(ApiRoutes::USER))->assertOk();
    $this->deleteJson(ApiRoutes::path(ApiRoutes::USER_AVATAR))->assertForbidden();
});

test('a token with every ability works like the session (#689)', function () {
    Sanctum::actingAs($this->c['owner'], ['*']);

    $this->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]), ['description' => 'By token'])
        ->assertOk();
});

test('the session of the web app is not limited by abilities (#689)', function () {
    $this->actingAs($this->c['owner'])
        ->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]), ['description' => 'By session'])
        ->assertOk();
});

test('the API routes that a visitor may call are these, all of them GET, limited per address (#1387, ADR 0044)', function () {
    $public = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        $middleware = $route->gatherMiddleware();
        if (str_starts_with($route->uri(), 'api/v1/') && in_array('auth.optional', $middleware, true)) {
            expect($route->methods())->toBe(['GET', 'HEAD'])
                ->and($middleware)->toContain('throttle:public-reads')
                ->and($middleware)->not->toContain('auth:sanctum');
            $public[] = $route->uri();
        }
    }

    expect($public)->toEqualCanonicalizing([
        // The public page of a community (#1485)
        'api/v1/communities/{community}',
        'api/v1/communities/{community}/space-groups',
        'api/v1/communities/{community}/newest-posts',
        'api/v1/communities/{community}/spaces/{space}',
        'api/v1/communities/{community}/spaces/{space}/posts',
        'api/v1/communities/{community}/spaces/{space}/posts/{post}',
        'api/v1/communities/{community}/spaces/{space}/posts/{post}/comments',
        'api/v1/communities/{community}/spaces/{space}/pages',
        'api/v1/communities/{community}/spaces/{space}/pages/{page}',
        // The comments of a lesson or a page (#1440)
        'api/v1/communities/{community}/spaces/{space}/pages/{page}/comments',
        'api/v1/communities/{community}/spaces/{space}/materials',
        'api/v1/communities/{community}/spaces/{space}/resources',
        'api/v1/communities/{community}/spaces/{space}/resources/{resource}',
        'api/v1/communities/{community}/spaces/{space}/resources/{resource}/comments',
        // Events (#1513, ADR 0053)
        'api/v1/communities/{community}/events',
        'api/v1/communities/{community}/spaces/{space}/events',
        'api/v1/communities/{community}/spaces/{space}/events/{event}',
        // The comments of an event (#1516)
        'api/v1/communities/{community}/spaces/{space}/events/{event}/comments',
    ]);
});

test('the web routes that need no token ability are these (#1478, design 6.14 point 10)', function () {
    // A web route outside the API that has no sign-in, and whose proof is not a session: a signed address, or a call that
    // is not a GET and has no CSRF check (a webhook)
    $found = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        if (str_starts_with($route->uri(), 'api/') || $route->isFallback) {
            continue;
        }
        $declared = $route->gatherMiddleware();
        $signedIn = collect($declared)->contains(fn ($m) => is_string($m) && (in_array($m, ['auth', 'auth:sanctum', 'auth.optional', 'guest', 'verified'], true) || str_starts_with($m, 'auth:')));
        if ($signedIn) {
            continue;
        }
        $middleware = app('router')->gatherRouteMiddleware($route);
        $signed = in_array('signed', $declared, true);
        $isGet = in_array('GET', $route->methods(), true);
        if ($signed || (! $isGet && ! in_array(PreventRequestForgery::class, $middleware, true))) {
            $found[(string) $route->getName()] = [$route, $declared, $middleware];
        }
    }

    expect(array_keys($found))->toEqualCanonicalizing(MW_PUBLIC_WEB_ROUTES);

    foreach ($found as $name => [$route, $declared, $middleware]) {
        expect(collect($declared)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue("{$name} has no limiter")
            ->and(collect($declared)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'ability:')))->toBeFalse("{$name} names an ability");
        if (! in_array('GET', $route->methods(), true)) {
            expect($route->methods())->toBe(['POST'])
                ->and($middleware)->not->toContain(PreventRequestForgery::class);
        }
        if (str_starts_with($name, 'mail.stop.')) {
            expect($declared)->toContain('signed');
        }
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// The abilities come before the item of the route
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Items of the routes with a scoped binding and an ability that the member cannot see: an event of a "groups" space
 * without the access group, a draft of another host, and a comment of that event. Each case has its address and the
 * address of an identifier that does not exist
 *
 * @return array<string, array{method: string, item: string, missing: string, body: array<string, string>}>
 */
function tabHiddenItems(): array
{
    $test = test();
    $c = $test->c;
    $group = SpaceGroup::factory()->create(['community_id' => $c['community']->id]);
    $groups = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $groups->accessGroups()->attach(AccessGroup::query()->create(['community_id' => $c['community']->id, 'name' => 'Buyers']));
    $public = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public]);
    $forBuyers = EventModel::factory()->inSpace($groups)->hostedBy($c['owner'])->create(['title' => 'For the buyers']);
    $draft = EventModel::factory()->inSpace($public)->hostedBy($c['moderator'])->draft()->create(['title' => 'A draft']);
    $comment = app(CreatesComments::class)->create($c['owner'], $forBuyers, ['body' => 'For the buyers only']);
    $message = ChatMessage::factory()->inSessionOf($forBuyers)->create(['author_id' => $c['owner']->id]);
    // A moderation case about a post of the admin: the member has no queue (#1394)
    $members = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($members)->create(['author_id' => $c['admin']->id]))->create();
    $ofCase = static fn (string $cuid): string => ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, [
        ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $cuid,
    ]);
    $event = static fn (Space $space, string $cuid): string => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [
        ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid, ApiRoutes::PARAM_SPACE => $space->cuid, ApiRoutes::PARAM_EVENT => $cuid,
    ]);
    $ofComment = static fn (string $route, string $cuid): string => ApiRoutes::path($route, [
        ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid, ApiRoutes::PARAM_SPACE => $groups->cuid, ApiRoutes::PARAM_EVENT => $forBuyers->cuid, ApiRoutes::PARAM_COMMENT => $cuid,
    ]);

    return [
        'an event of a groups space' => ['method' => 'GET', 'item' => $event($groups, $forBuyers->cuid), 'missing' => $event($groups, 'nothing-here'), 'body' => []],
        'a draft of another host' => ['method' => 'GET', 'item' => $event($public, $draft->cuid), 'missing' => $event($public, 'nothing-here'), 'body' => []],
        'the reactions of a comment of an event' => ['method' => 'GET', 'item' => $ofComment(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT_REACTIONS, $comment->cuid), 'missing' => $ofComment(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT_REACTIONS, 'nothing-here'), 'body' => []],
        'the change of a comment of an event' => ['method' => 'PATCH', 'item' => $ofComment(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT, $comment->cuid), 'missing' => $ofComment(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT, 'nothing-here'), 'body' => ['body' => 'Changed']],
        'a message of the chat of an event' => ['method' => 'GET', 'item' => $event($groups, $forBuyers->cuid).'/messages/'.$message->cuid, 'missing' => $event($groups, $forBuyers->cuid).'/messages/nothing-here', 'body' => []],
        'a moderation case' => ['method' => 'GET', 'item' => $ofCase($case->cuid), 'missing' => $ofCase('nothing-here'), 'body' => []],
        'the decision on a moderation case' => ['method' => 'POST', 'item' => $ofCase($case->cuid).'/decision', 'missing' => $ofCase('nothing-here').'/decision', 'body' => ['content_action' => 'kept']],
    ];
}

/**
 * One request of the member with a new personal access token that has these abilities
 *
 * @param  list<string>  $abilities
 * @param  array<string, string>  $body
 */
function tabWithToken(array $abilities, string $method, string $url, array $body): TestResponse
{
    $test = test();
    $token = $test->c['member']->createToken('script', $abilities)->plainTextToken;
    app('auth')->forgetGuards();

    return $test->withToken($token)->json($method, $url, $body);
}

test('a token without the ability gets the same answer for an item that its owner cannot see and for an identifier that does not exist (ADR 0022)', function () {
    foreach (tabHiddenItems() as $name => $case) {
        $ofItem = tabWithToken(['posts:read'], $case['method'], $case['item'], $case['body']);
        $ofMissing = tabWithToken(['posts:read'], $case['method'], $case['missing'], $case['body']);

        expect($ofItem->getStatusCode())->toBe(403, $name)
            ->and($ofMissing->getStatusCode())->toBe(403, $name)
            ->and($ofItem->getContent())->toBe($ofMissing->getContent(), $name);
    }
});

test('a token with the ability keeps one answer for an item that its owner cannot see and for an identifier that does not exist (ADR 0022)', function () {
    foreach (tabHiddenItems() as $name => $case) {
        $ofItem = tabWithToken(['events:read', 'events:write'], $case['method'], $case['item'], $case['body']);
        $ofMissing = tabWithToken(['events:read', 'events:write'], $case['method'], $case['missing'], $case['body']);
        // The refusal of a groups space that the member cannot read (ADR 0011 point 10), else the 404 of a draft
        $status = $name === 'a draft of another host' ? 404 : 403;

        expect($ofItem->getStatusCode())->toBe($status, $name)
            ->and($ofMissing->getStatusCode())->toBe($status, $name)
            ->and($ofItem->getContent())->toBe($ofMissing->getContent(), $name);
    }
});

test('a moderation case that the person may not read: one answer with a token without moderation:read, one with it, and one with a session, as for a cuid that does not exist (#1394)', function () {
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($space)->create(['author_id' => $this->c['admin']->id]))->create();
    $path = fn (string $cuid): string => ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $cuid]);

    foreach ([[['posts:read', 'reports:read'], 403], [['moderation:read'], 404]] as [$abilities, $status]) {
        $ofCase = tabWithToken($abilities, 'GET', $path($case->cuid), []);
        $ofMissing = tabWithToken($abilities, 'GET', $path('nothing-here'), []);

        expect($ofCase->getStatusCode())->toBe($status)
            ->and($ofMissing->getStatusCode())->toBe($status)
            ->and($ofCase->getContent())->toBe($ofMissing->getContent());
    }

    // The decision: moderation:write, then the same answer for the case and for a missing cuid
    foreach ([[['moderation:read', 'communities:write'], 403], [['moderation:write'], 404]] as [$abilities, $status]) {
        $ofCase = tabWithToken($abilities, 'POST', $path($case->cuid).'/decision', ['content_action' => 'kept']);
        $ofMissing = tabWithToken($abilities, 'POST', $path('nothing-here').'/decision', ['content_action' => 'kept']);

        expect($ofCase->getStatusCode())->toBe($status)
            ->and($ofMissing->getStatusCode())->toBe($status)
            ->and($ofCase->getContent())->toBe($ofMissing->getContent());
    }
    expect($case->fresh()?->isOpen())->toBeTrue();

    // With a session: a moderator below the author, a member and an outsider get one answer for the case and for a missing cuid
    foreach (['moderator', 'member', 'outsider'] as $name) {
        app('auth')->forgetGuards();
        $ofCase = $this->actingAs($this->c[$name])->getJson($path($case->cuid));
        $ofMissing = $this->actingAs($this->c[$name])->getJson($path('nothing-here'));
        expect($ofCase->getStatusCode())->toBe($ofMissing->getStatusCode(), $name)
            ->and($ofCase->getContent())->toBe($ofMissing->getContent(), $name);
    }

    // The queue of a community needs the ability too, and the person needs "delete content"
    expect(tabWithToken(['posts:read'], 'GET', ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASES, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]), [])->getStatusCode())->toBe(403)
        ->and(tabWithToken(['moderation:read'], 'GET', ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASES, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]), [])->getStatusCode())->toBe(403);
});

test('an account whose address is not verified gets the same answer with a session for an item that it cannot see and for an identifier that does not exist', function () {
    $cases = tabHiddenItems();
    $this->c['member']->forceFill(['email_verified_at' => null])->save();

    foreach ($cases as $name => $case) {
        $answers = [];
        foreach (['item', 'missing'] as $which) {
            app('auth')->forgetGuards();
            $answers[$which] = $this->actingAs($this->c['member']->fresh() ?? $this->c['member'])->json($case['method'], $case[$which], $case['body']);
        }

        expect($answers['item']->getStatusCode())->toBe($answers['missing']->getStatusCode(), $name)
            ->and($answers['item']->getStatusCode())->toBe(403, $name)
            ->and($answers['item']->getContent())->toBe($answers['missing']->getContent(), $name);
    }
});
