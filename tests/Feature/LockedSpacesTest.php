<?php

use App\ApiRoutes;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\NotificationFollow;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\Markdown;
use App\Support\SpaceTree;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Visus\Cuid2\Cuid2;

/*
 * The table of section 5 of the design of locked spaces (#1421, ADR 0082): what a member without access gets, place by
 * place. Each test names its row.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
});

/**
 * A space of the access group "Paid members" in its own space group, shown locked. No user of the fixture is in the group
 *
 * @param  array<string, mixed>  $attributes
 */
function lockedSpaceIn(Community $community, array $attributes = []): Space
{
    $group = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->first()
        ?? AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))
        ->create(['type' => KnowiiSpaceType::Discussion, 'name' => 'Advanced course', ...$attributes, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    $space->accessGroups()->attach($group);

    return $space;
}

function lockedScreenPath(Community $community, string $spaceCuid): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_LOCKED_SPACE => $spaceCuid]);
}

/**
 * The account again from the database, in a new browser: no relation of an earlier request stays
 */
function lockedReader(?User $user): ?User
{
    newBrowser();

    return $user === null ? null : User::query()->findOrFail($user->id);
}

const LOCKED_SPACE_KEYS = ['cuid', 'name', 'slug', 'emoji', 'type', 'space_group_cuid', 'locked'];

test('row 7: a member who sees the space locked reads its lock screen, without the source, the switch or a date, and does not write it', function () {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community, ['emoji' => '🎓']);
    app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh() ?? $space, [
        'show_locked' => true,
        'title' => 'Join the advanced course',
        'body' => 'Six **weeks** of practice.',
        'ways_in' => [['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course']],
    ]);
    $path = lockedScreenPath($community, $space->cuid);

    $data = $this->actingAs(lockedReader($this->c['member']))->getJson($path)->assertOk()->json('data');

    expect(array_keys($data))->toBe(['space', 'title', 'body_html', 'image', 'ways_in'])
        ->and($data['space'])->toBe([
            'cuid' => $space->cuid,
            'name' => 'Advanced course',
            'slug' => $space->slug,
            'emoji' => '🎓',
            'type' => 'discussion',
            'space_group_cuid' => $space->spaceGroup->cuid,
            'locked' => true,
        ])
        ->and($data['title'])->toBe('Join the advanced course')
        ->and($data['body_html'])->toBe('<p>Six <strong>weeks</strong> of practice.</p>')
        ->and($data['image'])->toBeNull()
        ->and($data['ways_in'])->toBe([['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course']]);

    // The writers keep their answer, with the same locked shape
    $writer = $this->actingAs(lockedReader($this->c['owner']))->getJson($path)->assertOk()->json('data');
    expect($writer['space'])->toBe($data['space'])
        ->and($writer['body'])->toBe('Six **weeks** of practice.');

    // The member does not write it
    $this->actingAs(lockedReader($this->c['member']))->putJson($path, ['show_locked' => false])->assertForbidden();
    expect($space->fresh()?->show_locked)->toBeTrue();
});

test('row 7: an empty lock screen gives the name of the space as its title, and nothing else', function () {
    $space = lockedSpaceIn($this->c['community']);

    $this->actingAs(lockedReader($this->c['member']))->getJson(lockedScreenPath($this->c['community'], $space->cuid))
        ->assertOk()
        ->assertExactJsonStructure(['category', 'type', 'message', 'metadata' => ['access'], 'data' => ['space' => LOCKED_SPACE_KEYS, 'title', 'body_html', 'image', 'ways_in']])
        ->assertJsonPath('data.title', 'Advanced course')
        ->assertJsonPath('data.body_html', '')
        ->assertJsonPath('data.image', null)
        ->assertJsonPath('data.ways_in', []);
});

test('row 7: the other readers of the lock screen get the answer of every route under a space', function (string $reader, int $status) {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community);
    $other = communityWithMembers();
    [$user, $cuid] = match ($reader) {
        'a member, the space hidden' => (function () use ($space) {
            $space->update(['show_locked' => false]);

            return [$this->c['member'], $space->cuid];
        })(),
        'a member, a space that does not exist' => [$this->c['member'], (new Cuid2)->toString()],
        'a person who is not a member' => [$this->c['outsider'], $space->cuid],
        'a member of another community' => [$other['member'], $space->cuid],
        'a visitor' => [null, $space->cuid],
        default => throw new LogicException($reader),
    };

    $client = lockedReader($user);
    ($client === null ? $this : $this->actingAs($client))->getJson(lockedScreenPath($community, $cuid))->assertStatus($status);
})->with([
    'a member, the space hidden' => ['a member, the space hidden', 403],
    'a member, a space that does not exist' => ['a member, a space that does not exist', 404],
    'a person who is not a member' => ['a person who is not a member', 404],
    'a member of another community' => ['a member of another community', 404],
    'a visitor' => ['a visitor', 401],
]);

test('row 30: the preview without video players gives the HTML of a lock screen, a video link stays a link', function () {
    $markdown = "Join us:\n\nhttps://youtu.be/dQw4w9WgXcQ";

    $html = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown, 'videos' => false])
        ->assertOk()
        ->json('data.html');

    expect($html)->toBe(Markdown::render($markdown, videos: false))
        ->not->toContain('video-embed')
        ->toContain('href="https://youtu.be/dQw4w9WgXcQ"');

    // Without the option, the preview keeps the players of every other text
    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown])
        ->assertOk()
        ->assertJsonPath('data.html', Markdown::render($markdown));
    expect(Markdown::render($markdown))->toContain('video-embed');
});

test('row 30: the save stores the HTML of the preview, and content:render-again renders the lock screens with the same rule', function () {
    $community = $this->c['community'];
    $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    $space->accessGroups()->attach($group);
    $markdown = "Join us:\n\nhttps://youtu.be/dQw4w9WgXcQ";

    $preview = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown, 'videos' => false])
        ->json('data.html');
    $lockScreen = app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh(), ['show_locked' => true, 'body' => $markdown]);
    expect($lockScreen->body_html)->toBe($preview);

    // A stored HTML of before: the command renders it again, and the video link stays a link
    DB::table('space_lock_screens')->where('id', $lockScreen->id)->update(['body_html' => '<p>old</p>']);
    $this->artisan('content:render-again')->assertSuccessful();

    $html = (string) DB::table('space_lock_screens')->where('id', $lockScreen->id)->value('body_html');
    expect($html)->toBe($preview)
        ->not->toContain('video-embed')
        ->and(app(RendersContentAgain::class)->renderAgain(true)['lock_screens'])->toBe(['checked' => 1, 'changed' => 0]);
});

