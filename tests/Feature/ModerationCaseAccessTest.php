<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ModerationCases;
use Illuminate\Support\Facades\Gate;

/*
 * Who reads a moderation case (#1394, slice R2a of the reports design, section 5): a person with "delete content" who
 * ranks above the author of the case, and, for an item of a space, who reads the space. The rule is written twice, in
 * ModerationCasePolicy::view and in ModerationCase::scopeDecidableBy (the queue and its count): each test checks both, and
 * the deciders of a case, against the same expected readers.
 */

const MCA_READERS = ['owner', 'admin', 'moderator', 'member', 'outsider'];

beforeEach(function () {
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    // A second admin and a second moderator: a person of the same rank as the reader
    foreach (['otherAdmin' => KnowiiCommunityMemberRole::Admin, 'otherModerator' => KnowiiCommunityMemberRole::Moderator] as $key => $role) {
        $this->c[$key] = User::factory()->withUserProfile()->create();
        $community->users()->attach($this->c[$key], ['role' => $role]);
    }
    $this->group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
});

/**
 * An open case on a post of the given author in the space of the test (or the given space)
 */
function mcaCaseOn(?User $author, ?Space $space = null): ModerationCase
{
    $post = Post::factory()->inSpace($space ?? test()->space)->create(['author_id' => $author?->id]);

    return ModerationCase::factory()->onPost($post)->create();
}

/**
 * The readers of the case, by name, read in four ways that must agree: the policy, the queue, the count of the queue and
 * the deciders of the case
 *
 * @return list<string>
 */
function mcaReadersOf(ModerationCase $case): array
{
    $c = test()->c;
    $community = Community::query()->findOrFail($case->community_id);
    $case = ModerationCase::query()->findOrFail($case->id);
    $deciders = array_map(static fn (User $user): int => $user->id, ModerationCases::decidersOf($case));
    $readers = [];
    foreach (MCA_READERS as $name) {
        $user = User::query()->findOrFail($c[$name]->id);
        $byPolicy = Gate::forUser($user)->allows('view', $case);
        $inQueue = ModerationCase::query()->decidableBy($user, $community)->whereKey($case->id)->exists();
        $count = ModerationCase::query()->decidableBy($user, $community)->count();
        $isDecider = in_array($user->id, $deciders, true);

        expect($inQueue)->toBe($byPolicy, "{$name}: the queue and the policy disagree")
            ->and($isDecider)->toBe($byPolicy, "{$name}: the deciders and the policy disagree")
            ->and($count)->toBe(ModerationCase::query()->where('community_id', $community->id)->with(['community', 'author', 'space.community'])->get()->filter(static fn (ModerationCase $one): bool => Gate::forUser($user)->allows('view', $one))->count(), "{$name}: the count and the policy disagree");
        if ($byPolicy) {
            $readers[] = $name;
        }
    }

    return $readers;
}

test('the rank matrix: each person of the team reads the cases of the authors of a lower rank, and nobody reads a case about the owner', function (Closure $author, array $readers) {
    $case = mcaCaseOn($author());

    expect(mcaReadersOf($case))->toBe($readers);
})->with([
    'the owner (after a transfer of the ownership)' => [fn () => test()->c['owner'], []],
    'an admin' => [fn () => test()->c['otherAdmin'], ['owner']],
    'a moderator' => [fn () => test()->c['otherModerator'], ['owner', 'admin']],
    'a member' => [fn () => test()->c['member'], ['owner', 'admin', 'moderator']],
    'a deleted account' => [fn () => null, ['owner', 'admin', 'moderator']],
]);

test('a former member has the rank of a person who is not a member', function () {
    $author = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($author, ['role' => KnowiiCommunityMemberRole::Admin]);
    $case = mcaCaseOn($author);
    expect(mcaReadersOf($case))->toBe(['owner']);

    $this->c['community']->users()->detach($author);

    expect(mcaReadersOf($case))->toBe(['owner', 'admin', 'moderator']);
});

test('nobody reads a case about themself', function () {
    expect(mcaReadersOf(mcaCaseOn($this->c['admin'])))->toBe(['owner'])
        ->and(mcaReadersOf(mcaCaseOn($this->c['moderator'])))->toBe(['owner', 'admin']);
});

test('a moderator without "delete content" reads no case and has no queue', function () {
    $community = $this->c['community'];
    $community->update(['moderator_permissions' => [...$community->moderatorPermissions(), KnowiiModeratorPermission::DeleteContent->value => false]]);
    $case = mcaCaseOn($this->c['member']);

    expect(mcaReadersOf($case))->toBe(['owner', 'admin'])
        ->and(Gate::forUser($this->c['moderator'])->allows('viewAny', [ModerationCase::class, $community->fresh()]))->toBeFalse()
        ->and(Gate::forUser($this->c['admin'])->allows('viewAny', [ModerationCase::class, $community->fresh()]))->toBeTrue();
});

test('the rank is read at each request: the case moves when the role of its author changes', function () {
    $author = $this->c['member'];
    $case = mcaCaseOn($author);

    $this->c['community']->users()->updateExistingPivot($author->id, ['role' => KnowiiCommunityMemberRole::Moderator->value]);
    expect(mcaReadersOf($case))->toBe(['owner', 'admin']);

    $this->c['community']->users()->updateExistingPivot($author->id, ['role' => KnowiiCommunityMemberRole::Admin->value]);
    expect(mcaReadersOf($case))->toBe(['owner']);
});

test('a case of a groups space goes to the moderators who read the space; the owner and the admins read every space', function () {
    $community = $this->c['community'];
    $groups = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $accessGroup = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Buyers']);
    $groups->accessGroups()->attach($accessGroup);
    $case = mcaCaseOn($this->c['member'], $groups);

    expect(mcaReadersOf($case))->toBe(['owner', 'admin']);

    $accessGroup->members()->attach($this->c['moderator']);

    expect(mcaReadersOf($case))->toBe(['owner', 'admin', 'moderator']);
});

test('a case about a profile has no space: the rank decides', function () {
    $case = ModerationCase::factory()->onProfile($this->c['member'], $this->c['community'])->create();

    expect(mcaReadersOf($case))->toBe(['owner', 'admin', 'moderator']);
});

test('a case of an item whose space is gone goes to the owner and the admins only', function () {
    $case = mcaCaseOn($this->c['member']);
    $case->forceFill(['post_id' => null, 'space_id' => null])->save();

    expect(mcaReadersOf($case))->toBe(['owner', 'admin']);
});

test('the queue of a community never holds a case of another community', function () {
    $other = communityWithMembers();
    $other['community']->users()->attach($this->c['moderator'], ['role' => KnowiiCommunityMemberRole::Moderator]);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $theirs = ModerationCase::factory()->onPost(Post::factory()->inSpace($space)->create(['author_id' => $other['member']->id]))->create();
    $ours = mcaCaseOn($this->c['member']);

    expect(ModerationCase::query()->decidableBy($this->c['moderator'], $this->c['community'])->pluck('id')->all())->toBe([$ours->id])
        ->and(Gate::forUser($this->c['moderator'])->allows('view', $theirs))->toBeTrue()
        ->and(ModerationCase::query()->decidableBy($this->c['admin'], $this->c['community'])->whereKey($theirs->id)->exists())->toBeFalse();
});
