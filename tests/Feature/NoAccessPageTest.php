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
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The page without access (#1561): a signed-in person who is not a member opens a page of a community that is for its
 * members. The answer stays a 403, with the page `Communities/NoAccess`. It names the community (its public shape) only
 * when this person may see the public page of the community; else the props hold nothing of it. A public and open community
 * always gives its name and "Join" (#1910), the same for every page that its members read, also for one of nothing. The page never names the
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
// The door of a public and open community (#1910, ADR 0044, "Who can join", point 7)
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A public community that everybody with an account can join, without a public space (`none`) or with one (`open`), and with a published
 * program
 */
function noAccessDoor(string $kind): void
{
    noAccessCommunity($kind);
    test()->c['community']->forceFill(['visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open, 'description' => 'SECRET-DESCRIPTION'])->save();
    test()->groupsSpace = Space::factory()->inGroup(test()->space->spaceGroup)->create(['visibility' => KnowiiSpaceVisibility::Groups, 'name' => 'SECRET-GROUPS-SPACE']);
    test()->programs = ['published' => Program::factory()->published()->create(['community_id' => test()->c['community']->id, 'title' => 'SECRET-PROGRAM'])];
}

/**
 * Every page that the members of the community read and a person outside does not, but the one of a program, with addresses of nothing
 *
 * @return array<string, string>
 */
function noAccessDoorAddresses(): array
{
    $test = test();
    $community = ['communitySlug' => $test->c['community']->slug];
    $nothing = [...$community, 'spaceSlug' => 'no-such-space'];
    $home = route('communities.show', $community);

    return [
        ...array_map(static fn (array $page): string => $page['url'], noAccessPages()),
        ...$test->c['community']->spaces()->where('visibility', 'public')->where('type', '!=', 'chat')->exists() ? [] : ['home' => $home],
        // The visibility decides, and not the lock screen: it is for a member only
        'a space of an access group' => route('spaces.show', [...$community, 'spaceSlug' => $test->groupsSpace->slug]),
        'a space of nothing' => route('spaces.show', $nothing),
        'a post of nothing' => route('posts.show', [...$community, 'spaceSlug' => $test->space->slug, 'postSlug' => 'no-such-post']),
        'a page in a space of nothing' => route('pages.show', [...$nothing, 'pageSlug' => $test->page->slug]),
        'an event of nothing' => route('events.show', [...$nothing, 'eventSlug' => 'no-such-event']),
        'the form of an event in a space of nothing' => route('events.create', $nothing),
        'the form of an event of nothing' => route('events.edit', [...$nothing, 'eventSlug' => 'no-such-event']),
        'the lock screen of a space' => route('lock-screens.edit', [...$community, 'spaceSlug' => $test->space->slug]),
        'the lock screen of a space of nothing' => route('lock-screens.edit', $nothing),
        'a member of nothing' => route('members.show', [...$community, 'username' => 'no-such-person']),
        'the members' => route('members.index', $community),
        'a cohort of nothing' => route('programs.cohort', [...$community, 'programSlug' => 'no-such-program', 'cohortSlug' => 'no-such-cohort']),
        'the form of a cohort' => route('programs.cohort.create', [...$community, 'programSlug' => $test->programs['published']->slug]),
        'the page of the hosts of nothing' => route('programs.cohort.host', [...$community, 'programSlug' => 'no-such-program', 'cohortSlug' => 'no-such-cohort']),
        'the settings of a cohort of nothing' => route('programs.cohort.edit', [...$community, 'programSlug' => 'no-such-program', 'cohortSlug' => 'no-such-cohort']),
        'the search' => route('search.index', $community),
        'the programs' => route('programs.index', $community),
        'the form of a program' => route('programs.create', $community),
        'the editor of a program' => route('programs.edit', [...$community, 'programSlug' => $test->programs['published']->slug]),
        'the editor of nothing' => route('programs.edit', [...$community, 'programSlug' => 'no-such-program']),
        'the next lesson of a program' => route('programs.continue', [...$community, 'programSlug' => $test->programs['published']->slug]),
        'the next lesson of nothing' => route('programs.continue', [...$community, 'programSlug' => 'no-such-program']),
    ];
}

/**
 * The settings with their pages, the reports, the questions of the lessons and the direct messages keep their answer: a page that says
 * nothing of the community, with its status
 */
const NO_ACCESS_WITHOUT_A_DOOR = [
    'communities.settings' => 403, 'communities.storage' => 403, 'communities.plan' => 404,
    'invitation-imports.index' => 403, 'invitation-imports.show' => 403,
    'messages.index' => 403, 'messages.show' => 403,
    'lesson-comments.index' => 404, 'moderation-cases.index' => 403, 'moderation-cases.show' => 404,
];

/**
 * The people outside the community who are signed in, by what they are
 *
 * @return array<string, Closure(): User>
 */
function noAccessPeopleOutside(): array
{
    return [
        'a person who is a member of nothing' => static fn (): User => test()->c['outsider'],
        'a person with a personal community' => static fn (): User => User::factory()->withUserProfile()->withPersonalCommunity()->create(),
        'a member of another community' => static fn (): User => communityWithMembers()['member'],
        'a person whom a manager removed' => static function (): User {
            $person = User::factory()->withUserProfile()->create();
            test()->c['community']->joinBlocks()->create(['user_id' => $person->id]);

            return $person;
        },
        'a person who has an invitation' => static function (): User {
            $person = User::factory()->withUserProfile()->create();
            test()->c['community']->communityInvitations()->create(['email' => $person->email, 'role' => 'member']);

            return $person;
        },
    ];
}

test('each page of a public and open community gives a person outside the same door: the four fields that "Join" needs, and nothing else', function (string $kind, string $who) {
    noAccessDoor($kind);
    $reader = noAccessPeopleOutside()[$who]();
    $community = $this->c['community'];
    $answer = function (string $url) use ($reader): array {
        newBrowser();
        $response = $this->actingAs(User::query()->findOrFail($reader->id))->get($url);
        $page = $response->inertiaPage();
        unset($page['url'], $page['props']['ziggy']['location']);
        $headers = array_diff_key($response->headers->all(), array_flip(['date', 'content-security-policy', 'set-cookie', 'x-ratelimit-limit', 'x-ratelimit-remaining']));
        // Each answer has a nonce of its own
        $headers['link'] = preg_replace('/nonce="[^"]+"/', 'nonce', $headers['link']);
        noAccessAssertNoSecret($response);
        expect((string) $response->getContent())->not->toContain('SECRET-PROGRAM')->not->toContain('SECRET-DESCRIPTION')->not->toContain('SECRET-GROUPS-SPACE');

        return ['status' => $response->status(), 'headers' => $headers, 'page' => $page];
    };

    $door = $answer(route('spaces.show', ['communitySlug' => $community->slug, 'spaceSlug' => 'no-such-space']));
    expect($door['status'])->toBe(403)->and($door['page']['component'])->toBe(NO_ACCESS_COMPONENT)->and($door['headers']['x-robots-tag'])->toBe(['noindex, nofollow'])
        ->and(array_diff_key(noAccessPageProps($door['page']['props']), ['kind' => true]))->toBe(['community' => ['cuid' => $community->cuid, 'name' => NO_ACCESS_COMMUNITY_NAME, 'slug' => $community->slug, 'join_policy' => 'open']])
        ->and($door['page']['props']['kind'])->toBe('open');
    foreach (noAccessDoorAddresses() as $name => $url) {
        expect(Arr::dot($answer($url)))->toBe(Arr::dot($door), $name);
    }
    // A limit of requests belongs to the route, and not to what is at the address
    $limit = fn (string $name): ?string => $this->get(noAccessDoorAddresses()[$name])->headers->get('x-ratelimit-limit');
    expect($limit('the editor of a program'))->toBe($limit('the editor of nothing'))
        ->and($limit('space'))->toBeNull()->and($limit('a space of nothing'))->toBeNull();
})->with(['without a public space' => 'none', 'with a public space' => 'open'])->with(array_keys([
    'a person who is a member of nothing' => 1, 'a person with a personal community' => 1, 'a member of another community' => 1, 'a person whom a manager removed' => 1, 'a person who has an invitation' => 1,
]));

test('the people of the door are all in the list of the test above', function () {
    expect(array_keys(noAccessPeopleOutside()))->toBe(['a person who is a member of nothing', 'a person with a personal community', 'a member of another community', 'a person whom a manager removed', 'a person who has an invitation']);
});

test('a space that exists and one of nothing cost a person outside the same number of queries', function (string $kind) {
    noAccessDoor($kind);
    $community = $this->c['community']->slug;
    noAccessProgramAnswer(route('communities.about', ['communitySlug' => $community]));

    $missing = noAccessProgramAnswer(route('spaces.show', ['communitySlug' => $community, 'spaceSlug' => 'no-such-space']));
    foreach (['space', 'pagesSpace', 'resourcesSpace', 'groupsSpace'] as $space) {
        expect(noAccessProgramAnswer(route('spaces.show', ['communitySlug' => $community, 'spaceSlug' => $this->{$space}->slug])))->toBe($missing, $space);
    }
})->with(['without a public space' => 'none', 'with a public space' => 'open']);

test('the settings, the reports, the questions of the lessons and the direct messages of a public and open community say nothing of it to a person outside, and each page is in one of the two lists', function () {
    noAccessDoor('none');
    $community = $this->c['community'];
    foreach (NO_ACCESS_WITHOUT_A_DOOR as $name => $status) {
        $keys = array_diff(Route::getRoutes()->getByName($name)?->parameterNames() ?? [], ['communitySlug']);
        $response = $this->actingAs($this->c['outsider'])->get(route($name, ['communitySlug' => $community->slug, ...array_fill_keys($keys, 'no-such-one')]));
        expect($response->status())->toBe($status, $name)->and((string) $response->getContent())->not->toContain(NO_ACCESS_COMMUNITY_NAME)->not->toContain(NO_ACCESS_COMPONENT);
    }

    // A new page of a community has to choose
    $pages = array_values(array_filter(array_map(static fn ($route): ?string => str_starts_with($route->uri(), 'community/{communitySlug}') && in_array('GET', $route->methods(), true) ? $route->getName() ?? $route->uri() : null, Route::getRoutes()->getRoutes())));
    $withADoor = array_map(static fn (string $url): ?string => Route::getRoutes()->match(Request::create($url))->getName(), [...noAccessDoorAddresses(), noAccessProgramUrl('no-such-program')]);
    expect(array_values(array_diff($pages, $withADoor, array_keys(NO_ACCESS_WITHOUT_A_DOOR))))->toBe([]);
});

test('a link to a program of a public and open community keeps its own words', function () {
    noAccessDoor('none');

    foreach ([$this->programs['published']->slug, 'no-such-program'] as $slug) {
        $this->actingAs($this->c['outsider'])->get(noAccessProgramUrl($slug))->assertForbidden()->assertInertia(fn ($inertia) => $inertia->where('kind', 'program')->where('community.join_policy', 'open'));
    }
});

test('only a public and open community has the door: every other one answers as before', function (array $values, bool $publicPage) {
    noAccessDoor($publicPage ? 'open' : 'none');
    $community = $this->c['community'];
    $community->forceFill($values)->save();
    $isNamed = $publicPage && $community->visibility !== KnowiiCommunityVisibility::Personal;

    foreach (noAccessPages() as $name => $page) {
        $props = $this->actingAs($this->c['outsider'])->get($page['url'])->assertForbidden()->viewData('page')['props'];
        expect($props['kind'])->toBe($page['kind'], $name);
        $isNamed ? expect($props['community'])->toHaveKeys(['cuid', 'name', 'slug', 'description', 'visibility', 'join_policy', 'is_member'], $name) : expect($props['community'])->toBeNull($name);
    }
})->with([
    'private and open' => [['visibility' => KnowiiCommunityVisibility::Private]],
    'public and by invitation' => [['join_policy' => KnowiiCommunityJoinPolicy::Invitation]],
    'private and by invitation' => [['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation]],
    'personal, whatever its stored setting' => [['visibility' => KnowiiCommunityVisibility::Personal]],
])->with(['without a public space' => false, 'with a public space' => true]);

test('a visitor and a request for JSON learn nothing of a public and open community', function (string $kind) {
    noAccessDoor($kind);

    foreach ([...noAccessDoorAddresses(), 'a program' => noAccessProgramUrl($this->programs['published']->slug)] as $name => $url) {
        app('auth')->forgetGuards();
        $this->flushSession();
        $visitor = $this->get($url)->assertRedirect(route('login'));
        noAccessAssertNoSecret($visitor);
        expect((string) $this->get(route('login'))->assertOk()->getContent())->not->toContain(NO_ACCESS_COMMUNITY_NAME)->not->toContain($this->c['community']->slug);

        $json = $this->actingAs($this->c['outsider'])->getJson($url);
        expect($json->status())->toBeIn([403, 404], $name)->and((string) $json->getContent())->not->toContain(NO_ACCESS_COMMUNITY_NAME)->not->toContain(NO_ACCESS_COMPONENT);
    }
})->with(['without a public space' => 'none', 'with a public space' => 'open']);

test('after a join at the door, the person reads the space of the link, and lands on the home when the link leads to nothing for them', function () {
    noAccessDoor('none');
    $community = $this->c['community'];
    $home = route('communities.show', ['communitySlug' => $community->slug], false);
    $join = function (string $from) use ($community): string {
        app('auth')->forgetGuards();

        return (string) $this->actingAs(User::factory()->withUserProfile()->create())
            ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]), ['from' => $from])->assertCreated()->json('metadata.landing');
    };
    $space = fn (string $slug): string => route('spaces.show', ['communitySlug' => $community->slug, 'spaceSlug' => $slug], false);

    expect($join($space($this->space->slug)))->toBe($space($this->space->slug))
        // A space of an access group and one of nothing: the same answer
        ->and($join($space($this->groupsSpace->slug)))->toBe($home)
        ->and($join($space('no-such-space')))->toBe($home)
        ->and($join(route('communities.about', ['communitySlug' => $community->slug], false)))->toBe($home);
});

test('a person whom a manager removed cannot join at the door, and the answer says what to do', function () {
    noAccessDoor('none');
    $removed = noAccessPeopleOutside()['a person whom a manager removed']();

    $this->actingAs($removed)->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]))
        ->assertUnprocessable()->assertJsonPath('message', 'You cannot join this community by yourself. Ask the team for an invitation.');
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