test('row 30: the preview without video players gives the HTML of the save with the community too: no mention link', function () {
    $community = $this->c['community'];
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create();
    $markdown = "Ask @{$this->c['admin']->username} for help.";

    $preview = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => $markdown, 'videos' => false, 'community_cuid' => $community->cuid])
        ->assertOk()
        ->json('data.html');
    $saved = app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh(), ['show_locked' => false, 'body' => $markdown])->body_html;

    expect($preview)->toBe($saved)
        ->not->toContain('class="mention"');
});

test('row 30: the preview refuses an option that is not a boolean', function () {
    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::MARKDOWN_PREVIEW), ['markdown' => 'Hello', 'videos' => 'no'])
        ->assertStatus(400)
        ->assertJsonValidationErrors(['videos'], 'errors');
});

// ---------------------------------------------------------------------------------------------------------------------
// The lock page: every page under a space that the managers show locked
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The community of hiddenSpacesSetUp() (a space of each type that only the access group "Staff" reads, an item of each
 * kind in them), with every space shown locked
 */
function lockedPagesSetUp(TestCase $test): void
{
    hiddenSpacesSetUp($test);
    lockedSwitch(true);
}

/**
 * The switch of every space of the test community
 */
function lockedSwitch(bool $on): void
{
    Space::query()->where('community_id', test()->c['community']->id)->where('visibility', KnowiiSpaceVisibility::Groups)->update(['show_locked' => $on]);
}

/**
 * The headers of an Inertia visit, as the client sends them
 *
 * @return array<string, string>
 */
function lockedInertiaHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
    ];
}

/**
 * One GET of a page in a new browser: an Inertia visit, a full page load, or a request that expects JSON
 *
 * @param  array<string, string>  $more
 */
function lockedPage(?User $user, string $url, string $how, array $more = []): TestResponse
{
    $client = lockedReader($user);
    $test = $client === null ? test() : test()->actingAs($client);

    return match ($how) {
        'inertia' => $test->withHeaders([...lockedInertiaHeaders(), ...$more])->get($url),
        'json' => $test->getJson($url),
        default => $test->get($url),
    };
}

/**
 * The Inertia page of an answer: the JSON of a visit, or the page of the HTML of a full load
 *
 * @return array{component: string, props: array<string, mixed>}
 */
function lockedInertiaPage(TestResponse $response): array
{
    $page = json_decode((string) $response->getContent(), true);
    $page = is_array($page) ? $page : $response->inertiaPage();
    expect($page)->toHaveKeys(['component', 'props', 'url', 'version']);

    /** @var array{component: string, props: array<string, mixed>} $page */
    return $page;
}

/**
 * What a lock page tells: its status and its Inertia page, without the address of the request
 *
 * @return array{status: int, page: array<string, mixed>}
 */
function lockedAnswer(TestResponse $response): array
{
    $page = lockedInertiaPage($response);
    unset($page['url'], $page['props']['ziggy']['location']);

    return ['status' => $response->getStatusCode(), 'page' => $page];
}

/**
 * The web kinds of hiddenKinds(): the pages under a space
 *
 * @return array<string, array{method: string, web: bool, urls: array<string, string>}>
 */
function lockedWebKinds(): array
{
    return array_filter(hiddenKinds(), static fn (array $kind): bool => $kind['web']);
}

/**
 * The slug of the space of the address of a page
 */
function lockedSpaceSlugOf(string $url): string
{
    preg_match('#/space/([^/]+)#', $url, $m);

    return $m[1] ?? '';
}

