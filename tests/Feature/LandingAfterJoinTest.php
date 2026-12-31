<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Enums\KnowiiApiResponseType;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Http\Controllers\Inertia\CommunityInvitationController;
use App\Http\Controllers\Inertia\InviteLinkController;
use App\Models\AccessGroup;
use App\Models\AccessGroupRule;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InviteLink;
use App\Models\Post;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Landing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

/*
 * The page after a join (#1398, ADR 0083, design 3.11): the page that the person opened, when the member now reads its
 * space; else the landing space, when the member reads it; else the community home. Never a page without access and
 * never a lock page.
 */

const AFTER_JOIN_HOME = '/community/harbour-of-joins';
const AFTER_JOIN_WELCOME = '/community/harbour-of-joins/space/welcome';
const AFTER_JOIN_MEMBERS_POST = '/community/harbour-of-joins/space/members-talk/post/hello-members';
const AFTER_JOIN_PUBLIC_POST = '/community/harbour-of-joins/space/open-talk/post/hello-everyone';
const AFTER_JOIN_GROUPS_POST = '/community/harbour-of-joins/space/paid-room/post/hello-buyers';

beforeEach(function () {
    Event::fake([CommunityMembersChanged::class]);

    $c = communityWithMembers();
    $community = $c['community'];
    $community->forceFill(['name' => 'Harbour Of Joins', 'slug' => 'harbour-of-joins', 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $group = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Main']);

    $this->c = $c;
    $this->community = $community;
    $this->spaceGroup = $group;
    $this->space = fn (string $slug, KnowiiSpaceVisibility $visibility, array $attributes = []): Space => Space::factory()->inGroup($group)
        ->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => $visibility, 'name' => ucfirst(str_replace('-', ' ', $slug)), 'slug' => $slug, ...$attributes]);

    $members = ($this->space)('members-talk', KnowiiSpaceVisibility::Members);
    Post::factory()->inSpace($members)->create(['author_id' => $c['member']->id, 'title' => 'Hello members', 'slug' => 'hello-members']);
    $public = ($this->space)('open-talk', KnowiiSpaceVisibility::Public);
    Post::factory()->inSpace($public)->create(['author_id' => $c['member']->id, 'title' => 'Hello everyone', 'slug' => 'hello-everyone']);
    $this->paid = ($this->space)('paid-room', KnowiiSpaceVisibility::Groups);
    Post::factory()->inSpace($this->paid)->create(['author_id' => $c['member']->id, 'title' => 'Hello buyers', 'slug' => 'hello-buyers']);

    $this->person = User::factory()->withUserProfile()->create();
});

/**
 * An access group of the community of the test, marked for every new member or not
 */
function afterJoinGroup(string $name, bool $marked): AccessGroup
{
    return AccessGroup::query()->create(['community_id' => test()->community->id, 'name' => $name, 'for_new_members' => $marked]);
}

/**
 * The landing space of the community of the test
 */
function afterJoinLandAt(Space $space): void
{
    test()->community->forceFill(['landing_space_id' => $space->id])->save();
}

/**
 * The person joins the community of the test by one of the three joins, as a member
 */
function afterJoinBy(string $way, User $person): void
{
    $community = test()->community;
    match ($way) {
        'an open join' => app(JoinsCommunities::class)->join($person, $community),
        'an invitation' => app(AcceptsCommunityInvitations::class)->accept($person, $community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Member])),
        'an invite link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($person, InviteLink::factory()->create(['community_id' => $community->id])->token),
    };
}

/**
 * The page after the join of the person of the test, read from a fresh model of the community
 */
function afterJoinTarget(User $member, ?string $from = null): string
{
    return Landing::afterJoin($member, Community::query()->findOrFail(test()->community->id), $from);
}

test('without a landing space, a new member goes to the community home', function () {
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_HOME);
});

test('a new member goes to the landing space that they read', function (KnowiiSpaceVisibility $visibility) {
    afterJoinLandAt(($this->space)('welcome', $visibility));
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_WELCOME);
})->with([
    'a members space' => [KnowiiSpaceVisibility::Members],
    'a public space' => [KnowiiSpaceVisibility::Public],
]);

