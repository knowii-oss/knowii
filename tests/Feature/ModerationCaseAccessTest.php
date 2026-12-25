<?php

use App\Contracts\Reports\ReportsContent;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ModerationCases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;

/*
 * Who reads a moderation case (#1394, slice R2a of the reports design, section 5): a person with "delete content" who
 * ranks above the author of the case, and, for an item of a space, who reads the space. The rule is written three times, in
 * ModerationCasePolicy::view, in ModerationCase::scopeDecidableBy (the queue and its count) and in
 * ModerationCases::deciderCuidsByCommunity (the live updates): each test checks all of them, and the deciders of a case,
 * against the same expected readers.
 */

const MCA_READERS = ['owner', 'admin', 'moderator', 'member', 'outsider'];

beforeEach(function () {
    Mail::fake();
    Event::fake([ModerationCasesChanged::class]);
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
 * The readers of the case, by name, read in five ways that must agree: the policy, the queue, the count of the queue, the
 * deciders of the case, and the deciders of many cases of many communities that the live updates read
 *
 * @return list<string>
 */
function mcaReadersOf(ModerationCase $case): array
{
    $c = test()->c;
    $community = Community::query()->findOrFail($case->community_id);
    $case = ModerationCase::query()->findOrFail($case->id);
    $deciders = array_map(static fn (User $user): int => $user->id, ModerationCases::decidersOf($case));
    // The database form of the deciders, which every live update of the queue reads, gives the same people
    $deciderCuids = array_map(static fn (User $user): string => $user->cuid, ModerationCases::decidersOf($case));
    expect(ModerationCases::deciderCuidsByCommunity([$case->id])[$community->cuid] ?? [])->toEqualCanonicalizing($deciderCuids);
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

test('a community that never set the moderator rights gives the moderators "delete content" by default, in every form of the rule', function () {
    $community = $this->c['community'];
    DB::table('communities')->where('id', $community->id)->update(['moderator_permissions' => '{}']);

    expect(mcaReadersOf(mcaCaseOn($this->c['member'])))->toBe(['owner', 'admin', 'moderator']);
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

test('each kind of a groups space, opened by a report, goes to the moderators who read the space, through the space or its space group', function (string $kind, bool $throughSpaceGroup) {
    $community = $this->c['community'];
    $accessGroup = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Buyers']);
    $author = User::factory()->withUserProfile()->create();
    $community->users()->attach($author, ['role' => KnowiiCommunityMemberRole::Member]);
    // The author and the reporter read the space; the moderator does not
    $accessGroup->members()->attach([$author->id, $this->c['member']->id]);
    $space = function (KnowiiSpaceType $type) use ($community, $accessGroup, $throughSpaceGroup): Space {
        $group = $throughSpaceGroup ? SpaceGroup::factory()->create(['community_id' => $community->id]) : $this->group;
        $space = Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Groups, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
        $throughSpaceGroup ? $group->accessGroups()->attach($accessGroup) : $space->accessGroups()->attach($accessGroup);

        return $space;
    };
    $cuid = match ($kind) {
        'post' => Post::factory()->inSpace($space(KnowiiSpaceType::Discussion))->create(['author_id' => $author->id])->cuid,
        'comment' => Comment::factory()->onPost(Post::factory()->inSpace($space(KnowiiSpaceType::Discussion))->create(['author_id' => $this->c['admin']->id]))->create(['author_id' => $author->id])->cuid,
        'chat_message' => ChatMessage::factory()->inSpace($space(KnowiiSpaceType::Chat))->create(['author_id' => $author->id])->cuid,
        'resource' => CommunityResource::factory()->create(['space_id' => $space(KnowiiSpaceType::Resources)->id, 'curator_id' => $author->profile->id])->cuid,
        'event' => EventModel::factory()->inSpace($space(KnowiiSpaceType::Events))->hostedBy($author)->create()->cuid,
    };
    $case = app(ReportsContent::class)->report($this->c['member'], $community, ['item_kind' => $kind, 'item_cuid' => $cuid, 'reason' => 'spam'])->moderationCase;
    expect($case->space_id)->not->toBeNull();

    expect(mcaReadersOf($case))->toBe(['owner', 'admin']);

    $accessGroup->members()->attach($this->c['moderator']);

    expect(mcaReadersOf($case))->toBe(['owner', 'admin', 'moderator']);
})->with(['post', 'comment', 'chat_message', 'resource', 'event'])->with(['through the space' => false, 'through its space group' => true]);

test('a resource without a curator has no author: rank 0', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Resources, 'visibility' => KnowiiSpaceVisibility::Members]);
    $resource = CommunityResource::factory()->create(['space_id' => $space->id, 'curator_id' => null]);

    $case = app(ReportsContent::class)->report($this->c['member'], $this->c['community'], ['item_kind' => 'resource', 'item_cuid' => $resource->cuid, 'reason' => 'spam'])->moderationCase;

    expect($case->author_id)->toBeNull()
        ->and(mcaReadersOf($case))->toBe(['owner', 'admin', 'moderator']);
});

test('an event without a host has no author: rank 0; a host who left has the rank of a person who is not a member', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $report = fn (EventModel $event) => app(ReportsContent::class)->report($this->c['member'], $this->c['community'], ['item_kind' => 'event', 'item_cuid' => $event->cuid, 'reason' => 'spam'])->moderationCase;

    $withoutHost = $report(EventModel::factory()->inSpace($space)->hostedBy(null)->create());
    $ofFormerMember = $report(EventModel::factory()->inSpace($space)->hostedBy($this->c['outsider'])->create());

    expect($withoutHost->author_id)->toBeNull()
        ->and(mcaReadersOf($withoutHost))->toBe(['owner', 'admin', 'moderator'])
        ->and($ofFormerMember->author_id)->toBe($this->c['outsider']->id)
        ->and(mcaReadersOf($ofFormerMember))->toBe(['owner', 'admin', 'moderator']);
});

test('a case of an event goes to the people who rank above its author and above the host of today', function (Closure $author, Closure $host, array $readers) {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $event = EventModel::factory()->inSpace($space)->hostedBy($author())->create();
    $reporter = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    $case = app(ReportsContent::class)->report($reporter, $this->c['community'], ['item_kind' => 'event', 'item_cuid' => $event->cuid, 'reason' => 'spam'])->moderationCase;

    $event->update(['host_id' => $host()?->id]);

    expect($case->refresh()->author_id)->toBe($author()->id)
        ->and(mcaReadersOf($case))->toBe($readers);
})->with([
    'a member, then the owner' => [fn () => test()->c['member'], fn () => test()->c['owner'], []],
    'a member, then an admin' => [fn () => test()->c['member'], fn () => test()->c['admin'], ['owner']],
    'a member, then another moderator' => [fn () => test()->c['member'], fn () => test()->c['otherModerator'], ['owner', 'admin']],
    'a member, then no host' => [fn () => test()->c['member'], fn () => null, ['owner', 'admin', 'moderator']],
    'a member, then a person who is not a member' => [fn () => test()->c['member'], fn () => test()->c['outsider'], ['owner', 'admin', 'moderator']],
    'an admin, then a member' => [fn () => test()->c['otherAdmin'], fn () => test()->c['member'], ['owner']],
    'a moderator, then a member' => [fn () => test()->c['otherModerator'], fn () => test()->c['member'], ['owner', 'admin']],
]);

test('the owner who also has a row of a member keeps the highest rank, as author and as reader', function () {
    $this->c['community']->users()->attach($this->c['owner'], ['role' => KnowiiCommunityMemberRole::Member]);

    expect(mcaReadersOf(mcaCaseOn($this->c['owner'])))->toBe([])
        ->and(mcaReadersOf(mcaCaseOn($this->c['otherAdmin'])))->toBe(['owner']);
});

test('a public space of a personal community is read by its owner only, in the queue as in the policy', function () {
    $personal = communityWithMembers(KnowiiCommunityVisibility::Personal);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $personal['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Public]);
    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($space)->create(['author_id' => $personal['member']->id]))->create();
    $moderator = User::query()->findOrFail($personal['moderator']->id);

    expect(Gate::forUser($moderator)->allows('view', $case->fresh()))->toBeFalse()
        ->and(ModerationCase::query()->decidableBy($moderator, $personal['community'])->whereKey($case->id)->exists())->toBeFalse();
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