test('rows 4 and 12: every page under a locked space gives the member the lock page of that space, the same whether the item exists or not', function () {
    lockedPagesSetUp($this);
    $member = $this->c['member'];
    $checked = 0;

    foreach (lockedWebKinds() as $kind => $route) {
        foreach (['inertia', 'page'] as $how) {
            foreach (array_diff_key($route['urls'], ['missing space' => true]) as $case => $url) {
                $response = lockedPage($member, $url, $how)->assertForbidden();
                $page = lockedInertiaPage($response);
                expect($page['component'])->toBe('Spaces/Locked', "{$kind}, {$case}, {$how}")
                    ->and($page['props']['space']['slug'] ?? null)->toBe(lockedSpaceSlugOf($url))
                    ->and($page['props']['space']['locked'] ?? null)->toBeTrue();

                // The same answer as the page of the space itself: nothing of the item, nor of the kind of the page
                $spacePage = lockedAnswer(lockedPage($member, hiddenWeb(lockedSpaceSlugOf($url)), $how));
                expect(lockedAnswer($response))->toBe($spacePage, "{$kind}, {$case}, {$how}");
                $checked++;
            }
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(30);
});

test('rows 4 and 5: a visitor and a person who is not a member get the answer of a space that does not exist, for a locked space too', function () {
    lockedPagesSetUp($this);
    $readers = array_filter(hiddenReaders(), static fn (array $who): bool => $who['user'] !== 'member');
    $differences = [];

    foreach (hiddenKinds() as $kind => $route) {
        foreach ($readers as $reader => $who) {
            $user = $who['user'] === null ? null : $this->c[$who['user']];
            $answers = [];
            foreach (['hidden', 'missing space'] as $case) {
                // A limiter must not answer in place of the route
                cache()->store()->flush();
                $answers[$case] = hiddenAnswer(hiddenAsk($user, $route['method'], $route['urls'][$case], $who['json'], $route['web']));
            }
            if ($answers['hidden'] !== $answers['missing space'] || $answers['hidden']['status'] === 200) {
                $differences[] = "{$kind} ({$reader}): {$answers['hidden']['status']} and {$answers['missing space']['status']}";
            }
        }
    }

    expect(count($readers))->toBe(4)
        ->and($differences)->toBe([]);
});

test('row 4: a page request that expects JSON gets the answer of a space that is not shown locked', function () {
    lockedPagesSetUp($this);
    $differences = [];

    foreach (lockedWebKinds() as $kind => $route) {
        foreach (array_diff_key($route['urls'], ['missing space' => true]) as $case => $url) {
            lockedSwitch(true);
            $locked = hiddenAnswer(lockedPage($this->c['member'], $url, 'json'));
            lockedSwitch(false);
            $hidden = hiddenAnswer(lockedPage($this->c['member'], $url, 'json'));
            if ($locked !== $hidden || $locked['status'] !== 403) {
                $differences[] = "{$kind}, {$case}: {$locked['status']} and {$hidden['status']}";
            }
        }
    }

    expect($differences)->toBe([]);
});

test('row 4: the lock page shows in every environment', function () {
    lockedPagesSetUp($this);
    configuredInstance();
    app()->detectEnvironment(fn () => 'production');

    foreach (['inertia', 'page'] as $how) {
        $page = lockedInertiaPage(lockedPage($this->c['member'], hiddenWeb($this->spaces['discussion']->slug, '/post/'.$this->post->slug), $how)->assertForbidden());
        expect($page['component'])->toBe('Spaces/Locked', $how)
            ->and($page['props']['space']['cuid'] ?? null)->toBe($this->spaces['discussion']->cuid);
    }
});

test('row 4: the props of the lock page are the community, the navigation, the locked shape and the lock screen of a member without access', function () {
    lockedPagesSetUp($this);
    $space = $this->spaces['course'];
    app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh() ?? $space, [
        'show_locked' => true,
        'title' => 'Join the training',
        'body' => 'Six **weeks**.',
        'ways_in' => [['name' => 'Buy the course', 'text' => '', 'url' => 'https://shop.example.com/course']],
    ]);

    $page = lockedInertiaPage(lockedPage($this->c['member'], hiddenWeb($space->slug, '/page/'.$this->lesson->slug), 'inertia')->assertForbidden());
    $api = $this->actingAs(lockedReader($this->c['member']))->getJson(lockedScreenPath($this->c['community'], $space->cuid))->assertOk()->json('data');

    $props = $page['props'];
    expect(array_keys($props['space']))->toBe(LOCKED_SPACE_KEYS)
        ->and($props['lockScreen'])->toBe($api)
        ->and($props['lockScreen']['title'])->toBe('Join the training')
        ->and($props['community']['cuid'])->toBe($this->c['community']->cuid)
        ->and($props)->toHaveKey('spaceGroups')
        ->and(array_intersect(array_keys($props), ['page', 'pages', 'post', 'posts', 'event', 'events', 'resource', 'resources', 'chat', 'progress', 'permissions', 'comments']))->toBe([]);

    // The navigation holds the locked space too, with its locked shape only: its entry is the current one (design 6.1)
    $navigation = lockedNavigationOf($props);
    expect($navigation)->toHaveKey($space->cuid)
        ->and(array_keys($navigation[$space->cuid]))->toBe(LOCKED_SPACE_KEYS)
        ->and($navigation[$space->cuid]['locked'])->toBeTrue();
});

test('the lock page names the free lessons of the space, and no other one (#1881, ADR 0086)', function () {
    freePreviewSetUp($this);
    $props = lockedInertiaPage(lockedPage($this->c['member'], hiddenWeb($this->course->slug), 'inertia')->assertForbidden())['props'];
    $shared = array_keys(lockedInertiaPage(lockedPage($this->c['member'], route('dashboard'), 'inertia')->assertOk())['props']);

    expect(array_values(array_diff(array_keys($props), $shared)))->toEqualCanonicalizing(['community', 'spaceGroups', 'space', 'lockScreen', 'freePreviews', 'access'])
        ->and($props['freePreviews'])->toBe([
            ['cuid' => $this->lesson->cuid, 'slug' => $this->lesson->slug, 'title' => 'What a text is for', 'type' => 'lesson'],
            ['cuid' => $this->second->cuid, 'slug' => $this->second->slug, 'title' => 'Cut one third', 'type' => 'lesson'],
        ])
        ->and(json_encode($props))->not->toContain(PREVIEW_SECRET)->not->toContain($this->closed->cuid)->not->toContain($this->section->cuid)->not->toContain($this->last->cuid);

    // The same list at the address of a closed lesson, in the order of the course
    $this->second->update(['position' => 0]);
    $at = lockedInertiaPage(lockedPage($this->c['member'], previewUrl($this->closed), 'inertia')->assertForbidden())['props'];
    expect(array_column($at['freePreviews'], 'cuid'))->toBe([$this->second->cuid, $this->lesson->cuid]);

    // A mark that goes leaves the list, and a space of another type has none
    previewAsk($this->c['owner'], 'DELETE', previewMarkPath($this->second))->assertOk();
    expect(array_column(lockedInertiaPage(lockedPage($this->c['member'], hiddenWeb($this->course->slug), 'inertia'))['props']['freePreviews'], 'cuid'))->toBe([$this->lesson->cuid])
        ->and(lockedInertiaPage(lockedPage($this->c['member'], hiddenWeb(lockedSpaceIn($this->community)->slug), 'inertia'))['props']['freePreviews'])->toBe([]);
});

test('3.8: the lock page writes no visit; with the switch off the 403 of today; a reader of the space gets the space', function () {
    lockedPagesSetUp($this);
    $url = hiddenWeb($this->spaces['discussion']->slug);
    $visits = DB::table('space_visits')->count();

    expect(lockedInertiaPage(lockedPage($this->c['member'], $url, 'inertia')->assertForbidden())['component'])->toBe('Spaces/Locked')
        ->and(DB::table('space_visits')->count())->toBe($visits);

    // The switch off: the refusal of today, which is not the lock page
    lockedSwitch(false);
    $hidden = lockedPage($this->c['member'], $url, 'page')->assertForbidden();
    expect((string) $hidden->getContent())->not->toContain('Spaces/Locked');
    lockedSwitch(true);

    foreach ([$this->insider, $this->c['owner']] as $reader) {
        expect(lockedInertiaPage(lockedPage($reader, $url, 'inertia')->assertOk())['component'])->toBe('Spaces/Show');
    }
});

test('row 18: the live channel and the presence channel of a locked space refuse the member', function () {
    $space = lockedSpaceIn($this->c['community']);
    $community = $this->c['community'];

    foreach (['private-community.'.$community->cuid.'.space.'.$space->cuid, 'presence-community.'.$community->cuid.'.space.'.$space->cuid.'.presence'] as $channel) {
        withCheckingBroadcaster(function () use ($channel): TestResponse {
            return test()->actingAs(lockedReader(test()->c['member']))->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
        })->assertForbidden()->assertJsonMissingPath('auth');
    }
});

test('row 26: the lock page is never indexed', function () {
    $space = lockedSpaceIn($this->c['community']);

    $response = lockedPage($this->c['member'], '/community/'.$this->c['community']->slug.'/space/'.$space->slug, 'page')->assertForbidden();

    expect((string) $response->headers->get('X-Robots-Tag'))->toContain('noindex');
});

test('row 29: an open page of the space becomes the lock page at its next reload when the access ends, and the space when it comes', function () {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community);
    $group = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->firstOrFail();
    $post = Post::factory()->inSpace($space)->create(['title' => 'Week one']);
    $postUrl = '/community/'.$community->slug.'/space/'.$space->slug.'/post/'.$post->slug;
    $spaceUrl = '/community/'.$community->slug.'/space/'.$space->slug;
    $group->members()->attach($this->c['member']);

    $open = lockedInertiaPage(lockedPage($this->c['member'], $postUrl, 'inertia')->assertOk());
    expect($open['component'])->toBe('Posts/Show')
        ->and($open['props'])->toHaveKey('post');

    // The member leaves the group; the open post page reloads the navigation and the space (CommunityShell)
    $group->members()->detach($this->c['member']);
    $reload = lockedInertiaPage(lockedPage($this->c['member'], $postUrl, 'inertia', ['X-Inertia-Partial-Component' => 'Posts/Show', 'X-Inertia-Partial-Data' => 'spaceGroups,space'])->assertForbidden());
    expect($reload['component'])->toBe('Spaces/Locked')
        ->and($reload['props'])->not->toHaveKey('post')
        ->and($reload['props'])->toHaveKeys(['space', 'spaceGroups', 'lockScreen', 'community']);

    // The access comes back; the open lock page reloads, and the server answers with the space and all its props
    $group->members()->attach($this->c['member']);
    $back = lockedInertiaPage(lockedPage($this->c['member'], $spaceUrl, 'inertia', ['X-Inertia-Partial-Component' => 'Spaces/Locked', 'X-Inertia-Partial-Data' => 'spaceGroups,space'])->assertOk());
    expect($back['component'])->toBe('Spaces/Show')
        ->and($back['props'])->toHaveKeys(['posts', 'permissions', 'space', 'spaceGroups']);
});

