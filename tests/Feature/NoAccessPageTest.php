<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\CommunityResource;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The page without access (#1561): a signed-in person who is not a member opens a page of a community that is for its
 * members. The answer stays a 403, with the page `Communities/NoAccess`. It names the community (its public shape) only
 * when this person may see the public page of the community; else the props hold nothing of it. It never names the
 * space, the post, the page, the resource or an author. A visitor, a member and a request that expects JSON keep the
 * answer of before, and a page that does not exist still answers 404.
 */

const NO_ACCESS_COMPONENT = 'Communities/NoAccess';
const NO_ACCESS_COMMUNITY_NAME = 'Orchard Of Quiet Readers';

/**
 * What a person who is not a member may never read on the page without access
 */
const NO_ACCESS_SECRETS = [
    'SECRET-SPACE-NAME', 'SECRET-POST-TITLE', 'SECRET-PAGES-SPACE', 'SECRET-PAGE-TITLE', 'SECRET-RESOURCES-SPACE',
    'SECRET-RESOURCE-NAME', 'SECRET-PUBLIC-CHAT', 'SECRET-AUTHOR-NAME',
];

/**
 * A community of one of three kinds: "open" and "invitation" (both with a public discussion space, so a public page), and
 * "none" (no public page: only a public chat space). Each has a members-only discussion space with a post, a members-only
 * pages space with a page, and a members-only resources space with a resource.
 */
function noAccessCommunity(string $kind): void
{
    $test = test();
    $test->c = communityWithMembers();
    $community = $test->c['community'];
    $community->forceFill([
        'name' => NO_ACCESS_COMMUNITY_NAME,
        'join_policy' => $kind === 'open' ? KnowiiCommunityJoinPolicy::Open : KnowiiCommunityJoinPolicy::Invitation,
    ])->save();
    $author = $test->c['member'];
    $author->forceFill(['name' => 'SECRET-AUTHOR-NAME'])->save();

    $group = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Main']);
    $make = fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility, string $name) => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => $visibility, 'name' => $name]);

    $test->space = $make(KnowiiSpaceType::Discussion, KnowiiSpaceVisibility::Members, 'SECRET-SPACE-NAME');
    $test->post = Post::factory()->inSpace($test->space)->create(['author_id' => $author->id, 'title' => 'SECRET-POST-TITLE']);
    $test->pagesSpace = $make(KnowiiSpaceType::Pages, KnowiiSpaceVisibility::Members, 'SECRET-PAGES-SPACE');
    $test->page = Page::factory()->inSpace($test->pagesSpace)->create(['author_id' => $author->id, 'title' => 'SECRET-PAGE-TITLE', 'position' => 0]);
    $test->resourcesSpace = $make(KnowiiSpaceType::Resources, KnowiiSpaceVisibility::Members, 'SECRET-RESOURCES-SPACE');
    $test->resource = CommunityResource::factory()->create(['space_id' => $test->resourcesSpace->id, 'name' => 'SECRET-RESOURCE-NAME', 'curator_id' => $author->profile->id]);

    if ($kind === 'none') {
        $make(KnowiiSpaceType::Chat, KnowiiSpaceVisibility::Public, 'SECRET-PUBLIC-CHAT');
    } else {
        $make(KnowiiSpaceType::Discussion, KnowiiSpaceVisibility::Public, 'Open talk');
    }
}

/**
 * The pages of a community that answer 403 to a signed-in person who is not a member, with the kind of the page
 *
 * @return array<string, array{url: string, kind: string}>
 */
function noAccessPages(): array
{
    $test = test();
    $community = $test->c['community']->slug;

    return [
        'space' => ['url' => route('spaces.show', ['communitySlug' => $community, 'spaceSlug' => $test->space->slug]), 'kind' => 'space'],
        'post' => ['url' => route('posts.show', ['communitySlug' => $community, 'spaceSlug' => $test->space->slug, 'postSlug' => $test->post->slug]), 'kind' => 'space'],
        'page' => ['url' => route('pages.show', ['communitySlug' => $community, 'spaceSlug' => $test->pagesSpace->slug, 'pageSlug' => $test->page->slug]), 'kind' => 'space'],
        'resource' => ['url' => route('resources.show', ['communitySlug' => $community, 'spaceSlug' => $test->resourcesSpace->slug, 'resourceSlug' => $test->resource->slug]), 'kind' => 'space'],
        'about' => ['url' => route('communities.about', ['communitySlug' => $community]), 'kind' => 'community'],
        'member' => ['url' => route('members.show', ['communitySlug' => $community, 'username' => $test->c['member']->username]), 'kind' => 'community'],
    ];
}

