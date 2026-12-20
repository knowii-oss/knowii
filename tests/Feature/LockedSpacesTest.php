<?php

use App\ApiRoutes;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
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
        ->assertExactJsonStructure(['category', 'type', 'message', 'data' => ['space' => LOCKED_SPACE_KEYS, 'title', 'body_html', 'image', 'ways_in']])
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

    // The navigation is the one of today: the spaces that the member reads, never the locked one
    $navigation = collect($props['spaceGroups'])->flatMap(fn (array $group): array => $group['spaces'] ?? [])->pluck('cuid')->all();
    expect($navigation)->not->toContain($space->cuid);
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