test('row 31: no marker of a locked space reaches the member, on the lock page of every kind of page and on the lock screen', function () {
    lockedPagesSetUp($this);
    $community = $this->c['community'];
    // The markers: what the members of the group read, and what a member without access must never get
    foreach ($this->spaces as $kind => $space) {
        DB::table('spaces')->where('id', $space->id)->update(['description' => 'MARKER-DESCRIPTION-'.$kind]);
    }
    DB::table('posts')->where('id', $this->post->id)->update(['title' => 'MARKER-POST']);
    DB::table('pages')->where('id', $this->page->id)->update(['title' => 'MARKER-PAGE']);
    DB::table('pages')->where('id', $this->lesson->id)->update(['title' => 'MARKER-LESSON']);
    DB::table('events')->where('id', $this->event->id)->update(['title' => 'MARKER-EVENT']);
    DB::table('access_groups')->where('community_id', $community->id)->update(['name' => 'MARKER-GROUP']);
    DB::table('users')->where('id', $this->insider->id)->update(['name' => 'MARKER-MEMBER']);
    $link = Space::factory()->inGroup($this->spaces['discussion']->spaceGroup)->create([
        'type' => KnowiiSpaceType::Link,
        'visibility' => KnowiiSpaceVisibility::Groups,
        'name' => 'Partner shop',
        'url' => 'https://MARKER-URL.example.com/offer',
        'description' => 'MARKER-DESCRIPTION-link',
        'show_locked' => true,
    ]);
    $link->accessGroups()->attach(AccessGroup::query()->where('community_id', $community->id)->firstOrFail());

    $answers = [];
    foreach (lockedWebKinds() as $kind => $route) {
        foreach (['inertia', 'page'] as $how) {
            $answers["{$kind} ({$how})"] = lockedPage($this->c['member'], $route['urls']['hidden'], $how)->assertForbidden();
        }
    }
    $answers['the page of the link space'] = lockedPage($this->c['member'], hiddenWeb($link->slug), 'inertia')->assertForbidden();
    foreach ([...array_values($this->spaces), $link] as $space) {
        $answers["the lock screen of {$space->name}"] = $this->actingAs(lockedReader($this->c['member']))->getJson(lockedScreenPath($community, $space->cuid))->assertOk();
    }

    $found = [];
    foreach ($answers as $what => $response) {
        $text = (string) $response->getContent().json_encode($response->headers->all());
        if (preg_match_all('/MARKER-[A-Z]+/i', $text, $m) > 0) {
            $found[] = $what.': '.implode(', ', array_unique($m[0]));
        }
    }

    expect($found)->toBe([]);

    // The control: a member of the group reads the markers on the same page
    $control = (string) lockedPage($this->insider, hiddenWeb($this->spaces['discussion']->slug), 'inertia')->assertOk()->getContent();
    expect($control)->toContain('MARKER-DESCRIPTION-discussion')->toContain('MARKER-POST');
});

// ---------------------------------------------------------------------------------------------------------------------
// The navigation: the spaces shown locked are in it, with their locked shape only, and nowhere else
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The entries of the navigation, by cuid: the `spaceGroups` prop of a page, or the data of `GET .../space-groups`
 *
 * @param  array<mixed>  $groups
 * @return array<string, array<string, mixed>>
 */
