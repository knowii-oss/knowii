<?php

use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Entitlements\SyncsEntitlementRules;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Enums\KnowiiAccessReasonKind;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\Community;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\InvitationImports\InvitationCsv;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * Why a person is in an access group (#1452, ADR 0088): one row for each reason, and one row of the group exactly while one
 * reason is active. Every way in with its reason, every way out, the order of the ends, two changes at the same moment, and
 * the rules of the table. The migration has its own file. reasonsFor() checks the rule of the two tables at each call.
 */

beforeEach(function () {
    Mail::fake();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Club']);
    $this->link = InviteLink::factory()->create(['community_id' => $this->community->id]);
});

/**
 * The reason that the test names by its kind
 */
function reasonOf(string $kind): AccessReason
{
    return match (KnowiiAccessReasonKind::from($kind)) {
        KnowiiAccessReasonKind::Manual => AccessReason::manual(test()->c['owner']->id),
        KnowiiAccessReasonKind::Invitation => AccessReason::invitation(test()->c['owner']->id),
        KnowiiAccessReasonKind::InviteLink => AccessReason::inviteLink(test()->link->id),
        KnowiiAccessReasonKind::NewMember => AccessReason::newMember(),
        KnowiiAccessReasonKind::Rule => AccessReason::rule(),
    };
}

/**
 * Takes one kind of reason away, in the way that the application has for it
 */
function reasonEnds(string $kind, AccessGroup $group, User $member): ?string
{
    return $kind === 'rule'
        ? AccessGroupMemberships::releaseRule($group->id, $member->id)
        : AccessGroupMemberships::takeAway($group, $member, test()->c['owner']);
}

// ---------------------------------------------------------------------------------------------------------------------
// The ways in
// ---------------------------------------------------------------------------------------------------------------------

test('each way in gives its own reason, with who gave it', function (string $way, string $kind, bool $hasGiver) {
    $this->travelTo('2027-01-04T10:00:00Z');
    $owner = $this->c['owner'];
    $person = $this->c['outsider'];
    $link = null;
    match ($way) {
        'a manager' => (function () use ($owner, &$person): void {
            $person = $this->c['member'];
            app(AddsAccessGroupMembers::class)->add($owner, $this->group, ['member' => $person->cuid]);
        })(),
        'an invitation' => (function () use ($owner, $person): void {
            app(InvitesCommunityMembers::class)->invite($owner, $this->community, ['email' => $person->email, 'role' => 'member', 'access_groups' => [$this->group->cuid]]);
            app(AcceptsCommunityInvitations::class)->accept($person, $this->community->communityInvitations()->sole());
        })(),
        'an import of invitations' => (function () use ($owner, $person): void {
            Queue::fake();
            $import = app(CreatesInvitationImports::class)->create($owner, $this->community, InvitationCsv::parse("email\n".$person->email)->records, ['access_groups' => [$this->group->cuid]]);
            app(ConfirmsInvitationImports::class)->confirm($owner, $import);
            app(AcceptsCommunityInvitations::class)->accept($person, $this->community->communityInvitations()->sole());
        })(),
        'an invite link' => (function () use ($person, &$link): void {
            $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
            $link->accessGroups()->attach($this->group);
            app(JoinsCommunitiesThroughInviteLinks::class)->join($person, $link->token);
        })(),
        'an open join' => (function () use ($person): void {
            $this->group->update(['for_new_members' => true]);
            $this->community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
            app(JoinsCommunities::class)->join($person, $this->community->refresh());
        })(),
    };

    expect(reasonsFor($this->group, $person))->toBe([$kind]);
    $grant = AccessGroupGrant::query()->sole();
    expect($grant->granted_by_id)->toBe($hasGiver ? $owner->id : null)
        ->and($grant->invite_link_id)->toBe($link?->id)
        ->and($grant->community_id)->toBe($this->community->id)
        ->and($grant->starts_at->toIso8601ZuluString())->toBe('2027-01-04T10:00:00Z')
        ->and([$grant->ends_at, $grant->ended_at, $grant->note])->toBe([null, null, null]);
})->with([
    ['a manager', 'manual', true],
    ['an invitation', 'invitation', true],
    ['an import of invitations', 'invitation', true],
    ['an invite link', 'invite_link', false],
    ['an open join', 'new_member', false],
]);

test('a group of the way in that is also one of every new member has both reasons', function (string $way) {
    $this->group->update(['for_new_members' => true]);
    $person = $this->c['outsider'];
    if ($way === 'invitation') {
        app(InvitesCommunityMembers::class)->invite($this->c['owner'], $this->community, ['email' => $person->email, 'role' => 'member', 'access_groups' => [$this->group->cuid]]);
        app(AcceptsCommunityInvitations::class)->accept($person, $this->community->communityInvitations()->sole());
    } else {
        $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
        $link->accessGroups()->attach($this->group);
        app(JoinsCommunitiesThroughInviteLinks::class)->join($person, $link->token);
    }

    expect(reasonsFor($this->group, $person))->toBe([$way, 'new_member']);
})->with(['invitation', 'invite_link']);

test('a member who accepts an invitation gets its groups for this reason only, also when a group is one of every new member', function () {
    $this->group->update(['for_new_members' => true]);
    $member = $this->c['member'];
    $invitation = $this->community->communityInvitations()->create(['email' => $member->email, 'role' => 'member']);
    $invitation->forceFill(['invited_by_id' => $this->c['admin']->id])->save();
    $invitation->accessGroups()->attach($this->group);

    app(AcceptsCommunityInvitations::class)->accept($member, $invitation);

    expect(reasonsFor($this->group, $member))->toBe(['invitation'])
        ->and(AccessGroupGrant::query()->sole()->granted_by_id)->toBe($this->c['admin']->id);
});

test('an invitation whose sender is not known gives a reason without a giver', function (string $case) {
    $sender = User::factory()->withUserProfile()->create();
    $invitation = $this->community->communityInvitations()->create(['email' => $this->c['outsider']->email, 'role' => 'member']);
    $invitation->forceFill(['invited_by_id' => $case === 'the account is gone' ? $sender->id : null])->save();
    $invitation->accessGroups()->attach($this->group);
    $sender->delete();

    app(AcceptsCommunityInvitations::class)->accept($this->c['outsider'], $invitation->refresh());

    expect(reasonsFor($this->group, $this->c['outsider']))->toBe(['invitation'])
        ->and(AccessGroupGrant::query()->sole()->granted_by_id)->toBeNull();
})->with(['the account is gone', 'an older invitation']);

test('the same kind of reason twice changes nothing: the first one stays with its giver and its date', function (string $kind) {
    $this->travelTo('2027-01-04T10:00:00Z');
    AccessGroupMemberships::give($this->group, $this->c['member'], reasonOf($kind));
    $first = AccessGroupGrant::query()->sole()->getAttributes();

    $this->travel(2)->days();
    $again = $kind === 'manual' ? AccessReason::manual($this->c['admin']->id) : reasonOf($kind);

    expect(AccessGroupMemberships::give($this->group, $this->c['member'], $again))->toBe(AccessGroupMemberships::KEPT)
        ->and(AccessGroupGrant::query()->sole()->getAttributes())->toBe($first);
})->with(['manual', 'invitation', 'invite_link', 'new_member', 'rule']);

test('a reason exists only for a member of the community', function () {
    expect(AccessGroupMemberships::give($this->group, $this->c['outsider'], AccessReason::manual($this->c['owner']->id)))->toBeNull()
        ->and(AccessGroupMemberships::setByRule($this->community->id, $this->c['outsider']->id, [$this->group->id], [$this->group->id]))->toBeFalse()
        ->and(reasonsFor($this->group, $this->c['outsider']))->toBe([])
        // The owner has no row in the member table and is a member
        ->and(AccessGroupMemberships::give($this->group, $this->c['owner'], AccessReason::manual($this->c['owner']->id)))->toBe(AccessGroupMemberships::ADDED)
        ->and(reasonsFor($this->group, $this->c['owner']))->toBe(['manual']);
});

test('a rule never gives a group of another community', function () {
    $foreign = AccessGroup::query()->create(['community_id' => communityWithMembers()['community']->id, 'name' => 'Qxreason Elsewhere']);

    expect(AccessGroupMemberships::setByRule($this->community->id, $this->c['member']->id, [$foreign->id], [$foreign->id]))->toBeFalse()
        ->and(AccessGroupMember::query()->count())->toBe(0)
        ->and(AccessGroupGrant::query()->count())->toBe(0);
});

test('a reason holds from its start until its end, and from the second in which it was given', function () {
    $this->travelTo('2027-01-04 10:00:00.700');
    $member = $this->c['member'];
    AccessGroupMemberships::give($this->group, $member, reasonOf('manual'));
    $grant = AccessGroupGrant::query()->sole();
    $holds = fn (): bool => AccessGroupGrant::query()->active()->whereKey($grant->id)->exists();

    expect($holds())->toBeTrue();
    $grant->update(['starts_at' => '2027-01-04T10:00:01Z']);
    expect($holds())->toBeFalse();
    $grant->update(['starts_at' => '2027-01-04T08:00:00Z', 'ends_at' => '2027-01-04T10:00:00Z']);
    expect($holds())->toBeFalse();
    $grant->update(['ends_at' => '2027-01-04T10:00:01Z']);
    expect($holds())->toBeTrue();
});

test('a group that is gone gives no reason', function () {
    $this->group->delete();

    expect(AccessGroupMemberships::give($this->group, $this->c['member'], AccessReason::manual($this->c['owner']->id)))->toBeNull()
        ->and(AccessGroupGrant::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// The ways out
// ---------------------------------------------------------------------------------------------------------------------

test('a person with two reasons stays in the group until the last one ends, in both orders', function (string $byPeople, bool $ruleEndsFirst) {
    $member = $this->c['member'];
    AccessGroupMemberships::give($this->group, $member, reasonOf($byPeople));
    AccessGroupMemberships::give($this->group, $member, reasonOf('rule'));
    [$first, $second] = $ruleEndsFirst ? ['rule', $byPeople] : [$byPeople, 'rule'];

    expect(reasonEnds($first, $this->group, $member))->toBe(AccessGroupMemberships::KEPT)
        ->and(reasonsFor($this->group, $member))->toBe([$second])
        ->and(reasonEnds($second, $this->group, $member))->toBe(AccessGroupMemberships::REMOVED)
        ->and(reasonsFor($this->group, $member))->toBe([])
        ->and(reasonEnds($second, $this->group, $member))->toBeNull();
})->with(['manual', 'invitation', 'invite_link', 'new_member'])->with([true, false]);

test('a removal ends every reason that people of the community gave, and says who took them away', function () {
    $member = $this->c['member'];
    foreach (['manual', 'invitation', 'invite_link', 'new_member'] as $kind) {
        AccessGroupMemberships::give($this->group, $member, reasonOf($kind));
    }

    expect(AccessGroupMemberships::takeAway($this->group, $member, $this->c['admin']))->toBe(AccessGroupMemberships::REMOVED)
        ->and(reasonsFor($this->group, $member))->toBe([])
        ->and(AccessGroupGrant::query()->whereNotNull('ended_at')->where('ended_by_id', $this->c['admin']->id)->count())->toBe(4);
});

test('the end of a rule names nobody, and changes no other reason', function () {
    AccessGroupMemberships::give($this->group, $this->c['member'], reasonOf('rule'));
    AccessGroupMemberships::give($this->group, $this->c['member'], reasonOf('manual'));

    AccessGroupMemberships::setByRule($this->community->id, $this->c['member']->id, [$this->group->id], []);

    $ended = AccessGroupGrant::query()->whereNotNull('ended_at')->sole();
    expect($ended->kind)->toBe(KnowiiAccessReasonKind::Rule)
        ->and($ended->ended_by_id)->toBeNull()
        ->and(reasonsFor($this->group, $this->c['member']))->toBe(['manual']);
});

test('a reason that ended never comes back: the next one is a new row', function () {
    $member = $this->c['member'];
    inGroup($this->group, $member);
    AccessGroupMemberships::takeAway($this->group, $member, $this->c['owner']);
    inGroup($this->group, $member);

    expect(AccessGroupGrant::query()->count())->toBe(2)
        ->and(AccessGroupGrant::query()->whereNull('ended_at')->count())->toBe(1)
        ->and(reasonsFor($this->group, $member))->toBe(['manual']);
});

test('a reason whose end passed is over at the next change, at its own end', function (string $change) {
    $this->travelTo('2027-01-04T10:00:00Z');
    $member = $this->c['member'];
    inGroup($this->group, $member);
    AccessGroupGrant::query()->update(['ends_at' => '2027-01-05T10:00:00Z']);
    $this->travelTo('2027-01-06T10:00:00Z');

    $outcome = $change === 'the same reason again'
        ? AccessGroupMemberships::give($this->group, $member, reasonOf('manual'))
        : AccessGroupMemberships::takeAway($this->group, $member, $this->c['owner']);

    $first = AccessGroupGrant::query()->orderBy('id')->firstOrFail();
    expect($first->ended_at?->toIso8601ZuluString())->toBe('2027-01-05T10:00:00Z')
        ->and($first->ended_by_id)->toBeNull()
        ->and($outcome)->toBe($change === 'the same reason again' ? AccessGroupMemberships::KEPT : AccessGroupMemberships::REMOVED)
        ->and(reasonsFor($this->group, $member))->toBe($change === 'the same reason again' ? ['manual'] : []);
})->with(['the same reason again', 'a removal']);

test('a person who leaves keeps no reason in this community, and every reason in another one', function () {
    $member = $this->c['member'];
    $other = communityWithMembers();
    $other['community']->users()->attach($member, ['role' => 'member']);
    $elsewhere = AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Elsewhere']);
    inGroup($elsewhere, $member);
    inGroup($this->group, $this->c['moderator']);
    AccessGroupMemberships::give($this->group, $member, reasonOf('rule'));
    inGroup($this->group, $member);
    AccessGroupMemberships::takeAway($this->group, $member, $this->c['owner']);

    app(LeavesCommunities::class)->leave($member, $this->community);

    expect(AccessGroupGrant::query()->where('community_id', $this->community->id)->where('user_id', $member->id)->count())->toBe(0)
        ->and(reasonsFor($this->group, $member))->toBe([])
        ->and(reasonsFor($this->group, $this->c['moderator']))->toBe(['manual'])
        ->and(reasonsFor($elsewhere, $member))->toBe(['manual']);
});

test('the pages of the community get news only when a person came into the group or went out of it', function () {
    [$owner, $member] = [$this->c['owner'], $this->c['member']];
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    $times = function (int $times): void {
        Event::assertDispatchedTimes(AccessGroupsChanged::class, $times);
        Event::assertDispatchedTimes(SpaceTreeChanged::class, $times);
    };
    $add = fn () => app(AddsAccessGroupMembers::class)->add($owner, $this->group, ['member' => $member->cuid]);
    $remove = fn () => app(RemovesAccessGroupMembers::class)->remove($owner, $this->group, $member->cuid);

    $add();
    $times(1);
    $add();
    $times(1);
    AccessGroupMemberships::give($this->group, $member, reasonOf('rule'));
    $remove();
    $times(1);
    AccessGroupMemberships::releaseRule($this->group->id, $member->id);
    $add();
    $times(2);
    $remove();
    $times(3);
});

test('the end of a rule and a way in send news only when the person came into the group or went out of it', function (string $way) {
    $member = $this->c['member'];
    AccessGroupMemberships::give($this->group, $member, reasonOf('manual'));
    if ($way !== 'an invitation') {
        AccessGroupMemberships::give($this->group, $member, reasonOf('rule'));
    }
    $change = function () use ($way, $member): mixed {
        if ($way === 'an invitation') {
            $invitation = $this->community->communityInvitations()->create(['email' => $member->email, 'role' => 'member']);
            $invitation->accessGroups()->attach($this->group);
            app(AcceptsCommunityInvitations::class)->accept($member, $invitation);

            return null;
        }

        return match ($way) {
            'an unlink' => app(SyncsEntitlementRules::class)->clearMember($member),
            // The provider is off: no community has rules. Only the reasons of rules count
            'the clean-up' => app(SyncsEntitlementRules::class)->clearUnlisted(),
            'the rules' => AccessGroupMemberships::setByRule($this->community->id, $member->id, [$this->group->id], []),
        };
    };
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);

    expect($change())->toBe(['an unlink' => null, 'the clean-up' => 1, 'the rules' => false, 'an invitation' => null][$way])
        ->and(reasonsFor($this->group, $member))->toBe($way === 'an invitation' ? ['invitation', 'manual'] : ['manual']);
    Event::assertNotDispatched(AccessGroupsChanged::class);
    Event::assertNotDispatched(SpaceTreeChanged::class);

    // The same change with no other reason
    AccessGroupMemberships::takeAway($this->group, $member, $this->c['owner']);
    if ($way !== 'an invitation') {
        AccessGroupMemberships::give($this->group, $member, reasonOf('rule'));
    }
    expect($change())->toBe(['an unlink' => null, 'the clean-up' => 1, 'the rules' => true, 'an invitation' => null][$way]);
    if ($way !== 'the rules') {
        // The caller of setByRule() sends the news, from its answer
        Event::assertDispatchedTimes(AccessGroupsChanged::class, 1);
        Event::assertDispatchedTimes(SpaceTreeChanged::class, 1);
    }
})->with(['an unlink', 'the clean-up', 'the rules', 'an invitation']);

test('a change that the database ends with a deadlock runs again', function (string $change) {
    withoutTestTransaction(function () use ($change): void {
        $this->c = communityWithMembers();
        $this->community = $this->c['community'];
        $member = $this->c['member'];
        $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Club']);
        if ($change === 'a removal') {
            inGroup($group, $member);
        }
        $ended = deadlockOnce($change === 'a removal' ? 'delete from "access_group_members"' : 'insert into "access_group_grants"');

        $outcome = match ($change) {
            'an add' => AccessGroupMemberships::give($group, $member, reasonOf('manual')),
            'a removal' => AccessGroupMemberships::takeAway($group, $member, $this->c['owner']),
            'the rules' => AccessGroupMemberships::setByRule($this->community->id, $member->id, [$group->id], [$group->id]),
        };

        expect($ended)->toHaveCount(1)
            ->and($outcome)->toBe(['an add' => AccessGroupMemberships::ADDED, 'a removal' => AccessGroupMemberships::REMOVED, 'the rules' => true][$change])
            ->and(reasonsFor($group, $member))->toBe(['an add' => ['manual'], 'a removal' => [], 'the rules' => ['rule']][$change]);
    });
})->with(['an add', 'a removal', 'the rules']);

// ---------------------------------------------------------------------------------------------------------------------
// The table
// ---------------------------------------------------------------------------------------------------------------------

test('the database refuses a row that no reason can be', function (array $fields, string $rule) {
    $row = ['cuid' => 'c1', 'community_id' => $this->community->id, 'access_group_id' => $this->group->id, 'user_id' => $this->c['member']->id, 'kind' => 'manual', 'starts_at' => '2027-01-04 10:00:00+00'];
    DB::table('access_group_grants')->insert($row);
    $values = array_map(static fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $fields);

    expect(fn () => DB::transaction(fn () => DB::table('access_group_grants')->insert([...$row, 'cuid' => 'c2', 'kind' => 'invitation', ...$values])))
        ->toThrow(QueryException::class, $rule);
})->with([
    'a kind that is not known' => [['kind' => 'magic'], 'access_group_grants_kind_check'],
    'a second open reason of the kind' => [['kind' => 'manual'], 'access_group_grants_open_unique'],
    'an end that is not after the start' => [['ends_at' => '2027-01-04 10:00:00+00'], 'access_group_grants_ends_at_check'],
    'a link on another kind' => [['invite_link_id' => fn () => InviteLink::factory()->create()->id], 'access_group_grants_invite_link_check'],
    'a group of another community' => [['community_id' => fn () => Community::factory()->create()->id], 'access_group_grants_access_group_id_community_id_foreign'],
]);

test('a deleted link, giver or remover leaves the reason, and a deleted group or person takes it away', function () {
    $giver = User::factory()->withUserProfile()->create();
    $this->community->users()->attach($giver, ['role' => 'admin']);
    AccessGroupMemberships::give($this->group, $this->c['member'], AccessReason::manual($giver->id));
    AccessGroupMemberships::takeAway($this->group, $this->c['member'], $giver);
    AccessGroupMemberships::give($this->group, $this->c['moderator'], reasonOf('invite_link'));

    $giver->delete();
    $this->link->delete();
    expect(AccessGroupGrant::query()->count())->toBe(2)
        ->and(AccessGroupGrant::query()->whereNotNull('granted_by_id')->orWhereNotNull('ended_by_id')->orWhereNotNull('invite_link_id')->count())->toBe(0)
        ->and(reasonsFor($this->group, $this->c['moderator']))->toBe(['invite_link']);

    $this->c['moderator']->delete();
    expect(AccessGroupGrant::query()->pluck('user_id')->all())->toBe([$this->c['member']->id]);
    $this->group->delete();
    expect(AccessGroupGrant::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Many changes, and two at the same moment
// ---------------------------------------------------------------------------------------------------------------------

test('after any series of changes, each person has exactly the reasons that were given and not ended', function (int $seed) {
    mt_srand($seed);
    $second = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Second']);
    $groups = [$this->group, $second];
    $people = [$this->c['member'], $this->c['moderator']];
    $kinds = KnowiiAccessReasonKind::toStringArray();
    $wanted = [];

    foreach (range(1, 40) as $step) {
        $g = mt_rand(0, 1);
        $p = mt_rand(0, 1);
        [$group, $person] = [$groups[$g], $people[$p]];
        $has = $wanted[$g][$p] ?? [];
        switch (mt_rand(0, 5)) {
            case 0:
                AccessGroupMemberships::takeAway($group, $person, $this->c['owner']);
                $has = array_intersect($has, ['rule']);
                break;
            case 1:
                AccessGroupMemberships::releaseRule($group->id, $person->id);
                $has = array_diff($has, ['rule']);
                break;
            case 2:
                // The rules of the community give this group, and no other one
                AccessGroupMemberships::setByRule($this->community->id, $person->id, [$this->group->id, $second->id], [$group->id]);
                $has = [...$has, 'rule'];
                $wanted[1 - $g][$p] = array_diff($wanted[1 - $g][$p] ?? [], ['rule']);
                break;
            default:
                $kind = $kinds[mt_rand(0, count($kinds) - 1)];
                AccessGroupMemberships::give($group, $person, reasonOf($kind));
                $has = [...$has, $kind];
        }
        $wanted[$g][$p] = $has;

        foreach ($groups as $i => $each) {
            foreach ($people as $j => $someone) {
                $expected = array_values(array_unique($wanted[$i][$j] ?? []));
                sort($expected);
                expect(reasonsFor($each, $someone))->toBe($expected, "step $step of the series $seed");
            }
        }
    }
})->with([1, 2, 3]);

/**
 * Two changes at the same moment, each on a real connection to the database. The first one holds its transaction open. The
 * second one stops at the row that the first one holds, after 300 ms. Then the second one runs again, and the first one ends
 * exactly when the second one asks for that row: so all that it read before is from the time before the first one ended.
 *
 * @param  Closure(): mixed  $first
 * @param  Closure(): mixed  $second
 * @param  string  $waitsAt  The start or a part of the statement that waits, as a regular expression
 */
function changesAtTheSameMoment(Closure $first, Closure $second, string $waitsAt): mixed
{
    $default = (string) config('database.default');
    config(['database.connections.reasons_second' => config('database.connections.'.$default)]);
    $other = DB::connection('reasons_second');
    $isStopped = false;
    $isOver = false;
    DB::connection($default)->beginTransaction();
    try {
        $first();
        DB::setDefaultConnection('reasons_second');
        $other->statement("SET lock_timeout = '300ms'");
        try {
            $second();
        } catch (QueryException $e) {
            $isStopped = $e->getCode() === '55P03';
        }
        $other->statement('SET lock_timeout = 0');
        $other->beforeExecuting(static function (string $query) use ($default, $waitsAt, &$isOver): void {
            if (! $isOver && preg_match($waitsAt, $query) === 1) {
                $isOver = true;
                DB::connection($default)->commit();
            }
        });
        $result = $second();
        expect($isStopped)->toBeTrue('the second change waits')->and($isOver)->toBeTrue('the second change asks for the row');

        return $result;
    } finally {
        DB::setDefaultConnection($default);
        while (DB::connection($default)->transactionLevel() > 0) {
            DB::connection($default)->rollBack();
        }
        DB::purge('reasons_second');
    }
}

test('two changes for one person and group at the same moment: the second one waits and starts from what the first one left', function (string $case, array $before, array $after, ?string $outcome) {
    withoutTestTransaction(function () use ($case, $before, $after, $outcome): void {
        $this->c = communityWithMembers();
        $this->community = $this->c['community'];
        $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Club']);
        [$groupId, $memberId, $ownerId, $adminId] = [$group->id, $this->c['member']->id, $this->c['owner']->id, $this->c['admin']->id];
        foreach ($before as $kind) {
            AccessGroupMemberships::give($group, $this->c['member'], reasonOf($kind));
        }
        // The models are read on the connection of the change
        $give = fn (AccessReason $reason) => fn () => AccessGroupMemberships::give(AccessGroup::query()->findOrFail($groupId), User::query()->findOrFail($memberId), $reason);
        $take = fn () => AccessGroupMemberships::takeAway(AccessGroup::query()->findOrFail($groupId), User::query()->findOrFail($memberId), User::query()->findOrFail($adminId));
        $endRule = fn () => AccessGroupMemberships::releaseRule($groupId, $memberId);
        [$first, $second] = match ($case) {
            'two adds of a person who was not there' => [$give(AccessReason::manual($ownerId)), $give(AccessReason::manual($adminId))],
            'an add and a rule' => [$give(AccessReason::manual($ownerId)), $give(AccessReason::rule())],
            'a removal, then an add' => [$take, $give(AccessReason::manual($ownerId))],
            'an add, then a removal' => [$give(AccessReason::manual($ownerId)), $take],
            'the end of a rule, then a removal' => [$endRule, $take],
            'a removal, then the end of a rule' => [$take, $endRule],
        };
        $waitsAt = str_starts_with($case, 'a removal, then an add') || str_ends_with($case, 'was not there') || $case === 'an add and a rule'
            ? '/^insert into "access_group_members"/'
            : '/^select .* from "access_group_members" .* for update$/';

        $result = changesAtTheSameMoment($first, $second, $waitsAt);

        expect($result)->toBe($outcome)->and(reasonsFor($group, $this->c['member']))->toBe($after)
            ->and(AccessGroupGrant::query()->whereNull('ended_at')->count())->toBe(count($after));
    });
})->with([
    ['two adds of a person who was not there', [], ['manual'], AccessGroupMemberships::KEPT],
    ['an add and a rule', [], ['manual', 'rule'], AccessGroupMemberships::KEPT],
    ['a removal, then an add', ['invitation'], ['manual'], AccessGroupMemberships::ADDED],
    ['an add, then a removal', ['rule'], ['rule'], AccessGroupMemberships::KEPT],
    ['the end of a rule, then a removal', ['manual', 'rule'], [], AccessGroupMemberships::REMOVED],
    ['a removal, then the end of a rule', ['manual', 'rule'], [], AccessGroupMemberships::REMOVED],
]);

test('an add and a leave at the same moment: a reason exists only for a member', function (string $case) {
    withoutTestTransaction(function () use ($case): void {
        $this->c = communityWithMembers();
        $community = $this->c['community'];
        $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Qxreason Club']);
        [$groupId, $memberId, $ownerId, $communityId] = [$group->id, $this->c['member']->id, $this->c['owner']->id, $community->id];
        $leave = fn () => app(LeavesCommunities::class)->leave(User::query()->findOrFail($memberId), Community::query()->findOrFail($communityId));
        $add = function () use ($groupId, $memberId, $ownerId): string {
            try {
                app(AddsAccessGroupMembers::class)->add(User::query()->findOrFail($ownerId), AccessGroup::query()->findOrFail($groupId), ['member' => User::query()->findOrFail($memberId)->cuid]);

                return 'added';
            } catch (ValidationException) {
                return 'not a member';
            }
        };

        $result = $case === 'the leave first'
            ? changesAtTheSameMoment($leave, $add, '/^select .* from "community_members" .* for key share$/')
            : changesAtTheSameMoment($add, $leave, '/^delete from "community_members"/');

        expect($result)->toBe($case === 'the leave first' ? 'not a member' : null)
            ->and($community->users()->whereKey($memberId)->exists())->toBeFalse()
            ->and(AccessGroupMember::query()->count())->toBe(0)
            ->and(AccessGroupGrant::query()->count())->toBe(0);
    });
})->with(['the leave first', 'the add first']);