/**
 * The page of a community: the same pages, and the community home (which has a public page in an "open" and an
 * "invitation" community, so it answers 403 only in a community without one)
 *
 * @return array<string, array{url: string, kind: string}>
 */
function noAccessPagesWithHome(): array
{
    return [...noAccessPages(), 'home' => ['url' => route('communities.show', ['communitySlug' => test()->c['community']->slug]), 'kind' => 'community']];
}

/**
 * No name of a space, a post, a page, a resource or an author in the response
 */
function noAccessAssertNoSecret(TestResponse $response): void
{
    $content = (string) $response->getContent();
    foreach (NO_ACCESS_SECRETS as $secret) {
        expect($content)->not->toContain($secret);
    }
}

/**
 * The props of the page, without the shared props of every page
 *
 * @param  array<string, mixed>  $props
 * @return array<string, mixed>
 */
function noAccessPageProps(array $props): array
{
    return array_diff_key($props, array_flip(['auth', 'userProfile', 'jetstream', 'errors', 'errorBags', 'ziggy', 'newsletter', 'instance', 'legalPages', 'features', 'oidc', 'catchUp', 'communityCount', 'hasPrograms', 'statistics']));
}

dataset('no access communities with a public page', ['open', 'invitation']);

test('an outsider of a community with a public page gets 403, the page without access, the public shape of the community and its join policy', function (string $kind) {
    noAccessCommunity($kind);
    $community = $this->c['community'];

    foreach (noAccessPages() as $name => $page) {
        $response = $this->actingAs($this->c['outsider'])->get($page['url']);

        $response->assertForbidden()->assertInertia(fn ($inertia) => $inertia->component(NO_ACCESS_COMPONENT));
        $props = $response->viewData('page')['props'];
        expect(noAccessPageProps($props))->toBe([
            'kind' => $page['kind'],
            'community' => [
                'cuid' => $community->cuid,
                'name' => NO_ACCESS_COMMUNITY_NAME,
                'slug' => $community->slug,
                'description' => $community->description ?? '',
                'visibility' => $community->visibility->value,
                'join_policy' => $kind,
                'is_member' => false,
            ],
        ], "the props of the page {$name}");
        noAccessAssertNoSecret($response);
    }
})->with('no access communities with a public page');

test('an outsider of a community without a public page gets 403, the page without access, and nothing of the community', function () {
    noAccessCommunity('none');
    $community = $this->c['community'];

    foreach (noAccessPagesWithHome() as $name => $page) {
        $response = $this->actingAs($this->c['outsider'])->get($page['url']);

        $response->assertForbidden()->assertInertia(fn ($inertia) => $inertia->component(NO_ACCESS_COMPONENT));
        $props = $response->viewData('page')['props'];
        // The props of the page: the kind, and no community at all (no name, no slug, no cuid, no picture)
        expect(noAccessPageProps($props))->toBe(['kind' => $page['kind'], 'community' => null], "the props of the page {$name}");

        // The whole props, the shared ones too: the address of the request (ziggy.location) holds the slug, as the address
        // bar of the browser does
        $scanned = $props;
        unset($scanned['ziggy']['location']);
        $json = (string) json_encode($scanned);
        foreach ([$community->cuid, $community->slug, NO_ACCESS_COMMUNITY_NAME] as $secret) {
            expect(str_contains($json, $secret))->toBeFalse("the page {$name} holds {$secret}");
        }
        expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMMUNITY_NAME);
        noAccessAssertNoSecret($response);
    }
});

test('a member still reads each page', function (string $kind) {
    noAccessCommunity($kind);

    foreach (noAccessPages() as $page) {
        $this->actingAs($this->c['member'])->get($page['url'])->assertOk();
    }
    $this->actingAs($this->c['member'])->get(route('communities.show', ['communitySlug' => $this->c['community']->slug]))
        ->assertOk()->assertInertia(fn ($inertia) => $inertia->component('Communities/Show'));
})->with(['open', 'invitation', 'none']);

