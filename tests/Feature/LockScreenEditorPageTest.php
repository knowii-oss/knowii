<?php

use App\Actions\Spaces\UpdateSpaceLockScreen;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/*
 * The lock screen editor (#1421, ADR 0082, design 6.4): the page `lock-screens.edit`. The people who write the lock screen
 * (`SpacePolicy::manageLockScreen`: the people who manage the spaces and read the space) get the editor. The access to the
 * space comes first: every other reader gets the answer of the space page for them. The rules that every page under a
 * space follows (the same answer for a space that the reader cannot read and for a space that does not exist, the lock
 * page for a member who sees the space locked) are in SpaceRoutesAnswerTheSameTest, the matrix of the hidden spaces
 * (tests/Pest.php, "web: the form of the lock screen") and LockedSpacesTest.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
});

/**
 * A space of the access group "Paid members", with a lock screen. Nobody of the fixture is in the group
 *
 * @param  array<string, mixed>  $attributes
 */
function editorSpaceIn(Community $community, array $attributes = []): Space
{
    $group = AccessGroup::query()->firstOrCreate(['community_id' => $community->id, 'name' => 'Paid members']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))
        ->create(['type' => KnowiiSpaceType::Course, 'name' => 'Advanced course', 'visibility' => KnowiiSpaceVisibility::Groups, ...$attributes]);
    $space->accessGroups()->attach($group);

    return $space;
}

/**
 * The editor of a space, as an Inertia visit, in a new browser
 */
function editorVisit(?User $user, Space $space): TestResponse
{
    newBrowser();
    $test = $user === null ? test() : test()->actingAs(User::query()->findOrFail($user->id));

    return $test->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
    ])->get(route('lock-screens.edit', ['communitySlug' => $space->community->slug, 'spaceSlug' => $space->slug]));
}

/**
 * @return array{component: string, props: array<string, mixed>}
 */
function editorPage(TestResponse $response): array
{
    /** @var array{component: string, props: array<string, mixed>} $page */
    $page = json_decode((string) $response->getContent(), true);

    return $page;
}

/**
 * The props of a page without the props that every page shares, in the order of the alphabet
 *
 * @param  array<string, mixed>  $props
 * @return list<string>
 */
function editorOwnProps(array $props): array
{
    $shared = [...array_keys(app(HandleInertiaRequests::class)->share(Request::create('/'))), ...array_keys(Inertia::getShared())];
    $own = array_values(array_diff(array_keys($props), $shared));
    sort($own);

    return $own;
}

function editorGiveSpacesToModerators(Community $community): void
{
    $community->update(['moderator_permissions' => [...$community->moderatorPermissions(), 'manage_spaces' => true]]);
}

test('the people who write the lock screen get the editor, with the lock screen as its writers read it', function (string $who) {
    $community = $this->c['community'];
    editorGiveSpacesToModerators($community);
    $space = editorSpaceIn($community);
    if ($who === 'moderator') {
        // A moderator who manages the spaces writes the lock screen of a space that they read (#1325)
        AccessGroup::query()->where('community_id', $community->id)->firstOrFail()->members()->attach($this->c['moderator']);
    }
    app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh() ?? $space, [
        'show_locked' => true,
        'title' => 'Join the advanced course',
        'body' => 'Six **weeks**.',
        'ways_in' => [['name' => 'Buy the course', 'text' => '', 'url' => 'https://shop.example.com/course']],
    ]);

    $page = editorPage(editorVisit($this->c[$who], $space)->assertOk());

    expect($page['component'])->toBe('Spaces/LockScreenEditor')
        ->and(editorOwnProps($page['props']))->toBe(['canShowLocked', 'community', 'lockScreen', 'space', 'spaceGroups'])
        ->and(array_keys($page['props']['lockScreen']))->toBe(['space', 'title', 'body_html', 'image', 'ways_in', 'body', 'image_upload_cuid', 'show_locked', 'updated_at'])
        ->and($page['props']['space']['cuid'])->toBe($space->cuid)
        ->and($page['props']['space']['show_locked'])->toBeTrue()
        ->and($page['props']['lockScreen']['body'])->toBe('Six **weeks**.')
        ->and($page['props']['lockScreen']['show_locked'])->toBeTrue()
        ->and($page['props']['lockScreen'])->toHaveKeys(['image_upload_cuid', 'updated_at'])
        ->and($page['props']['lockScreen']['ways_in'])->toBe([['name' => 'Buy the course', 'text' => '', 'url' => 'https://shop.example.com/course']])
        ->and($page['props']['canShowLocked'])->toBeTrue();
})->with(['owner', 'admin', 'moderator']);