test('a landing space that the member cannot read gives the community home', function (string $case) {
    $welcome = match ($case) {
        'a groups space that no mark opens' => ($this->space)('welcome', KnowiiSpaceVisibility::Groups),
        'a groups space that the member sees locked' => ($this->space)('welcome', KnowiiSpaceVisibility::Groups, ['show_locked' => true]),
        'a link space stored by hand' => ($this->space)('welcome', KnowiiSpaceVisibility::Members, ['type' => KnowiiSpaceType::Link, 'url' => 'https://example.com/']),
        'a space that only an entitlement rule opens' => (function () {
            $space = ($this->space)('welcome', KnowiiSpaceVisibility::Groups);
            $paid = afterJoinGroup('Paid', false);
            AccessGroupRule::query()->create(['access_group_id' => $paid->id, 'entitlement_key' => 'example.paid']);
            $space->accessGroups()->attach($paid);

            return $space;
        })(),
    };
    if ($case === 'a groups space that no mark opens') {
        $welcome->accessGroups()->attach(afterJoinGroup('Staff', false));
    }
    afterJoinLandAt($welcome);
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_HOME);
})->with([
    'a groups space that no mark opens',
    'a groups space that the member sees locked',
    'a link space stored by hand',
    'a space that only an entitlement rule opens',
]);

test('a landing space of another community, stored by hand, gives the community home', function () {
    afterJoinOtherCommunity();
    $this->community->forceFill(['landing_space_id' => Space::query()->where('slug', 'far-talk')->sole()->id])->save();
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_HOME);
});

test('a deleted landing space gives the community home', function () {
    $welcome = ($this->space)('welcome', KnowiiSpaceVisibility::Members);
    afterJoinLandAt($welcome);
    $welcome->delete();
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_HOME);
});

test('a landing space that only a marked group opens is the target, also when the groups of the account were loaded before the join', function (string $way) {
    $welcome = ($this->space)('welcome', KnowiiSpaceVisibility::Groups);
    $welcome->accessGroups()->attach(afterJoinGroup('Free tier', true));
    afterJoinLandAt($welcome);

    // The groups of this request, read before the join: none
    expect($this->person->accessGroups)->toBeEmpty();

    afterJoinBy($way, $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_WELCOME);
})->with(['an open join', 'an invitation', 'an invite link']);

test('after a join, the account holds the groups and the membership that the join gave', function (string $way) {
    afterJoinGroup('Free tier', true);
    expect($this->person->accessGroups)->toBeEmpty()
        ->and($this->person->belongsToCommunity($this->community))->toBeFalse();

    afterJoinBy($way, $this->person);

    expect($this->person->accessGroups->pluck('name')->all())->toBe(['Free tier'])
        ->and($this->person->belongsToCommunity($this->community))->toBeTrue();
})->with(['an open join', 'an invitation', 'an invite link']);

test('the page after a join reads the groups and the memberships of the account again', function () {
    $staff = afterJoinGroup('Staff', false);
    $welcome = ($this->space)('welcome', KnowiiSpaceVisibility::Groups);
    $welcome->accessGroups()->attach($staff);
    afterJoinLandAt($welcome);
    afterJoinBy('an open join', $this->person);

    // The relations of this request are loaded, then a group comes by another way
    expect($this->person->accessGroups)->toBeEmpty();
    inGroup($staff, $this->person);

    expect(afterJoinTarget($this->person))->toBe(AFTER_JOIN_WELCOME);
});

test('an admin or a moderator invited to the community lands on a groups space only when they read it', function (KnowiiCommunityMemberRole $role, string $target) {
    $welcome = ($this->space)('welcome', KnowiiSpaceVisibility::Groups);
    $welcome->accessGroups()->attach(afterJoinGroup('Staff', false));
    afterJoinLandAt($welcome);
    app(AcceptsCommunityInvitations::class)->accept($this->person, $this->community->communityInvitations()->create(['email' => $this->person->email, 'role' => $role]));

    expect(afterJoinTarget($this->person))->toBe($target);
})->with([
    'an admin reads every space' => [KnowiiCommunityMemberRole::Admin, AFTER_JOIN_WELCOME],
    'a moderator needs a group' => [KnowiiCommunityMemberRole::Moderator, AFTER_JOIN_HOME],
]);

test('the page that the person opened is the target when the member now reads its space', function (string $from) {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, $from))->toBe($from);
})->with([
    'a post of a members space' => [AFTER_JOIN_MEMBERS_POST],
    'a public post' => [AFTER_JOIN_PUBLIC_POST],
    'a members space' => ['/community/harbour-of-joins/space/members-talk'],
]);

test('a page in a space that only a marked group opens is the target', function () {
    $this->paid->accessGroups()->attach(afterJoinGroup('Free tier', true));
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, AFTER_JOIN_GROUPS_POST))->toBe(AFTER_JOIN_GROUPS_POST);
});