test('a visitor keeps the answer of before: the sign-in page', function (string $kind) {
    noAccessCommunity($kind);

    foreach (noAccessPagesWithHome() as $name => $page) {
        if ($name === 'home' && $kind !== 'none') {
            continue;
        }
        app('auth')->forgetGuards();
        $response = $this->get($page['url']);

        $response->assertRedirect(route('login'));
        noAccessAssertNoSecret($response);
    }
})->with(['open', 'invitation', 'none']);

test('an outsider of a community with a public page still gets the public page of the community home', function () {
    noAccessCommunity('open');

    $this->actingAs($this->c['outsider'])->get(route('communities.show', ['communitySlug' => $this->c['community']->slug]))
        ->assertOk()->assertInertia(fn ($inertia) => $inertia->component('Communities/Public'));
});

test('a space or an item that does not exist answers as one that the person cannot read, and a community that does not exist answers 404', function (string $kind) {
    noAccessCommunity($kind);
    $community = $this->c['community']->slug;
    $hidden = $this->actingAs($this->c['outsider'])->get(noAccessPages()['space']['url']);
    $hidden->assertForbidden();
    $hiddenPage = $hidden->inertiaPage();
    unset($hiddenPage['url'], $hiddenPage['props']['ziggy']['location']);

    // Under the community: the same page without access as for a space that exists
    foreach ([
        route('spaces.show', ['communitySlug' => $community, 'spaceSlug' => 'no-such-space']),
        route('posts.show', ['communitySlug' => $community, 'spaceSlug' => 'no-such-space', 'postSlug' => 'no-such-post']),
        route('posts.show', ['communitySlug' => $community, 'spaceSlug' => $this->space->slug, 'postSlug' => 'no-such-post']),
        route('pages.show', ['communitySlug' => $community, 'spaceSlug' => 'no-such-space', 'pageSlug' => 'no-such-page']),
        route('resources.show', ['communitySlug' => $community, 'spaceSlug' => 'no-such-space', 'resourceSlug' => 'no-such-resource']),
    ] as $url) {
        $response = $this->actingAs($this->c['outsider'])->get($url);

        $response->assertForbidden();
        $page = $response->inertiaPage();
        unset($page['url'], $page['props']['ziggy']['location']);
        expect($page)->toBe($hiddenPage, $url);
    }

    // A community that does not exist: 404, never the page without access
    foreach ([
        route('spaces.show', ['communitySlug' => 'no-such-community', 'spaceSlug' => $this->space->slug]),
        route('communities.about', ['communitySlug' => 'no-such-community']),
        route('communities.show', ['communitySlug' => 'no-such-community']),
    ] as $url) {
        $response = $this->actingAs($this->c['outsider'])->get($url);

        $response->assertNotFound();
        expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMPONENT);
    }
})->with(['open', 'none']);

test('a member who may not read a space of access groups keeps the answer of before', function () {
    noAccessCommunity('open');
    $groups = Space::factory()->inGroup($this->space->spaceGroup)->create(['visibility' => KnowiiSpaceVisibility::Groups, 'name' => 'SECRET-GROUPS-SPACE']);
    $groups->accessGroups()->attach(AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Readers']));

    $response = $this->actingAs($this->c['member'])->get(route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $groups->slug]));

    $response->assertForbidden();
    expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMPONENT)->not->toContain('SECRET-GROUPS-SPACE');
});

test('a request that expects JSON gets the answer of a space that does not exist', function () {
    noAccessCommunity('open');

    $response = $this->actingAs($this->c['outsider'])->getJson(noAccessPages()['space']['url']);
    $missing = $this->actingAs($this->c['outsider'])->getJson(route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => 'no-such-space']));

    $response->assertNotFound();
    expect($response->json())->toBe($missing->assertNotFound()->json());
    expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMPONENT)->not->toContain(NO_ACCESS_COMMUNITY_NAME);
});

test('in production, a request that expects JSON gets the JSON 404 of the API, not the error page (#1716)', function () {
    noAccessCommunity('open');
    configuredInstance();
    app()->detectEnvironment(fn () => 'production');

    $response = $this->actingAs($this->c['outsider'])->getJson(noAccessPages()['space']['url']);
    $missing = $this->actingAs($this->c['outsider'])->getJson(route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => 'no-such-space']));

    $response->assertNotFound()->assertHeader('Content-Type', 'application/json');
    expect($response->json())->toBe($missing->json());
    expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMPONENT)->not->toContain('"component"')->not->toContain(NO_ACCESS_COMMUNITY_NAME);
});