function lockedEntriesOf(array $groups): array
{
    $entries = [];
    foreach ($groups as $group) {
        foreach (is_array($group) && is_array($group['spaces'] ?? null) ? $group['spaces'] : [] as $entry) {
            $entries[(string) $entry['cuid']] = $entry;
        }
    }

    return $entries;
}

/**
 * The entries of the navigation of the props of a page, by cuid
 *
 * @param  array<string, mixed>  $props
 * @return array<string, array<string, mixed>>
 */
function lockedNavigationOf(array $props): array
{
    return lockedEntriesOf(is_array($props['spaceGroups'] ?? null) ? $props['spaceGroups'] : []);
}

/**
 * A member of the community in the access group "Paid members" of lockedSpaceIn(): the control, who reads the spaces
 */
function lockedInsider(Community $community): User
{
    $insider = User::factory()->withUserProfile()->create();
    $community->users()->attach($insider, ['role' => 'member']);
    $group = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->first()
        ?? AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $group->members()->attach($insider);

    return $insider;
}

/**
 * Spaces that every member reads, in their own space group, with an item of each kind: the pages under them show the
 * navigation
 *
 * @return array{discussion: Space, pages: Space, resources: Space, events: Space, post: Post, page: Page, resource: CommunityResource, event: EventModel}
 */
function lockedOpenSpaces(Community $community, User $host): array
{
    $group = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Open']);
    $open = static fn (KnowiiSpaceType $type, string $name): Space => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Members, 'name' => $name]);
    $discussion = $open(KnowiiSpaceType::Discussion, 'Lounge');
    $pages = $open(KnowiiSpaceType::Pages, 'Guides');
    $resources = $open(KnowiiSpaceType::Resources, 'Reading list');
    $events = $open(KnowiiSpaceType::Events, 'Meetups');

    return [
        'discussion' => $discussion,
        'pages' => $pages,
        'resources' => $resources,
        'events' => $events,
        'post' => Post::factory()->inSpace($discussion)->create(['title' => 'Hello everyone']),
        'page' => Page::factory()->inSpace($pages)->create(['title' => 'Start here']),
        'resource' => CommunityResource::factory()->create(['space_id' => $resources->id, 'community_id' => $community->id]),
        'event' => EventModel::factory()->inSpace($events)->hostedBy($host)->create(['title' => 'Open meetup']),
    ];
}

/**
 * Every kind of community page that shows the navigation, for a member of the community of lockedPagesSetUp()
 *
 * @param  array{discussion: Space, pages: Space, resources: Space, events: Space, post: Post, page: Page, resource: CommunityResource, event: EventModel}  $open
 * @return array<string, string>
 */
function lockedCommunityPages(array $open): array
{
    $t = test();
    $base = '/community/'.$t->c['community']->slug;

    return [
        'the home' => $base,
        'about' => $base.'/about',
        'the member list' => $base.'/members',
        'a member page' => $base.'/member/'.$t->insider->username,
        'the messages' => $base.'/messages',
        'a space' => hiddenWeb($open['discussion']->slug),
        'a post' => hiddenWeb($open['discussion']->slug, '/post/'.$open['post']->slug),
        'a page' => hiddenWeb($open['pages']->slug, '/page/'.$open['page']->slug),
        'a resource' => hiddenWeb($open['resources']->slug, '/resource/'.$open['resource']->slug),
        'an event' => hiddenWeb($open['events']->slug, '/event/'.$open['event']->slug),
        'the form of a new event' => hiddenWeb($open['events']->slug, '/events/new'),
        'a lock page' => hiddenWeb($t->spaces['course']->slug),
    ];
}

function lockedSpaceGroupsPath(Community $community, string $query = ''): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_GROUPS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]).$query;
}

test('row 1: the navigation of every community page holds the spaces shown locked, with their locked shape only', function () {
    lockedPagesSetUp($this);
    $open = lockedOpenSpaces($this->c['community'], $this->c['owner']);
    $locked = array_map(static fn (Space $space): string => $space->cuid, array_values($this->spaces));
    $readable = array_map(static fn (Space $space): string => $space->cuid, [$open['discussion'], $open['pages'], $open['resources'], $open['events']]);

    foreach (lockedCommunityPages($open) as $what => $url) {
        $response = lockedPage($this->c['member'], $url, 'inertia');
        expect($response->getStatusCode())->toBe($what === 'a lock page' ? 403 : 200, $what);
        $navigation = lockedNavigationOf(lockedInertiaPage($response)['props']);

        foreach ($locked as $cuid) {
            expect($navigation)->toHaveKey($cuid)
                ->and(array_keys($navigation[$cuid]))->toBe(LOCKED_SPACE_KEYS, $what)
                ->and($navigation[$cuid]['locked'])->toBeTrue();
        }
        foreach ($readable as $cuid) {
            expect($navigation[$cuid]['locked'] ?? null)->toBeFalse($what);
        }
    }

    // The switch off: the spaces are hidden again, on every page
    lockedSwitch(false);
    foreach (array_diff_key(lockedCommunityPages($open), ['a lock page' => true]) as $what => $url) {
        $navigation = lockedNavigationOf(lockedInertiaPage(lockedPage($this->c['member'], $url, 'inertia')->assertOk())['props']);
        expect(array_values(array_intersect(array_keys($navigation), $locked)))->toBe([], $what);
    }
});

test('row 1: the owner and a member of the group read the spaces: no entry of theirs is locked', function () {
    lockedPagesSetUp($this);

    foreach ([$this->c['owner'], $this->insider] as $reader) {
        $navigation = lockedNavigationOf(lockedInertiaPage(lockedPage($reader, '/community/'.$this->c['community']->slug, 'inertia')->assertOk())['props']);
        foreach ($this->spaces as $space) {
            expect($navigation[$space->cuid]['locked'] ?? null)->toBeFalse();
        }
    }
});