test('a page that is not in a space of this community that the member reads gives the landing', function (string $from) {
    $this->paid->accessGroups()->attach(afterJoinGroup('Staff', false));
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    ($this->space)('useful-link', KnowiiSpaceVisibility::Members, ['type' => KnowiiSpaceType::Link, 'url' => 'https://example.com/']);
    $other = afterJoinOtherCommunity();
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, str_replace('{other}', $other, $from)))->toBe(AFTER_JOIN_WELCOME);
})->with([
    'a post of a groups space that no mark opens' => [AFTER_JOIN_GROUPS_POST],
    'a groups space that no mark opens' => ['/community/harbour-of-joins/space/paid-room'],
    'the community home' => [AFTER_JOIN_HOME],
    'the public page of the community, with a query' => [AFTER_JOIN_HOME.'?tab=about'],
    'the member list' => ['/community/harbour-of-joins/members'],
    'an unknown space' => ['/community/harbour-of-joins/space/nowhere/post/hello'],
    'a public post of another community' => ['/community/{other}/space/far-talk/post/far-away'],
    'the home of another community' => ['/community/{other}'],
    'a page of another community with the slug of a space of this one' => ['/community/{other}/space/members-talk/post/hello-members'],
    'a space of another community under the slug of this one' => ['/community/harbour-of-joins/space/far-talk/post/far-away'],
    'a link space that the member reads' => ['/community/harbour-of-joins/space/useful-link'],
    'the dashboard' => ['/dashboard'],
    'a slug with an upper case letter' => ['/community/harbour-of-joins/space/Members-talk/post/hello-members'],
    'a path that does not start with a slash' => ['community/harbour-of-joins/space/members-talk'],
    'an address of another scheme' => ['javascript:alert(1)'],
    'an empty text' => [''],
    'a text that is too long' => ['/community/harbour-of-joins/space/members-talk/post/'.str_repeat('a', Landing::MAX_LENGTH)],
]);

test('a link with a question to the search or to the members gives that page with the question, and nothing else of the link', function (string $page, string $address, string $question) {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    $from = AFTER_JOIN_HOME.'/'.$address;
    $this->actingAs($this->person)->get($from)->assertForbidden();

    $landing = $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => $from])->assertCreated()->json('metadata.landing');
    expect($landing)->toBe(AFTER_JOIN_HOME."/{$page}?query=".rawurlencode($question));

    $this->app['auth']->forgetGuards();
    $this->actingAs(User::query()->findOrFail($this->person->id))->get($landing)->assertOk()->assertInertia(fn ($props) => $props->where($page === 'search' ? 'search.query' : 'query', $question));
})->with([
    'the search' => ['search', 'search?query=atomic+notes', 'atomic notes'],
    'the search, with more in the address' => ['search', 'search?kind=posts&query=%C3%A9t%C3%A9&next=https://other.example#x', 'été'],
    'a question that looks like an address' => ['search', 'search?query='.rawurlencode('https://other.example:80/?a=b&c#d'), 'https://other.example:80/?a=b&c#d'],
    'the members' => ['members', 'members?query=ada&sort=name', 'ada'],
]);

test('a person who does not see the community never lands on an answer of its search', function () {
    expect(afterJoinTarget($this->person, AFTER_JOIN_HOME.'/search?query=ada'))->toBe(AFTER_JOIN_HOME);
});

test('a link without a question, or to a page that takes none, gives the landing', function (string $from) {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    $other = afterJoinOtherCommunity();
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, str_replace('{other}', $other, $from)))->toBe(AFTER_JOIN_WELCOME);
})->with([
    'no question' => [AFTER_JOIN_HOME.'/search'],
    'an empty question' => [AFTER_JOIN_HOME.'/search?query=+'],
    'a list' => [AFTER_JOIN_HOME.'/search?query[]=a'],
    'bytes that are no text' => [AFTER_JOIN_HOME.'/search?query=%FF'],
    'the search of another community' => ['/community/{other}/search?query=ada'],
    'the programs' => [AFTER_JOIN_HOME.'/programs?query=ada'],
]);

test('a page in a space that the member sees locked gives the landing, never the lock page', function () {
    $locked = ($this->space)('locked-room', KnowiiSpaceVisibility::Groups, ['show_locked' => true]);
    $locked->accessGroups()->attach(afterJoinGroup('Staff', false));
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, '/community/harbour-of-joins/space/locked-room'))->toBe(AFTER_JOIN_HOME);
});