test('an Inertia visit gets the page without access as an Inertia page, with the status 403', function () {
    noAccessCommunity('open');
    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
    ];

    $response = $this->actingAs($this->c['outsider'])->get(noAccessPages()['space']['url'], $headers);

    $response->assertForbidden()->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', NO_ACCESS_COMPONENT)
        ->assertJsonPath('props.community.join_policy', 'open');
});

test('the page without access shows outside the local and testing environments, and the other errors keep the error page', function () {
    noAccessCommunity('none');
    $groups = Space::factory()->inGroup($this->space->spaceGroup)->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    configuredInstance();
    app()->detectEnvironment(fn () => 'production');

    $this->actingAs($this->c['outsider'])->get(noAccessPages()['space']['url'])
        ->assertForbidden()->assertInertia(fn ($inertia) => $inertia->component(NO_ACCESS_COMPONENT)->where('community', null));
    $this->actingAs($this->c['member'])->get(route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $groups->slug]))
        ->assertForbidden()->assertInertia(fn ($inertia) => $inertia->component('Error')->where('status', 403));
    // A space that does not exist answers a person who is not a member as a space that they cannot read
    $this->actingAs($this->c['outsider'])->get(route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => 'no-such-space']))
        ->assertForbidden()->assertInertia(fn ($inertia) => $inertia->component(NO_ACCESS_COMPONENT)->where('community', null));
    $this->actingAs($this->c['outsider'])->get(route('communities.show', ['communitySlug' => 'no-such-community']))
        ->assertNotFound()->assertInertia(fn ($inertia) => $inertia->component('Error')->where('status', 404));
});

test('in production, an Inertia visit of a person who is not a member still gets the page without access, with the status 403', function () {
    noAccessCommunity('open');
    configuredInstance();
    app()->detectEnvironment(fn () => 'production');
    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
    ];

    $this->actingAs($this->c['outsider'])->get(noAccessPages()['space']['url'], $headers)
        ->assertForbidden()->assertHeader('X-Inertia', 'true')->assertJsonPath('component', NO_ACCESS_COMPONENT);
});

test('after a join, the same address answers the content', function () {
    noAccessCommunity('open');
    $url = noAccessPages()['space']['url'];

    $this->actingAs($this->c['outsider'])->get($url)->assertForbidden();
    $this->actingAs($this->c['outsider'])
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]))
        ->assertCreated();

    $this->actingAs($this->c['outsider'])->get($url)->assertOk()->assertInertia(fn ($inertia) => $inertia->component('Spaces/Show'));
});

// ---------------------------------------------------------------------------------------------------------------------
// A link to a program (#1883, ADR 0044, "Who can join", point 7)
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A community without a public page (or with one), open or by invitation, with a published program, a draft and an archived
 * one. Returns the slug of each, and one of nothing
 *
 * @return array<string, string>
 */
function noAccessPrograms(KnowiiCommunityJoinPolicy $policy, bool $publicPage = false): array
{
    noAccessCommunity($publicPage ? 'open' : 'none');
    $community = test()->c['community'];
    $community->forceFill(['join_policy' => $policy, 'description' => 'SECRET-DESCRIPTION'])->save();
    $make = static fn (string $state): Program => ($state === 'draft' ? Program::factory() : Program::factory()->{$state}())
        ->create(['community_id' => $community->id, 'title' => 'SECRET-PROGRAM '.$state, 'outcome' => 'SECRET-OUTCOME']);
    test()->programs = ['published' => $make('published'), 'draft' => $make('draft'), 'archived' => $make('archived')];

    return [...array_map(static fn (Program $program): string => $program->slug, test()->programs), 'unknown' => 'no-such-program'];
}

function noAccessProgramUrl(string $program): string
{
    return route('programs.show', ['communitySlug' => test()->c['community']->slug, 'programSlug' => $program]);
}

/**
 * The page as this person gets it, without the address, and the number of queries of the request. A fresh person: nothing is
 * known of the requests before
 *
 * @return array{status: int, page: array<string, mixed>, queries: int}
 */
function noAccessProgramAnswer(string $url, ?User $reader = null): array
{
    app('auth')->forgetGuards();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->actingAs(User::query()->findOrFail(($reader ?? test()->c['outsider'])->id))->get($url);
    DB::disableQueryLog();
    $page = $response->inertiaPage();
    unset($page['url'], $page['props']['ziggy']['location']);

    return ['status' => $response->status(), 'page' => $page, 'queries' => count(DB::getQueryLog())];
}

