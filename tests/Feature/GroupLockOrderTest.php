<?php

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\SpaceGroups\SetsSpaceGroupAccessGroups;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\MemberTag;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\AccessReminders;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * The one order of the locks of an action that locks or writes access groups or memberships (documentation/conventions/
 * rules.md, Data): the row of the community, then the row of a moderation case, then the account, then the row of the
 * member, then the groups in the order of the id, then the row of the person in a group, then their reasons.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $group = fn (string $name): AccessGroup => AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => $name]);
    // The order of the names is not the order of the ids
    $this->first = $group('Zinnia');
    $this->last = $group('Aster');
});

/**
 * The statements of the action, in their order
 *
 * @return list<array{sql: string, bindings: array<mixed>}>
 */
function loStatements(Closure $action): array
{
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
    });
    $action();

    return $statements;
}

test('the row of the community comes before a moderation case, the groups and the memberships', function (string $way) {
    Mail::fake();
    $c = $this->c;
    $community = $this->community;
    inGroup($this->first, $c['member']);
    // The owner is a member of another community too: the deletion of the account removes that membership
    communityWithMembers()['community']->users()->attach($c['owner'], ['role' => KnowiiCommunityMemberRole::Member]);
    $space = Space::factory()->create(['community_id' => $community->id, 'space_group_id' => SpaceGroup::factory()->create(['community_id' => $community->id])->id, 'visibility' => KnowiiSpaceVisibility::Members]);
    $groups = [$this->last->cuid, $this->first->cuid];
    $case = ModerationCase::factory()->onPost(Post::factory()->create(['space_id' => $space->id, 'community_id' => $community->id, 'author_id' => $c['member']->id]))->create();

    $statements = loStatements(fn () => match ($way) {
        'invite' => app(InvitesCommunityMembers::class)->invite($c['owner'], $community, ['email' => 'lo-new@example.com', 'role' => 'member', 'access_groups' => $groups]),
        'remove a member' => app(RemovesCommunityMembers::class)->remove($c['owner'], $community, $c['member']->cuid),
        'remove a member with a rule' => app(RemovesCommunityMembers::class)->remove($c['owner'], $community, $c['member']->cuid, ['ground' => 'policy_spam', 'note' => 'Only links.']),
        'report a profile' => app(ReportsContent::class)->report($c['admin'], $community, ['item_kind' => 'profile', 'item_cuid' => $c['member']->cuid, 'reason' => 'spam']),
        'decide a case and remove the member' => app(DecidesModerationCases::class)->decide($c['owner'], $community, $case, ['content_action' => 'kept', 'remove_member' => true, 'ground' => 'policy_spam']),
        'leave' => app(LeavesCommunities::class)->leave($c['member'], $community),
        'transfer the ownership' => app(TransfersCommunityOwnership::class)->transfer($c['owner'], $community, ['member' => $c['admin']->cuid, 'password' => 'password']),
        'delete the community' => app(DeletesCommunities::class)->delete($c['owner'], $community),
        'delete the account of the owner' => app(DeletesUsers::class)->delete($c['owner']),
        'change the groups of a space' => app(UpdatesSpaces::class)->update($c['owner'], $space, ['visibility' => 'groups', 'access_groups' => $groups]),
    });

    $steps = [];
    foreach ($statements as ['sql' => $sql]) {
        if (preg_match('/from "communities" where .* for (update|no key update|key share)$/', $sql) === 1) {
            $steps[] = 'community';
        } elseif (preg_match('/^(insert into|update|delete from) "(access_groups|access_group_\w+|community_members|community_invitation_access_groups)"/', $sql) === 1
            || preg_match('/from "(access_groups|community_members)" where .* for (update|share|key share)$/', $sql) === 1) {
            $steps[] = 'groups or memberships';
        } elseif (preg_match('/from "moderation_cases" where .* for update$/', $sql) === 1) {
            $steps[] = 'case';
        }
    }

    expect($steps[0] ?? null)->toBe('community')
        ->and($steps)->toContain('groups or memberships');
    if ($way === 'decide a case and remove the member') {
        expect($steps)->toContain('case');
    }
})->with(['invite', 'remove a member', 'remove a member with a rule', 'report a profile', 'decide a case and remove the member', 'leave', 'transfer the ownership', 'delete the community', 'delete the account of the owner', 'change the groups of a space']);

test('the deletion of a community locks its groups in the order of the id', function () {
    $statements = loStatements(fn () => app(DeletesCommunities::class)->delete($this->c['owner'], $this->community));

    $locks = array_filter($statements, static fn (array $statement): bool => preg_match('/from "access_groups" where .* order by "id" asc for update$/', $statement['sql']) === 1);
    expect($locks)->toHaveCount(1);
});

test('the rules give their groups to a member in the order of the id', function () {
    $middle = $this->last;
    $last = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Moss']);
    $all = [$this->first->id, $middle->id, $last->id];

    $statements = loStatements(fn () => AccessGroupMemberships::setByRule($this->community->id, $this->c['member']->id, $all, [$last->id, $this->first->id, $middle->id]));

    $given = [];
    foreach ($statements as $statement) {
        if (str_starts_with($statement['sql'], 'insert into "access_group_members"')) {
            $given[] = array_values(array_intersect($all, $statement['bindings']))[0] ?? null;
        }
    }
    expect($given)->toBe($all);
});