test('a full address gives a path of this instance, never another host', function () {
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, 'https://elsewhere.example'.AFTER_JOIN_MEMBERS_POST))->toBe(AFTER_JOIN_MEMBERS_POST)
        ->and(afterJoinTarget($this->person, '//elsewhere.example'.AFTER_JOIN_MEMBERS_POST))->toBe(AFTER_JOIN_MEMBERS_POST);
});

/**
 * Another open community with a public post, whose member the person never becomes. Returns its slug
 */
function afterJoinOtherCommunity(): string
{
    $other = communityWithMembers()['community'];
    $other->forceFill(['slug' => 'far-harbour', 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $group = SpaceGroup::factory()->create(['community_id' => $other->id]);
    $space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public, 'slug' => 'far-talk']);
    Post::factory()->inSpace($space)->create(['title' => 'Far away', 'slug' => 'far-away']);

    return $other->slug;
}

// ---------------------------------------------------------------------------------------------------------------------
// The link of an invitation and the page of an invite link
// ---------------------------------------------------------------------------------------------------------------------

/**
 * An invitation of the person of the test, as a member; with the choice to be hidden that an import carries, or not
 */
function afterJoinInvitation(User $person, bool $hidden = false): CommunityInvitation
{
    $invitation = test()->community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Member]);
    $invitation->forceFill(['hidden_from_member_list' => $hidden])->save();

    return $invitation;
}

function afterJoinAcceptUrl(CommunityInvitation $invitation): string
{
    return URL::temporarySignedRoute('community-invitations.accept', $invitation->expiresAt(), ['invitation' => $invitation]);
}

/**
 * "Join" on the page of an invite link of the community of the test
 */
function afterJoinThroughTheLinkPage(User $person): TestResponse
{
    $link = InviteLink::factory()->create(['community_id' => test()->community->id]);

    return test()->actingAs($person)->withSession([InviteLinkController::SESSION_KEY => $link->token_hash])
        ->post(route('invite-links.join'), ['community' => test()->community->cuid]);
}

test('accepting an invitation tells whether the person became a member now', function () {
    $accepted = app(AcceptsCommunityInvitations::class)->accept($this->person, afterJoinInvitation($this->person));
    $again = app(AcceptsCommunityInvitations::class)->accept($this->person, afterJoinInvitation($this->person));

    expect($accepted->community->id)->toBe($this->community->id)
        ->and($accepted->joined)->toBeTrue()
        ->and($again->community->id)->toBe($this->community->id)
        ->and($again->joined)->toBeFalse();
});

test('the link of an invitation goes to the landing space with the welcome', function () {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));

    $this->actingAs($this->person)->get(afterJoinAcceptUrl(afterJoinInvitation($this->person)))
        ->assertRedirect(AFTER_JOIN_WELCOME)
        ->assertSessionHas('flash', ['banner' => 'Welcome to Harbour Of Joins', 'bannerStyle' => 'success']);
});

test('the link of an invitation that hid the person goes to the landing space with the welcome and the words of the hide', function () {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));

    $this->actingAs($this->person)->get(afterJoinAcceptUrl(afterJoinInvitation($this->person, true)))
        ->assertRedirect(AFTER_JOIN_WELCOME)
        ->assertSessionHas('flash.banner', 'Welcome to Harbour Of Joins. '.CommunityInvitationController::HIDDEN_FROM_MEMBER_LIST)
        ->assertSessionHas('flash.bannerSticky', true);
});

test('the link of an invitation goes to the community home when the member cannot read the landing space', function () {
    $welcome = ($this->space)('welcome', KnowiiSpaceVisibility::Groups);
    $welcome->accessGroups()->attach(afterJoinGroup('Staff', false));
    afterJoinLandAt($welcome);

    $this->actingAs($this->person)->get(afterJoinAcceptUrl(afterJoinInvitation($this->person)))
        ->assertRedirect(AFTER_JOIN_HOME)
        ->assertSessionHas('flash', ['banner' => 'Welcome to Harbour Of Joins', 'bannerStyle' => 'success']);
});

test('a member who accepts an invitation goes to the community home with the welcome, not to the landing space', function () {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    $member = $this->c['member'];

    $this->actingAs($member)->get(afterJoinAcceptUrl(afterJoinInvitation($member)))
        ->assertRedirect(AFTER_JOIN_HOME)
        ->assertSessionHas('flash', ['banner' => 'Welcome to Harbour Of Joins', 'bannerStyle' => 'success']);
});