test('row 2: the space groups of the API give the locked entries only with include=locked, for a session and for a token', function () {
    lockedPagesSetUp($this);
    $community = $this->c['community'];
    $locked = array_map(static fn (Space $space): string => $space->cuid, array_values($this->spaces));

    // Without the parameter: the spaces that the member reads, as before
    $plain = $this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community))->assertOk()->json('data');
    expect(array_values(array_intersect(array_keys(lockedEntriesOf($plain)), $locked)))->toBe([]);

    // With it: the entries of the navigation of the pages
    $session = $this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community, '?include=locked'))->assertOk()->json('data');
    $entries = lockedEntriesOf($session);
    foreach ($locked as $cuid) {
        expect(array_keys($entries[$cuid] ?? []))->toBe(LOCKED_SPACE_KEYS);
    }
    $home = lockedInertiaPage(lockedPage($this->c['member'], '/community/'.$community->slug, 'inertia')->assertOk())['props']['spaceGroups'];
    expect($session)->toBe($home);

    // A token with the ability to read the communities gets the same answer
    newBrowser();
    Sanctum::actingAs(User::query()->findOrFail($this->c['member']->id), ['communities:read']);
    expect($this->getJson(lockedSpaceGroupsPath($community, '?include=locked'))->assertOk()->json('data'))->toBe($session);
});

test('row 2: include takes only "locked", and an empty navigation stays a list', function () {
    $community = $this->c['community'];

    $this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community, '?include=everything'))
        ->assertStatus(400)
        ->assertJsonValidationErrors(['include'], 'errors');

    // A community without a space: a JSON list, with and without the parameter
    foreach (['', '?include=locked'] as $query) {
        $response = $this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community, $query))->assertOk();
        expect($response->json('data'))->toBe([])
            ->and((string) $response->getContent())->toContain('"data":[]');
    }
});

test('row 3: a space group with only locked spaces shows, one with only hidden spaces does not, and the locked entries keep the order of the managers', function () {
    $community = $this->c['community'];
    $onlyLocked = lockedSpaceIn($community, ['name' => 'Paid course']);
    $paid = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->firstOrFail();

    $mixed = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Mixed']);
    $first = Space::factory()->inGroup($mixed)->create(['name' => 'First', 'visibility' => KnowiiSpaceVisibility::Members, 'position' => 0]);
    $second = Space::factory()->inGroup($mixed)->create(['name' => 'Second', 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true, 'position' => 1]);
    $second->accessGroups()->attach($paid);
    $third = Space::factory()->inGroup($mixed)->create(['name' => 'Third', 'visibility' => KnowiiSpaceVisibility::Members, 'position' => 2]);

    $team = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Team only']);
    Space::factory()->inGroup($team)->create(['name' => 'Team room', 'visibility' => KnowiiSpaceVisibility::Groups])->accessGroups()->attach($paid);

    $groups = collect($this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community, '?include=locked'))->assertOk()->json('data'))->keyBy('cuid');

    expect($groups->keys()->all())->toContain($onlyLocked->spaceGroup->cuid)
        ->not->toContain($team->cuid)
        ->and(array_column($groups[$mixed->cuid]['spaces'], 'cuid'))->toBe([$first->cuid, $second->cuid, $third->cuid])
        ->and(array_column($groups[$mixed->cuid]['spaces'], 'locked'))->toBe([false, true, false]);

    // Without the parameter, the group with only locked spaces stays out, as before
    $plain = collect($this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community))->assertOk()->json('data'))->pluck('cuid')->all();
    expect($plain)->not->toContain($onlyLocked->spaceGroup->cuid)->not->toContain($team->cuid);
});

test('row 8: the recent resources and the next events of the home hold nothing of a locked space', function () {
    lockedPagesSetUp($this);
    $home = '/community/'.$this->c['community']->slug;
    $props = static fn (User $user): array => lockedInertiaPage(lockedPage($user, $home, 'inertia')->assertOk())['props'];

    $locked = $props($this->c['member']);
    lockedSwitch(false);
    $hidden = $props($this->c['member']);

    expect($locked['recentResources'])->toBe($hidden['recentResources'])
        ->and($locked['nextEvents'])->toBe($hidden['nextEvents'])
        ->and((string) json_encode([$locked['recentResources'], $locked['nextEvents']]))->not->toContain($this->resource->cuid)->not->toContain($this->event->cuid);

    // The control: a member of the group gets both
    lockedSwitch(true);
    $insider = $props($this->insider);
    expect((string) json_encode($insider['recentResources']))->toContain($this->resource->cuid)
        ->and((string) json_encode($insider['nextEvents']))->toContain($this->event->cuid);
});

test('rows 10 and 11: a post, a reply, a mention and an event in a locked space write no notification for the member', function () {
    $community = $this->c['community'];
    $member = $this->c['member'];
    $talk = lockedSpaceIn($community, ['name' => 'Paid talk']);
    $events = lockedSpaceIn($community, ['type' => KnowiiSpaceType::Events, 'name' => 'Paid events']);
    $paid = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->firstOrFail();
    $insider = lockedInsider($community);

    // The member wrote a post while in the group, then lost the access
    $paid->members()->attach($member);
    $own = app(CreatesPosts::class)->create(User::query()->findOrFail($member->id), $talk->fresh() ?? $talk, ['title' => 'My question', 'body' => 'Who can help?']);
    $paid->members()->detach($member);
    $count = fn (): array => $this->actingAs(lockedReader($member))->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->json('data');
    $before = $count();

    $writer = User::query()->findOrFail($insider->id);
    app(CreatesComments::class)->create($writer, $own->fresh() ?? $own, ['body' => 'A reply for @'.$member->username, 'parent_cuid' => null]);
    app(CreatesPosts::class)->create($writer, $talk->fresh() ?? $talk, ['title' => 'News', 'body' => 'Hello @'.$member->username.' and @'.$this->c['owner']->username]);
    app(CreatesEvents::class)->create(User::query()->findOrFail($this->c['owner']->id), $events->fresh() ?? $events, [
        'title' => 'Paid workshop',
        'body' => 'Bring your questions',
        'starts_at' => now('Europe/Brussels')->addWeek()->startOfHour()->toIso8601String(),
        'ends_at' => now('Europe/Brussels')->addWeek()->startOfHour()->addHour()->toIso8601String(),
        'time_zone' => 'Europe/Brussels',
        'state' => 'published',
    ]);

    expect(Notification::query()->where('user_id', $member->id)->count())->toBe(0)
        ->and($count())->toBe($before)
        // The control: the owner, who reads the space, is told of the mention
        ->and(Notification::query()->where('user_id', $this->c['owner']->id)->count())->toBeGreaterThan(0);
});