test('a change of a reason locks the community, the account, the member, the group and the row of the person, in this order', function (string $change) {
    if ($change === 'take away') {
        inGroup($this->first, $this->c['member']);
    }
    $statements = loStatements(fn () => $change === 'give'
        ? AccessGroupMemberships::give($this->first, $this->c['member'], AccessReason::manual($this->c['owner']->id))
        : AccessGroupMemberships::takeAway($this->first, $this->c['member'], $this->c['owner']));

    $steps = [];
    foreach ($statements as ['sql' => $sql]) {
        if (preg_match('/^select .*? from "(\w+)" .* for (update|key share)$/', $sql, $match) === 1) {
            $steps[] = $match[1].' '.$match[2];
        } elseif (preg_match('/^(insert into|update|delete from) "(\w+)"/', $sql, $match) === 1) {
            $steps[] = $match[2];
        }
    }
    expect(array_values(array_unique($steps)))->toBe($change === 'give'
        ? ['communities key share', 'users key share', 'community_members key share', 'access_groups key share', 'access_group_members', 'access_group_grants', 'notifications update']
        : ['communities key share', 'users key share', 'access_group_members update', 'access_group_grants', 'notifications update', 'access_group_members']);
})->with(['give', 'take away']);

test('an end that passed locks the community and the account before the row of the person: its line names them', function (string $way) {
    AccessGroupMemberships::give($this->first, $this->c['member'], AccessReason::manual($this->c['owner']->id)->until(now()->addDay()));
    $this->travel(2)->days();

    $statements = loStatements(fn () => match ($way) {
        'the task' => AccessGroupMemberships::settleEnds(10),
        'a removal' => AccessGroupMemberships::takeAway($this->first, $this->c['member'], $this->c['owner']),
        'a rule' => AccessGroupMemberships::releaseRule($this->first->id, $this->c['member']->id),
    });

    $steps = [];
    foreach ($statements as ['sql' => $sql]) {
        if (preg_match('/from "(communities|users|access_group_members)" where .* for (?:update|key share)$/', $sql, $match) === 1) {
            $steps[] = $match[1];
        } elseif (str_starts_with($sql, 'insert into "notifications"')) {
            $steps[] = 'the line';
        }
    }
    expect($steps)->toBe(['communities', 'users', 'access_group_members', 'the line']);
})->with(['the task', 'a removal', 'a rule']);

test('a reminder of an end locks the community and the account before the row of the person', function () {
    AccessGroupMemberships::give($this->first, $this->c['member'], AccessReason::manual($this->c['owner']->id)->until(now()->addDays(30)->endOfDay()));
    $this->travel(29)->days();
    Mail::fake();

    $steps = [];
    foreach (loStatements(fn () => AccessReminders::send()) as ['sql' => $sql]) {
        if (preg_match('/from "(communities|users|access_group_members)" where .* for (?:update|no key update|key share)$/', $sql, $match) === 1) {
            $steps[] = $match[1];
        } elseif (str_starts_with($sql, 'insert into "notifications"')) {
            $steps[] = 'the line';
        }
    }

    expect(array_slice($steps, 0, 4))->toBe(['communities', 'users', 'access_group_members', 'the line']);
});

test('the links of a space and of a space group read their groups in the order of the id', function (string $of) {
    $space = Space::factory()->create(['community_id' => $this->community->id, 'space_group_id' => SpaceGroup::factory()->create(['community_id' => $this->community->id])->id, 'visibility' => KnowiiSpaceVisibility::Members]);
    $groups = [$this->last->cuid, $this->first->cuid];

    $statements = loStatements(fn () => $of === 'a space'
        ? app(UpdatesSpaces::class)->update($this->c['owner'], $space, ['visibility' => 'groups', 'access_groups' => $groups])
        : app(SetsSpaceGroupAccessGroups::class)->set($this->c['owner'], $space->spaceGroup, ['access_groups' => $groups]));

    $reads = array_filter($statements, static fn (array $statement): bool => preg_match('/^select "id" from "access_groups" where .*"cuid" in .* order by "id" asc$/', $statement['sql']) === 1);
    expect($reads)->toHaveCount(1);
})->with(['a space', 'a space group']);

test('an invitation locks its tags in the order of the id', function () {
    Mail::fake();
    $tags = [
        MemberTag::factory()->forMembers()->create(['community_id' => $this->community->id, 'name' => 'Zinnia'])->cuid,
        MemberTag::factory()->forMembers()->create(['community_id' => $this->community->id, 'name' => 'Aster'])->cuid,
    ];

    $statements = loStatements(fn () => app(InvitesCommunityMembers::class)->invite($this->c['owner'], $this->community, ['email' => 'lo-new@example.com', 'role' => 'member', 'member_tags' => $tags]));

    $locks = array_filter($statements, static fn (array $statement): bool => preg_match('/from "member_tags" where .* for share$/', $statement['sql']) === 1);
    expect($locks)->toHaveCount(1)
        ->and(array_values($locks)[0]['sql'])->toEndWith(' order by "id" asc for share');
});