test('the page of an invite link goes to the landing space with the welcome', function () {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));

    afterJoinThroughTheLinkPage($this->person)
        ->assertRedirect(AFTER_JOIN_WELCOME)
        ->assertSessionHas('flash', ['banner' => 'Welcome to Harbour Of Joins', 'bannerStyle' => 'success']);
});

test('the page of an invite link, for a person whom an invitation hid, goes to the landing space with the words of the hide', function () {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    afterJoinInvitation($this->person, true);

    afterJoinThroughTheLinkPage($this->person)
        ->assertRedirect(AFTER_JOIN_WELCOME)
        ->assertSessionHas('flash.banner', 'Welcome to Harbour Of Joins. '.CommunityInvitationController::HIDDEN_FROM_MEMBER_LIST)
        ->assertSessionHas('flash.bannerSticky', true);
});

test('the page of an invite link goes to the community home without a landing space', function () {
    afterJoinThroughTheLinkPage($this->person)->assertRedirect(AFTER_JOIN_HOME);
});

// ---------------------------------------------------------------------------------------------------------------------
// The API: `from` and `metadata.landing`
// ---------------------------------------------------------------------------------------------------------------------

function afterJoinOpenJoinPath(): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]);
}

test('the open join answers the page after the join', function (?string $from, string $landing) {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    $body = $from === null ? [] : ['from' => $from];

    $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), $body)
        ->assertCreated()
        ->assertJsonPath('metadata.landing', $landing)
        ->assertJsonPath('metadata.hidden_from_member_list', false);
})->with([
    'without from' => [null, AFTER_JOIN_WELCOME],
    'from the public page of the community' => [AFTER_JOIN_HOME, AFTER_JOIN_WELCOME],
    'from a public post' => [AFTER_JOIN_PUBLIC_POST, AFTER_JOIN_PUBLIC_POST],
    'from a post of a groups space that no mark opens' => [AFTER_JOIN_GROUPS_POST, AFTER_JOIN_WELCOME],
    'from a page of another community' => ['/community/far-harbour/space/members-talk/post/hello-members', AFTER_JOIN_WELCOME],
    'from a text that is not a page' => ['not a page', AFTER_JOIN_WELCOME],
]);

test('a person who opens a post of a members space gets the page without access, joins there, and the post is the page after the join', function () {
    $this->actingAs($this->person)->get(AFTER_JOIN_MEMBERS_POST)->assertForbidden();

    $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => AFTER_JOIN_MEMBERS_POST])
        ->assertCreated()
        ->assertJsonPath('metadata.landing', AFTER_JOIN_MEMBERS_POST);

    $this->actingAs($this->person)->get(AFTER_JOIN_MEMBERS_POST)->assertOk();
});

test('the open join refuses a from that is not a string or that is too long, and the person stays outside', function (mixed $from) {
    $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => $from])
        ->assertStatus(400)
        ->assertJsonPath('type', KnowiiApiResponseType::ValidationIssue->value)
        ->assertJsonStructure(['errors' => ['from']]);

    expect(User::query()->findOrFail($this->person->id)->belongsToCommunity($this->community))->toBeFalse();
})->with([
    'a list' => [[AFTER_JOIN_PUBLIC_POST]],
    'a number' => [42],
    'a boolean' => [true],
    'too long' => ['/'.str_repeat('a', Landing::MAX_LENGTH)],
]);

test('the open join takes a from of the longest length', function () {
    $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => '/'.str_repeat('a', Landing::MAX_LENGTH - 1)])
        ->assertCreated()
        ->assertJsonPath('metadata.landing', AFTER_JOIN_HOME);
});

test('the join through an invite link answers the page after the join', function (bool $withLanding) {
    if ($withLanding) {
        afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    }
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);

    // The join through an invite link starts with no item: it reads no page of the person
    $this->actingAs($this->person)
        ->postJson(ApiRoutes::path(ApiRoutes::INVITE_LINK_MEMBERSHIP, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]), ['from' => AFTER_JOIN_PUBLIC_POST])
        ->assertCreated()
        ->assertJsonPath('metadata.landing', $withLanding ? AFTER_JOIN_WELCOME : AFTER_JOIN_HOME);
})->with(['with a landing space' => true, 'without a landing space' => false]);

// ---------------------------------------------------------------------------------------------------------------------
// From a link to a program (#1883)
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A program of a community, at a fixed address
 */