test('an outsider who opens a link to a program of an open community gets the four fields that "Join" needs, and nothing else', function (bool $publicPage) {
    $programs = noAccessPrograms(KnowiiCommunityJoinPolicy::Open, $publicPage);
    $community = $this->c['community'];

    foreach ($programs as $name => $slug) {
        $response = $this->actingAs($this->c['outsider'])->get(noAccessProgramUrl($slug));

        $response->assertForbidden()
            ->assertInertia(fn ($inertia) => $inertia->component(NO_ACCESS_COMPONENT))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        expect(noAccessPageProps($response->viewData('page')['props']))->toBe([
            'kind' => 'program',
            'community' => [
                'cuid' => $community->cuid,
                'name' => NO_ACCESS_COMMUNITY_NAME,
                'slug' => $community->slug,
                'join_policy' => 'open',
            ],
        ], "the props for the program {$name}");
        noAccessAssertNoSecret($response);
        expect((string) $response->getContent())->not->toContain('SECRET-PROGRAM')->not->toContain('SECRET-OUTCOME')->not->toContain('SECRET-DESCRIPTION');
    }
})->with(['without a public page' => false, 'with a public page' => true]);

test('before the join, a published program, a draft, an archived one and an unknown one give the same page with the same queries', function (KnowiiCommunityJoinPolicy $policy, bool $publicPage) {
    $programs = noAccessPrograms($policy, $publicPage);
    noAccessProgramAnswer(noAccessProgramUrl('warm-up'));

    $unknown = noAccessProgramAnswer(noAccessProgramUrl($programs['unknown']));
    expect($unknown['status'])->toBe(403);
    foreach (['published', 'draft', 'archived'] as $state) {
        expect(noAccessProgramAnswer(noAccessProgramUrl($programs[$state])))->toBe($unknown, $state);
    }
    foreach (DB::getQueryLog() as $query) {
        expect($query['query'])->not->toContain('"programs"');
    }
})->with([
    'an open community' => [KnowiiCommunityJoinPolicy::Open],
    'a community by invitation' => [KnowiiCommunityJoinPolicy::Invitation],
])->with(['without a public page' => false, 'with a public page' => true]);

test('in the API, each program and an unknown one give a person outside the same 404 with the same queries', function (KnowiiCommunityJoinPolicy $policy) {
    noAccessPrograms($policy);
    $answer = function (string $cuid): array {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['outsider']->id), ['*']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_PROGRAM => $cuid]));
        DB::disableQueryLog();

        return ['status' => $response->status(), 'body' => $response->getContent(), 'queries' => array_column(DB::getQueryLog(), 'query')];
    };
    $answer('abcdefghijklmnopqrstuvwx');

    $unknown = $answer('abcdefghijklmnopqrstuvwx');
    expect($unknown['status'])->toBe(404)
        ->and(implode(' ', $unknown['queries']))->not->toContain('"programs"');
    foreach ($this->programs as $state => $program) {
        expect($answer($program->cuid))->toBe($unknown, $state);
    }
})->with([
    'an open community' => [KnowiiCommunityJoinPolicy::Open],
    'a community by invitation' => [KnowiiCommunityJoinPolicy::Invitation],
]);

test('a link to a program of a community that is not open answers as the other pages of the community', function (bool $publicPage) {
    $programs = noAccessPrograms(KnowiiCommunityJoinPolicy::Invitation, $publicPage);
    $about = noAccessProgramAnswer(route('communities.about', ['communitySlug' => $this->c['community']->slug]));

    foreach ($programs as $state => $slug) {
        $answer = noAccessProgramAnswer(noAccessProgramUrl($slug));
        expect($answer['status'])->toBe(403)
            ->and($answer['page'])->toBe($about['page'], $state)
            ->and($answer['page']['props']['kind'])->toBe('community')
            ->and($answer['page']['props']['community'] === null)->toBe(! $publicPage);
    }
})->with(['without a public page' => false, 'with a public page' => true]);

test('an invitation that waits for the person changes nothing on a link to a program', function () {
    $programs = noAccessPrograms(KnowiiCommunityJoinPolicy::Invitation);
    noAccessProgramAnswer(noAccessProgramUrl('warm-up'));
    $before = noAccessProgramAnswer(noAccessProgramUrl($programs['published']));
    $this->c['community']->communityInvitations()->create(['email' => $this->c['outsider']->email, 'role' => 'member']);

    expect(noAccessProgramAnswer(noAccessProgramUrl($programs['published'])))->toBe($before);
});