test('row 13: the "Catch up" card holds nothing of a locked space', function () {
    $community = $this->c['community'];
    $member = $this->c['member'];
    $insider = lockedInsider($community);
    $news = lockedSpaceIn($community, ['name' => 'Paid news', 'posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
    $paid = AccessGroup::query()->where('community_id', $community->id)->where('name', 'Paid members')->firstOrFail();
    $owner = $this->c['owner'];

    // A thread that the member followed while in the group, then the member lost the access
    $paid->members()->attach($member);
    $thread = Post::factory()->inSpace($news)->create(['author_id' => $owner->id, 'title' => 'Paid thread']);
    NotificationFollow::query()->create(['user_id' => $member->id, 'community_id' => $community->id, 'post_id' => $thread->id, 'state' => 'following', 'reason' => 'manual']);
    $paid->members()->detach($member);
    Comment::factory()->onPost($thread)->create(['author_id' => $owner->id, 'body' => 'A new answer']);
    Post::factory()->inSpace($news)->create(['author_id' => $owner->id, 'title' => 'Paid announcement']);

    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]).'?since='.now()->subDays(10)->toDateString();
    $locked = $this->actingAs(lockedReader($member))->getJson($path)->assertOk()->json('data');
    $news->update(['show_locked' => false]);
    $hidden = $this->actingAs(lockedReader($member))->getJson($path)->assertOk()->json('data');

    expect($locked)->toBe($hidden)
        ->and((string) json_encode($locked))->not->toContain('Paid')->not->toContain($news->cuid);

    // The control: a member of the group gets the announcement
    expect((string) json_encode($this->actingAs(lockedReader($insider))->getJson($path)->assertOk()->json('data')))->toContain('Paid announcement');
});

test('row 15: the notification levels of the member do not list a locked space', function () {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community, ['name' => 'Paid talk']);
    $insider = lockedInsider($community);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_NOTIFICATION_LEVELS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);

    expect((string) $this->actingAs(lockedReader($this->c['member']))->getJson($path)->assertOk()->getContent())->not->toContain($space->cuid)->not->toContain('Paid talk')
        ->and((string) $this->actingAs(lockedReader($insider))->getJson($path)->assertOk()->getContent())->toContain($space->cuid);
});

test('row 16: an event of a locked events space stays out of "Next events", the events of the community and "Your events"', function () {
    $community = $this->c['community'];
    $events = lockedSpaceIn($community, ['type' => KnowiiSpaceType::Events, 'name' => 'Paid events']);
    $event = EventModel::factory()->inSpace($events)->hostedBy($this->c['owner'])->create(['title' => 'Paid workshop']);
    // The answer of the member from before the loss of access
    EventAnswer::factory()->to($event)->of($this->c['member'])->yes()->create();
    $insider = lockedInsider($community);

    $reads = function (User $user) use ($community): string {
        $home = lockedInertiaPage(lockedPage($user, '/community/'.$community->slug, 'inertia')->assertOk())['props']['nextEvents'];
        $list = $this->actingAs(lockedReader($user))->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]))->assertOk()->json('data');
        $mine = $this->actingAs(lockedReader($user))->getJson(ApiRoutes::path(ApiRoutes::USER_EVENTS))->assertOk()->json('data');

        return (string) json_encode([$home, $list, $mine]);
    };

    expect($reads($this->c['member']))->not->toContain($event->cuid)->not->toContain('Paid workshop')
        ->and($reads($insider))->toContain($event->cuid);
});

test('row 17: the member directory and the member pages are the same with a locked space', function () {
    $community = $this->c['community'];
    $space = lockedSpaceIn($community);
    $insider = lockedInsider($community);

    $read = function () use ($community, $insider): array {
        $directory = $this->actingAs(lockedReader($this->c['member']))->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]))->assertOk()->json('data');
        $page = lockedInertiaPage(lockedPage($this->c['member'], '/community/'.$community->slug.'/member/'.$insider->username, 'inertia')->assertOk())['props'];
        // The navigation is the only prop that changes (row 1)
        unset($page['spaceGroups']);

        return [$directory, $page];
    };

    $shown = $read();
    $space->update(['show_locked' => false]);

    expect($shown)->toBe($read());
});

test('row 25: a moderator who manages the spaces outside the groups sees the space locked in the navigation, never in the space editor', function () {
    $community = $this->c['community'];
    $community->update(['moderator_permissions' => [...$community->moderatorPermissions(), 'manage_spaces' => true]]);
    $space = lockedSpaceIn($community);
    $moderator = $this->c['moderator'];

    $settings = lockedInertiaPage(lockedPage($moderator, '/community/'.$community->slug.'/settings', 'inertia')->assertOk())['props'];
    $home = lockedInertiaPage(lockedPage($moderator, '/community/'.$community->slug, 'inertia')->assertOk())['props'];

    expect(lockedNavigationOf($settings))->not->toHaveKey($space->cuid)
        ->and(lockedNavigationOf($home)[$space->cuid]['locked'] ?? null)->toBeTrue();
});

test('row 14: a locked entry has no dot, no count and no level, also with new content and unread messages', function () {
    $community = $this->c['community'];
    $chat = lockedSpaceIn($community, ['type' => KnowiiSpaceType::Chat, 'name' => 'Paid chat']);
    $talk = lockedSpaceIn($community, ['name' => 'Paid talk']);
    $insider = lockedInsider($community);
    ChatMessage::factory()->inSpace($chat)->create(['author_id' => $insider->id]);
    Post::factory()->inSpace($talk)->create(['author_id' => $insider->id]);
    DB::table('spaces')->whereIn('id', [$chat->id, $talk->id])->update(['last_content_at' => now()]);

    $entries = lockedEntriesOf($this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community, '?include=locked'))->assertOk()->json('data'));

    foreach ([$chat, $talk] as $space) {
        expect(array_keys($entries[$space->cuid] ?? []))->toBe(LOCKED_SPACE_KEYS);
    }
    // The control: the member of the group gets the count and the dot
    $own = lockedEntriesOf($this->actingAs(lockedReader($insider))->getJson(lockedSpaceGroupsPath($community, '?include=locked'))->assertOk()->json('data'));
    expect($own[$chat->cuid])->toHaveKey('unread_count')
        ->and($own[$talk->cuid])->toHaveKey('has_new');
});

