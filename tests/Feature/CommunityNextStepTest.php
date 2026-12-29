<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InviteLink;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\CommunityNextStep;

// What the home of a community offers first (#1575): the server says it, because a person does not see every space

beforeEach(function () {
    $this->c = communityWithMembers();
});

/**
 * The next step on the home of the community, as this person gets it
 */
function nextStepOf(Community $community, User $reader): mixed
{
    $step = 'the page has no next step';
    test()->actingAs($reader)->get(route('communities.show', ['communitySlug' => $community->slug]))
        ->assertOk()
        ->assertInertia(function ($page) use (&$step) {
            $page->component('Communities/Show')->has('nextStep');
            $step = $page->toArray()['props']['nextStep'];
        });

    return $step;
}

test('a community without a space offers the first one to the people who manage the spaces', function (string $role, ?string $step) {
    expect(nextStepOf($this->c['community'], $this->c[$role]))->toBe($step);
})->with([
    'the owner' => ['owner', 'first_space'],
    'an admin' => ['admin', 'first_space'],
    'a moderator without the right' => ['moderator', null],
    'a member' => ['member', null],
]);

test('a moderator who manages the spaces gets the first one too', function () {
    $this->c['community']->update(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), 'manage_spaces' => true]]);

    expect(nextStepOf($this->c['community'], $this->c['moderator']))->toBe('first_space');
});

test('a space that the reader does not see counts: nothing says that the community is empty', function () {
    $this->c['community']->update(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), 'manage_spaces' => true]]);
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    Space::factory()->inGroup($group)->create(['visibility' => KnowiiSpaceVisibility::Groups]);

    expect(nextStepOf($this->c['community'], $this->c['moderator']))->toBeNull()
        ->and(nextStepOf($this->c['community'], $this->c['owner']))->toBeNull();
});

test('a space group without a space is not a space', function () {
    SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);

    expect(nextStepOf($this->c['community'], $this->c['owner']))->toBe('first_space');
});

test('the owner of a personal community gets the first space, and nothing after it', function () {
    $owner = User::factory()->withUserProfile()->create();
    $personal = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    expect(nextStepOf($personal, $owner))->toBe('first_space');

    $this->actingAs($owner)->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, [ApiRoutes::PARAM_COMMUNITY => $personal->cuid]), [
        'name' => 'Notes', 'type' => 'pages', 'visibility' => 'members', 'posting_policy' => 'members',
    ])->assertCreated();

    expect(nextStepOf($personal, $owner))->toBeNull();
});

test('a reload of the other props of the home does not send the next step', function () {
    $this->actingAs($this->c['owner'])->get(route('communities.show', ['communitySlug' => $this->c['community']->slug]))
        ->assertInertia(fn ($page) => $page->reloadOnly('nextEvents', fn ($page) => $page->has('nextEvents')->missing('nextStep'))
            ->reloadOnly('nextStep', fn ($page) => $page->where('nextStep', 'first_space')->missing('nextEvents')));
});

/**
 * A shared community with one space, and its owner as the only member
 */
function communityOfOne(): Community
{
    $owner = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create();

    return $community;
}

test('an owner who is alone in a community with a space gets the invitation', function () {
    $community = communityOfOne();
    expect(nextStepOf($community, $community->owner))->toBe('invite');

    $community->users()->attach($this->c['member']->id, ['role' => 'member']);
    expect(nextStepOf($community, $community->owner))->toBeNull()
        ->and(nextStepOf($community, $this->c['member']))->toBeNull();
});

test('the first space comes before the invitation', function () {
    $community = communityOfOne();
    $community->spaces()->delete();

    expect(nextStepOf($community, $community->owner))->toBe('first_space');
});

test('an invitation that waits is enough, an invitation that ended is not', function () {
    $community = communityOfOne();
    $community->communityInvitations()->create(['email' => 'new.person@example.com', 'role' => 'member']);
    expect(nextStepOf($community, $community->owner))->toBeNull();

    $this->travel(CommunityInvitation::VALIDITY_DAYS)->days();
    $this->travel(1)->minutes();
    expect(nextStepOf($community, $community->owner))->toBe('invite');
});

test('an invitation of another community does not count', function () {
    $community = communityOfOne();
    communityOfOne()->communityInvitations()->create(['email' => 'new.person@example.com', 'role' => 'member']);

    expect(nextStepOf($community, $community->owner))->toBe('invite');
});

test('a person who cannot invite gets no invitation step', function () {
    expect(CommunityNextStep::of(User::factory()->create(), communityOfOne()))->toBeNull();
});

test('an open invite link is enough, a link that lets nobody in is not', function (string $state, ?string $step) {
    $community = communityOfOne();
    $links = InviteLink::factory();
    match ($state) {
        'open' => $links->create(['community_id' => $community->id]),
        'open with an end and a maximum' => $links->create(['community_id' => $community->id, 'expires_at' => now()->addDay(), 'max_uses' => 2]),
        'off' => $links->off()->create(['community_id' => $community->id]),
        'ended' => $links->ended()->create(['community_id' => $community->id]),
        'full' => $links->full()->create(['community_id' => $community->id]),
        'of another community' => $links->create(),
    };

    expect(nextStepOf($community, $community->owner))->toBe($step);
})->with([
    ['open', null],
    ['open with an end and a maximum', null],
    ['off', 'invite'],
    ['ended', 'invite'],
    ['full', 'invite'],
    ['of another community', 'invite'],
]);