test('a space without a lock screen gives an empty editor: the name as the title, no text, no way in, the switch off', function () {
    $space = editorSpaceIn($this->c['community']);

    $lockScreen = editorPage(editorVisit($this->c['owner'], $space)->assertOk())['props']['lockScreen'];

    expect($lockScreen['title'])->toBe('Advanced course')
        ->and($lockScreen['body'])->toBe('')
        ->and($lockScreen['ways_in'])->toBe([])
        ->and($lockScreen['image'])->toBeNull()
        ->and($lockScreen['show_locked'])->toBeFalse()
        ->and($lockScreen['updated_at'])->toBeNull();
});

test('a moderator who manages the spaces and cannot read the space gets the lock page when it shows locked, else the refusal of today', function () {
    $community = $this->c['community'];
    editorGiveSpacesToModerators($community);
    $space = editorSpaceIn($community, ['show_locked' => true]);

    $locked = editorPage(editorVisit($this->c['moderator'], $space)->assertForbidden());
    expect($locked['component'])->toBe('Spaces/Locked')
        ->and($locked['props'])->not->toHaveKey('canShowLocked')
        ->and($locked['props']['lockScreen'])->not->toHaveKey('body');

    $space->update(['show_locked' => false]);
    $response = editorVisit($this->c['moderator'], $space)->assertForbidden();
    expect((string) $response->getContent())->not->toContain('Spaces/LockScreenEditor')->not->toContain('Spaces/Locked');
});

test('a member who reads the space and does not manage the spaces gets 403, and nothing of the lock screen', function () {
    $community = $this->c['community'];
    $space = editorSpaceIn($community);
    app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space->fresh() ?? $space, ['show_locked' => true, 'body' => 'SOURCE-MARKER']);
    AccessGroup::query()->where('community_id', $community->id)->firstOrFail()->members()->attach($this->c['member']);

    $response = editorVisit($this->c['member'], $space)->assertForbidden();

    expect((string) $response->getContent())->not->toContain('SOURCE-MARKER')->not->toContain('Spaces/LockScreenEditor');
    // A moderator who reads it, without the right to manage the spaces: the same
    AccessGroup::query()->where('community_id', $community->id)->firstOrFail()->members()->attach($this->c['moderator']);
    expect((string) editorVisit($this->c['moderator'], $space)->assertForbidden()->getContent())->not->toContain('SOURCE-MARKER');
});

test('a space that cannot show locked gets the editor without the switch: the text is a draft', function (string $case) {
    $community = $this->c['community'];
    if ($case === 'a space of a personal community') {
        $community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    }
    $space = $case === 'a space for every member'
        ? Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => KnowiiSpaceVisibility::Members])
        : editorSpaceIn($community);

    $page = editorPage(editorVisit($this->c['owner'], $space)->assertOk());

    expect($page['component'])->toBe('Spaces/LockScreenEditor')
        ->and($page['props']['canShowLocked'])->toBeFalse();
})->with(['a space for every member', 'a space of a personal community']);

test('the switch is offered by the same rule that the save applies', function (KnowiiSpaceVisibility $visibility, KnowiiCommunityVisibility $communityVisibility) {
    $community = $this->c['community'];
    $community->update(['visibility' => $communityVisibility]);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => $visibility]);
    $space->accessGroups()->attach(AccessGroup::query()->firstOrCreate(['community_id' => $community->id, 'name' => 'Paid members']));
    $space = $space->fresh() ?? $space;

    $saved = true;
    try {
        app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $space, ['show_locked' => true]);
    } catch (ValidationException) {
        $saved = false;
    }

    expect(UpdateSpaceLockScreen::switchAllowed($space))->toBe($saved);
})->with([
    'groups, private' => [KnowiiSpaceVisibility::Groups, KnowiiCommunityVisibility::Private],
    'groups, public' => [KnowiiSpaceVisibility::Groups, KnowiiCommunityVisibility::Public],
    'groups, personal' => [KnowiiSpaceVisibility::Groups, KnowiiCommunityVisibility::Personal],
    'members, private' => [KnowiiSpaceVisibility::Members, KnowiiCommunityVisibility::Private],
    'public, public' => [KnowiiSpaceVisibility::Public, KnowiiCommunityVisibility::Public],
]);

test('the editor writes no visit of the space', function () {
    $space = editorSpaceIn($this->c['community']);
    $visits = DB::table('space_visits')->count();

    editorVisit($this->c['owner'], $space)->assertOk();

    expect(DB::table('space_visits')->count())->toBe($visits);
});

test('a space that does not exist answers 404 to its writers, and a visitor goes to the sign-in page', function () {
    $space = editorSpaceIn($this->c['community']);
    $missing = (new Space)->forceFill(['slug' => 'nothing-has-this-name', 'community_id' => $space->community_id])->setRelation('community', $space->community);

    editorVisit($this->c['owner'], $missing)->assertNotFound();
    editorVisit(null, $space)->assertRedirect(route('login'));
});