test('a personal community names nothing on a link to a program, whatever its stored setting', function () {
    noAccessPrograms(KnowiiCommunityJoinPolicy::Open);
    $this->c['community']->forceFill(['visibility' => KnowiiCommunityVisibility::Personal])->save();

    $answer = noAccessProgramAnswer(noAccessProgramUrl('no-such-program'));

    expect($answer['status'])->toBe(403)
        ->and(noAccessPageProps($answer['page']['props']))->toBe(['kind' => 'community', 'community' => null]);
});

test('a link to a program of a community that does not exist gives the missing page', function () {
    $this->c = communityWithMembers();

    $this->actingAs($this->c['outsider'])->get(route('programs.show', ['communitySlug' => 'no-such-community', 'programSlug' => 'first-steps']))->assertNotFound();
});

test('the catalog, the editor and "Continue" of an open community answer a person outside as before', function () {
    $programs = noAccessPrograms(KnowiiCommunityJoinPolicy::Open);
    $community = ['communitySlug' => $this->c['community']->slug];
    $about = noAccessProgramAnswer(route('communities.about', $community))['page'];
    expect(noAccessPageProps($about['props']))->toBe(['kind' => 'community', 'community' => null]);

    foreach ([
        route('programs.index', $community),
        route('programs.create', $community),
        route('programs.edit', [...$community, 'programSlug' => $programs['published']]),
        route('programs.continue', [...$community, 'programSlug' => $programs['published']]),
    ] as $url) {
        $answer = noAccessProgramAnswer($url);
        expect($answer['status'])->toBe(403)->and($answer['page'])->toBe($about, $url);
    }
});

test('a request for JSON of the page of a program gets no name of the community', function () {
    $programs = noAccessPrograms(KnowiiCommunityJoinPolicy::Open);
    $answers = [];
    foreach ($programs as $slug) {
        $response = $this->actingAs($this->c['outsider'])->getJson(noAccessProgramUrl($slug));
        expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMMUNITY_NAME)->not->toContain(NO_ACCESS_COMPONENT);
        $answers[] = [$response->status(), $response->json('message')];
    }

    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
});

test('a visitor of a link to a program gets the sign-in page with the reason, the same for each community and each program', function (string $page) {
    $programs = noAccessPrograms(KnowiiCommunityJoinPolicy::Open);
    $links = array_map(noAccessProgramUrl(...), $programs);
    $links['unknown community'] = route('programs.show', ['communitySlug' => 'no-such-community', 'programSlug' => 'first-steps']);
    $visit = function (string $link) use ($page): array {
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->get($link)->assertRedirect(route('login'))->assertSessionHas('url.intended', $link);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get(route($page))->assertOk();
        DB::disableQueryLog();
        expect((string) $response->getContent())->not->toContain(NO_ACCESS_COMMUNITY_NAME)->not->toContain($this->c['community']->slug);

        return ['props' => $response->inertiaProps(), 'queries' => count(DB::getQueryLog())];
    };
    $visit($links['unknown']);

    $expected = $visit($links['unknown']);
    expect($expected['props']['opensProgram'])->toBeTrue();
    foreach ($links as $case => $link) {
        expect($visit($link))->toBe($expected, $case);
    }
    $this->c['community']->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Invitation])->save();
    expect($visit($links['published']))->toBe($expected);
})->with(['the sign-in page' => 'login', 'the sign-up page' => 'register']);

test('the sign-in page and the sign-up page say nothing of a program without a link to one', function (?string $path) {
    noAccessPrograms(KnowiiCommunityJoinPolicy::Open);
    if ($path !== null) {
        $this->get(str_replace('{c}', $this->c['community']->slug, $path));
    }

    foreach (['login', 'register'] as $page) {
        $this->get(route($page))->assertOk()->assertInertia(fn ($inertia) => $inertia->where('opensProgram', false));
    }
})->with([
    'no address waits' => [null],
    'the dashboard' => ['/dashboard'],
    'the catalog' => ['/community/{c}/programs'],
    'the editor' => ['/community/{c}/program/first-steps/edit'],
    'a space' => ['/community/{c}/space/open-talk'],
]);