test('row 31: no marker of a locked space reaches the member through the navigation of a page or of the API', function () {
    lockedPagesSetUp($this);
    $community = $this->c['community'];
    $open = lockedOpenSpaces($community, $this->c['owner']);
    foreach ($this->spaces as $kind => $space) {
        DB::table('spaces')->where('id', $space->id)->update(['description' => 'MARKER-DESCRIPTION-'.$kind, 'last_content_at' => now()]);
    }
    DB::table('posts')->where('id', $this->post->id)->update(['title' => 'MARKER-POST']);
    DB::table('pages')->where('id', $this->page->id)->update(['title' => 'MARKER-PAGE']);
    DB::table('events')->where('id', $this->event->id)->update(['title' => 'MARKER-EVENT']);
    DB::table('access_groups')->where('community_id', $community->id)->update(['name' => 'MARKER-GROUP']);
    DB::table('users')->where('id', $this->insider->id)->update(['name' => 'MARKER-MEMBER']);
    $link = Space::factory()->inGroup($this->spaces['discussion']->spaceGroup)->create([
        'type' => KnowiiSpaceType::Link,
        'visibility' => KnowiiSpaceVisibility::Groups,
        'name' => 'Partner shop',
        'url' => 'https://MARKER-URL.example.com/offer',
        'description' => 'MARKER-DESCRIPTION-link',
        'show_locked' => true,
    ]);
    $link->accessGroups()->attach(AccessGroup::query()->where('community_id', $community->id)->firstOrFail());

    $answers = [];
    foreach (lockedCommunityPages($open) as $what => $url) {
        // The member page names the member of the group: the page of another member here
        $url = $what === 'a member page' ? '/community/'.$community->slug.'/member/'.$this->c['admin']->username : $url;
        foreach (['inertia', 'page'] as $how) {
            $answers["{$what} ({$how})"] = lockedPage($this->c['member'], $url, $how);
        }
    }
    $answers['the API'] = $this->actingAs(lockedReader($this->c['member']))->getJson(lockedSpaceGroupsPath($community, '?include=locked'))->assertOk();

    $found = [];
    foreach ($answers as $what => $response) {
        expect($response->getStatusCode())->toBeIn([200, 403], $what);
        $text = (string) $response->getContent().json_encode($response->headers->all());
        if (str_starts_with($what, 'the member list')) {
            // The directory lists every member of the community, the members of the group too (row 17)
            $text = str_replace('MARKER-MEMBER', '', $text);
        }
        if (preg_match_all('/MARKER-[A-Z]+/i', $text, $m) > 0) {
            $found[] = $what.': '.implode(', ', array_unique($m[0]));
        }
    }

    expect($found)->toBe([])
        // The locked link space is in the navigation, without its address
        ->and(lockedEntriesOf($answers['the API']->json('data')))->toHaveKey($link->cuid);

    // The control: the navigation of a member of the group holds the descriptions
    expect((string) lockedPage($this->insider, '/community/'.$community->slug, 'inertia')->assertOk()->getContent())->toContain('MARKER-DESCRIPTION-discussion');
});

test('a space that the reader reads says locked: false wherever it is serialized', function () {
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create();

    $this->actingAs(lockedReader($this->c['member']))
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $space->cuid]))
        ->assertOk()
        ->assertJsonPath('data.locked', false);
});

test('the navigation reads the same number of queries for one locked space and for six', function () {
    $community = $this->c['community'];
    lockedSpaceIn($community, ['name' => 'Paid 1']);
    $queries = function () use ($community): int {
        $member = User::query()->findOrFail($this->c['member']->id);
        $fresh = Community::query()->findOrFail($community->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        SpaceTree::forNavigation($fresh, $member, request());
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $one = $queries();
    foreach (range(2, 6) as $n) {
        lockedSpaceIn($community, ['name' => "Paid {$n}"]);
    }

    expect($queries())->toBe($one);
});

test('the lock page and the lock screen say to the reader that their access ended or starts later, and never name another group (#1452)', function () {
    lockedPagesSetUp($this);
    $community = $this->c['community'];
    $space = $this->spaces['course'];
    $member = $this->c['member'];
    $opening = $space->accessGroups()->firstOrFail();
    // Another group that opens the space, and a group that the member had and that does not open it
    $space->accessGroups()->attach(AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Secret team']));
    $other = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Book club']);
    $access = fn (): array => lockedInertiaPage(lockedPage($member, hiddenWeb($space->slug), 'inertia')->assertForbidden())['props']['access'];

    expect($access())->toBe([]);

    foreach ([$opening, $other] as $group) {
        AccessGroupMemberships::give($group, $member, AccessReason::manual($this->c['owner']->id)->until(now()->addDay()));
    }
    test()->travel(2)->days();
    test()->artisan('access:settle')->assertSuccessful();

    $lines = $access();
    expect($lines)->toHaveCount(1)
        ->and(array_keys($lines[0]))->toBe(['group', 'state', 'at'])
        ->and($lines[0]['group'])->toBe(['cuid' => $opening->cuid, 'name' => $opening->name])
        ->and($lines[0]['state'])->toBe('ended')
        ->and($this->actingAs(lockedReader($member))->getJson(lockedScreenPath($community, $space->cuid))->assertOk()->json('metadata.access'))->toBe($lines);

    AccessGroupMemberships::give($opening, $member, AccessReason::manual($this->c['owner']->id)->startingAt(now()->addDays(3)));
    expect($access()[0]['state'])->toBe('starts');
});