function afterJoinProgram(string $state, string $slug = 'first-steps', ?Community $community = null): string
{
    $community ??= test()->community;
    $factory = $state === 'draft' ? Program::factory() : Program::factory()->{$state}();
    $factory->create(['community_id' => $community->id, 'title' => 'First steps', 'slug' => $slug]);

    return "/community/{$community->slug}/program/{$slug}";
}

test('a join from a link to a program answers the page of the program, which then opens', function (string $state) {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    $program = afterJoinProgram($state);
    $this->actingAs($this->person)->get($program)->assertForbidden();

    $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => $program])
        ->assertCreated()
        ->assertJsonPath('metadata.landing', $program);

    $this->app['auth']->forgetGuards();
    $this->actingAs(User::query()->findOrFail($this->person->id))->get($program)->assertOk()->assertInertia(fn ($page) => $page->component('Programs/Show'));
})->with(['published', 'archived']);

test('a join from a link to a program that the new member does not see answers the landing space, else the home, the same for each', function (bool $withLanding) {
    if ($withLanding) {
        afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    }
    $other = Community::query()->where('slug', afterJoinOtherCommunity())->sole();
    afterJoinProgram('published', 'near-steps');
    $links = [
        'a draft' => afterJoinProgram('draft'),
        'a program that does not exist' => '/community/harbour-of-joins/program/no-such-program',
        'a program of another community' => afterJoinProgram('published', 'far-steps', $other),
        'a program of another community under the slug of this one' => '/community/harbour-of-joins/program/far-steps',
        'a program of another community with the slug of one of this one' => afterJoinProgram('published', 'near-steps', $other),
        'the catalog' => '/community/harbour-of-joins/programs',
        'the editor' => '/community/harbour-of-joins/program/first-steps/edit',
        '"Continue"' => '/community/harbour-of-joins/program/first-steps/continue',
    ];

    foreach ($links as $case => $from) {
        $person = User::factory()->withUserProfile()->create();
        $answer = $this->actingAs($person)->postJson(afterJoinOpenJoinPath(), ['from' => $from])->assertCreated();
        expect($answer->json('metadata.landing'))->toBe($withLanding ? AFTER_JOIN_WELCOME : AFTER_JOIN_HOME, $case);
    }
})->with(['with a landing space' => true, 'without a landing space' => false]);

test('a member who presses "Join" again gets the refusal with the page to open, and nothing changes (#1883)', function (bool $open) {
    afterJoinLandAt(($this->space)('welcome', KnowiiSpaceVisibility::Members));
    $program = afterJoinProgram('published');
    $draft = afterJoinProgram('draft', 'far-steps');
    $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => $program])->assertCreated();
    $community = Community::query()->where('slug', 'harbour-of-joins')->sole();
    if (! $open) {
        $community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Invitation])->save();
    }
    $members = $community->users()->count();

    foreach ([[$program, $program], [$draft, AFTER_JOIN_WELCOME], [null, AFTER_JOIN_WELCOME]] as [$from, $landing]) {
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::query()->findOrFail($this->person->id))->postJson(afterJoinOpenJoinPath(), ['from' => $from])
            ->assertStatus(422)
            ->assertJsonPath('metadata', ['landing' => $landing]);
    }

    expect($community->users()->count())->toBe($members);
})->with(['an open community' => true, 'a community that is by invitation now' => false]);

test('a refusal of a person who is not a member names no page (#1883)', function () {
    $program = afterJoinProgram('published');
    $community = Community::query()->where('slug', 'harbour-of-joins')->sole();
    $community->joinBlocks()->create(['user_id' => $this->person->id]);

    $removed = $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => $program])->assertStatus(422);
    expect($removed->json('message'))->toBe('You cannot join this community by yourself. Ask the team for an invitation.')
        ->and($removed->json('metadata.landing'))->toBeNull();

    $community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Invitation])->save();
    $closed = $this->actingAs($this->person)->postJson(afterJoinOpenJoinPath(), ['from' => $program])->assertStatus(422);
    expect($closed->json('metadata.landing'))->toBeNull();
});

test('an address of another host that has the form of a program gives a path of this instance', function () {
    $program = afterJoinProgram('published');
    afterJoinBy('an open join', $this->person);

    expect(afterJoinTarget($this->person, 'https://elsewhere.example'.$program.'?next=//elsewhere.example#x'))->toBe($program)
        ->and(afterJoinTarget($this->person, '//elsewhere.example'.$program))->toBe($program);
});
