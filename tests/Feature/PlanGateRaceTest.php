<?php

use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Rooms\RunsRooms;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\Event;
use App\Models\InviteLink;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\CommunityPlan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/*
 * The gate of the plans and another change at the same moment (#1910): the one that comes second reads what the first one left. Each
 * test has two real connections. Acorn has no feature, and Birch has programs.
 */

/**
 * A community on this plan, with its owner, an admin and a draft of two steps, outside of the transaction of the test
 *
 * @param  Closure(Community, User, User, Program, list<ProgramStep>): void  $test
 */
function planRace(string $plan, Closure $test): void
{
    withoutTestTransaction(function () use ($plan, $test): void {
        plansConfigured();
        [$owner, $admin] = [User::factory()->withUserProfile()->create(), User::factory()->withUserProfile()->create()];
        $community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Private]);
        $community->users()->attach($admin, ['role' => KnowiiCommunityMemberRole::Admin]);
        DB::table('communities')->update(['plan_key' => $plan]);
        $program = Program::factory()->create(['community_id' => $community->id, 'outcome' => 'Ten notes']);
        $stage = ProgramStage::factory()->ofProgram($program)->create();
        $steps = [ProgramStep::factory()->inStage($stage)->create(['position' => 0]), ProgramStep::factory()->inStage($stage)->create(['position' => 1])];
        $test($community->fresh(), $owner, $admin, $program, $steps);
    });
}

/**
 * What the act gives: `done`, or the words of the refusal
 */
function planRaceAnswer(Closure $act): string
{
    try {
        $act();
    } catch (PlanRefusalException $e) {
        return $e->getMessage();
    }

    return 'done';
}

test('a new program that waits for the end of a plan reads the plan of after it', function () {
    planRace('birch', function (Community $community, User $owner): void {
        $answer = changesAtTheSameMoment(
            fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']),
            fn (): string => planRaceAnswer(fn () => app(CreatesPrograms::class)->create($owner->fresh(), Community::query()->findOrFail($community->id), ['title' => 'A new one'])),
            '/from "communities" .* for update$/',
        );
        expect($answer)->toStartWith('Programs are in the plan')->and(Program::query()->count())->toBe(1);
    });
});

test('the end of a plan waits for a new program that came first, and the next one is refused', function () {
    planRace('birch', function (Community $community, User $owner): void {
        $new = fn (): string => planRaceAnswer(fn () => app(CreatesPrograms::class)->create($owner->fresh(), Community::query()->findOrFail($community->id), ['title' => 'A new one']));
        changesAtTheSameMoment($new, fn (): bool => CommunityPlan::settle(Community::query()->findOrFail($community->id)), '/from "communities" .* for no key update$/');

        // What the plan of before had is kept until its end (#1911): here the operator takes it away
        expect(Program::query()->count())->toBe(2)->and($community->fresh()->only(['plan_key', 'kept_plan_key']))->toBe(['plan_key' => 'acorn', 'kept_plan_key' => 'birch']);
        DB::table('communities')->update(['kept_plan_key' => null]);
        expect($new())->toStartWith('Programs are in the plan')->and(Program::query()->count())->toBe(2);
    });
});

test('two saves at the same moment: the second one counts the steps that the first one left', function () {
    planRace('acorn', function (Community $community, User $owner, User $admin, Program $program, array $steps): void {
        $save = fn (User $person, array $entries): string => planRaceAnswer(fn () => app(SavesProgramPaths::class)->save($person->fresh(), Program::query()->findOrFail($program->id), ['stages' => [['steps' => $entries]]]));
        $new = ['target' => ['type' => 'link', 'url' => 'https://example.com/new'], 'title' => 'New'];

        // Two steps before and two after, so the second save alone would be a step in the place of another one
        $answer = changesAtTheSameMoment(fn () => $save($owner, [['cuid' => $steps[0]->cuid]]), fn (): string => $save($admin, [['cuid' => $steps[0]->cuid], $new]), '/from "communities" .* for no key update$/');
        expect($answer)->toStartWith('New steps are in the plan')->and(ProgramStep::query()->count())->toBe(1);
    });
});

test('a publication that waits for a transfer is refused in the words of the new role', function () {
    planRace('acorn', function (Community $community, User $owner, User $admin, Program $program): void {
        config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));
        $answer = changesAtTheSameMoment(
            fn () => app(TransfersCommunityOwnership::class)->transfer($owner->fresh(), $community->fresh(), ['member' => $admin->cuid, 'password' => 'password']),
            fn (): string => planRaceAnswer(fn () => app(PublishesPrograms::class)->publish($owner->fresh(), Program::query()->findOrFail($program->id))),
            '/from "communities" .* for no key update$/',
        );
        expect($answer)->toBe('No plan of this site has programs. The owner can write to the team of this site.')->and($program->fresh()->isDraft())->toBeTrue();
    });
});

test('a change of the details that waits for a transfer has the right of the new role, with and without plans', function (bool $hasPlans) {
    planRace('oak', function (Community $community, User $owner, User $admin) use ($hasPlans): void {
        $hasPlans || config()->set('plans', null);
        $answer = changesAtTheSameMoment(
            fn () => app(TransfersCommunityOwnership::class)->transfer($owner->fresh(), $community->fresh(), ['member' => $admin->cuid, 'password' => 'password']),
            function () use ($owner, $community): string {
                try {
                    app(UpdatesCommunities::class)->update($owner->fresh(), Community::query()->findOrFail($community->id), ['name' => 'Renamed']);
                } catch (AuthorizationException) {
                    return 'not the owner any more';
                }

                return 'done';
            },
            '/from "communities" .* for no key update$/',
        );
        expect($answer)->toBe('not the owner any more')->and($community->fresh()->only(['owner_id', 'name']))->toBe(['owner_id' => $admin->id, 'name' => $community->name]);
    });
})->with(['with plans' => true, 'without plans' => false]);

/**
 * A public and open community on this plan, without a program, and the act that closes it: nothing but this act needs a plan
 *
 * @param  Closure(Community, Closure(): string): void  $test
 */
function planPrivateRace(?string $plan, string $what, Closure $test): void
{
    planRace('oak', function (Community $community, User $owner) use ($plan, $what, $test): void {
        DB::table('communities')->update(['plan_key' => $plan, 'visibility' => 'public', 'join_policy' => 'open']);
        Program::query()->delete();
        $test($community, fn (): string => planRaceAnswer(fn () => $what === 'private'
            ? app(UpdatesCommunities::class)->update($owner->fresh(), Community::query()->findOrFail($community->id), ['visibility' => 'private'])
            : app(UpdatesCommunityJoinPolicy::class)->update($owner->fresh(), Community::query()->findOrFail($community->id), ['join_policy' => 'invitation'])));
    });
}

const PLAN_LOCK = '/from "communities" .* for no key update$/';

dataset('the two ways to close a community', ['private', 'by invitation']);

test('a community that closes and waits for the end of its plan reads the plan of after it', function (string $what) {
    planPrivateRace('oak', $what, function (Community $community, Closure $close) use ($what): void {
        $answer = changesAtTheSameMoment(fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'birch']), $close, PLAN_LOCK);

        expect($answer)->toStartWith($what === 'private' ? 'A private community is in the plan' : 'A community by invitation only is in the plan')
            ->and($community->fresh()->visibility)->toBe(KnowiiCommunityVisibility::Public)->and($community->fresh()->join_policy)->toBe(KnowiiCommunityJoinPolicy::Open);
    });
})->with('the two ways to close a community');

test('a community that closes before the first run of the plans keeps everything, and one that comes after it is refused', function (string $what) {
    $settle = fn (Community $community): Closure => fn (): bool => CommunityPlan::settle(Community::query()->findOrFail($community->id));
    planPrivateRace(null, $what, function (Community $community, Closure $close) use ($settle): void {
        $answer = null;
        changesAtTheSameMoment(function () use ($close, &$answer): void {
            $answer = $close();
        }, $settle($community), PLAN_LOCK);
        expect($answer)->toBe('done')->and($community->fresh()->only(['plan_key', 'kept_plan_key']))->toBe(['plan_key' => 'acorn', 'kept_plan_key' => 'all']);
    });
    planPrivateRace(null, $what, function (Community $community, Closure $close) use ($settle): void {
        expect(changesAtTheSameMoment($settle($community), $close, PLAN_LOCK))->toContain(' is in the plan')
            ->and($community->fresh()->only(['plan_key', 'kept_plan_key']))->toBe(['plan_key' => 'acorn', 'kept_plan_key' => null]);
    });
})->with('the two ways to close a community');

test('a community that opens at the moment when another person closes it: the second one asks with the community of now', function () {
    planPrivateRace('birch', 'by invitation', function (Community $community, Closure $close): void {
        // The request reads a community by invitation, which would ask nothing
        DB::table('communities')->update(['join_policy' => 'invitation']);
        expect($close())->toBe('done');
        $open = fn () => app(UpdatesCommunityJoinPolicy::class)->update(User::query()->findOrFail($community->owner_id), Community::query()->findOrFail($community->id), ['join_policy' => 'open']);
        expect(changesAtTheSameMoment($open, $close, PLAN_LOCK))->toStartWith('A community by invitation only is in the plan')
            ->and($community->fresh()->join_policy)->toBe(KnowiiCommunityJoinPolicy::Open);
    });
});

/**
 * The person joins by themselves: `done`, or the words of the refusal
 */
function planRaceJoin(User $person, Community $community): string
{
    try {
        app(JoinsCommunities::class)->join(User::query()->findOrFail($person->id), Community::query()->findOrFail($community->id));
    } catch (BusinessException $e) {
        return $e->getMessage();
    }

    return 'done';
}

test('a person who joins at the moment when the community becomes "by invitation" is refused, and one who came first stays a member', function () {
    planPrivateRace('oak', 'by invitation', function (Community $community, Closure $close): void {
        $person = User::factory()->withUserProfile()->create();
        // The request of the person reads an open community
        expect(changesAtTheSameMoment($close, fn (): string => planRaceJoin($person, $community), '/from "communities" .* for update$/'))->toStartWith('This community is by invitation only.')
            ->and($community->users()->whereKey($person->id)->exists())->toBeFalse();
    });
    planPrivateRace('oak', 'by invitation', function (Community $community, Closure $close): void {
        $person = User::factory()->withUserProfile()->create();
        expect(changesAtTheSameMoment(fn (): string => planRaceJoin($person, $community), $close, PLAN_LOCK))->toBe('done')
            ->and($community->fresh()->join_policy)->toBe(KnowiiCommunityJoinPolicy::Invitation)
            ->and($community->users()->whereKey($person->id)->exists())->toBeTrue();
    });
});

/**
 * A community with an owner, an admin and a member. Acorn has one place in the team here, which the admin has
 *
 * @param  Closure(Community, User, User, User, Closure(User, string): (Closure(): string)): void  $test  The last one: a role for the member, given by this person
 */
function planTeamRace(bool $hasPlans, Closure $test): void
{
    planRace('birch', function (Community $community, User $owner, User $admin) use ($hasPlans, $test): void {
        config()->set('plans.plans.0.limits.team', 1);
        $hasPlans || config()->set('plans', null);
        $member = User::factory()->withUserProfile()->create();
        $community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);
        $test($community, $owner, $admin, $member, static fn (User $by, string $role): Closure => static function () use ($by, $role, $community, $member): string {
            try {
                app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($by->id), Community::query()->findOrFail($community->id), $member->cuid, ['role' => $role]);
            } catch (PlanRefusalException|AuthorizationException|ModelNotFoundException $e) {
                return $e instanceof ModelNotFoundException ? 'no member any more' : $e->getMessage();
            }

            return 'done';
        });
    });
}

test('a role, and an invitation with one, that wait for the end of a plan read the plan of after it', function (string $what) {
    planTeamRace(true, function (Community $community, User $owner, User $admin, User $member, Closure $role) use ($what): void {
        $act = $what === 'a role' ? $role($owner, 'moderator') : static fn (): string => planRaceAnswer(static fn () => app(InvitesCommunityMembers::class)->invite(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['email' => 'new@example.com', 'role' => 'moderator']));
        $answer = changesAtTheSameMoment(fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']), $act, PLAN_LOCK);

        expect($answer)->toStartWith('The one place for admins and moderators is in use.')->and($community->getMemberById($member->id)?->role)->toBe(KnowiiCommunityMemberRole::Member)
            ->and(CommunityInvitation::query()->count())->toBe(0);
    });
})->with(['a role', 'an invitation']);

test('a role that waits for a transfer needs the right of now, with and without plans', function (bool $hasPlans) {
    planTeamRace($hasPlans, function (Community $community, User $owner, User $admin, User $member, Closure $role): void {
        $answer = changesAtTheSameMoment(
            fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']),
            // Only the owner makes an admin
            $role($owner, 'admin'),
            PLAN_LOCK,
        );
        expect($answer)->toBe('You cannot give this role')->and($community->getMemberById($member->id)?->role)->toBe(KnowiiCommunityMemberRole::Member);
    });
})->with(['with plans' => true, 'without plans' => false]);

test('an admin who loses the role at the same moment gives none any more, with and without plans', function (bool $hasPlans) {
    planTeamRace($hasPlans, function (Community $community, User $owner, User $admin, User $member, Closure $role): void {
        $answer = changesAtTheSameMoment(
            fn () => app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $admin->cuid, ['role' => 'member']),
            $role($admin, 'moderator'),
            PLAN_LOCK,
        );
        expect($answer)->toBe('This action is unauthorized.')->and($community->getMemberById($member->id)?->role)->toBe(KnowiiCommunityMemberRole::Member);
    });
})->with(['with plans' => true, 'without plans' => false]);

test('a member who leaves at the same moment gets no role, and the answer says so', function () {
    planTeamRace(false, function (Community $community, User $owner, User $admin, User $member, Closure $role): void {
        $leave = fn () => app(LeavesCommunities::class)->leave(User::query()->findOrFail($member->id), Community::query()->findOrFail($community->id));

        expect(changesAtTheSameMoment($leave, $role($owner, 'moderator'), '/^select .* from "community_members" .* for update$/'))->toBe('no member any more')->and($community->users()->count())->toBe(1);
    });
});

/**
 * A public and open community of two people, which are the two places of Acorn here, and a new person, who comes in by a way with a name:
 * `by themselves`, `with an invitation` or `through a link`
 *
 * @param  Closure(Community, User, Closure(string): (Closure(): string)): void  $test
 */
function planJoinRace(bool $hasPlans, Closure $test): void
{
    planRace('birch', function (Community $community, User $owner) use ($hasPlans, $test): void {
        config()->set('plans.plans.0.limits.members', 2);
        $hasPlans || config()->set('plans', null);
        DB::table('communities')->update(['visibility' => 'public', 'join_policy' => 'open']);
        $person = User::factory()->withUserProfile()->create();
        $link = InviteLink::factory()->create(['community_id' => $community->id]);
        $invitation = $community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Member]);
        $test($community, $owner, static fn (string $way): Closure => static function () use ($way, $person, $community, $link, $invitation): string {
            // Read again on the connection of the act
            $fresh = static fn (): User => User::query()->findOrFail($person->id);
            try {
                match ($way) {
                    'by themselves' => app(JoinsCommunities::class)->join($fresh(), Community::query()->findOrFail($community->id)),
                    'with an invitation' => app(AcceptsCommunityInvitations::class)->accept($fresh(), CommunityInvitation::query()->findOrFail($invitation->id)),
                    'through a link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($fresh(), $link->token),
                };
            } catch (BusinessException $e) {
                return $e->getMessage();
            }

            return 'done';
        });
    });
}

test('a person who joins and waits for the end of a plan reads the plan of after it', function (string $way) {
    planJoinRace(true, function (Community $community, User $owner, Closure $join) use ($way): void {
        $answer = changesAtTheSameMoment(fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']), $join($way), PLAN_LOCK);

        expect($answer)->toContain(' is full at the moment.')->and($community->users()->count())->toBe(1)->and(CommunityInvitation::query()->count())->toBe(1);
    });
})->with(['by themselves', 'with an invitation', 'through a link']);

test('a person who joins and waits for a community that closes does not come in, with and without plans', function (bool $hasPlans) {
    planJoinRace($hasPlans, function (Community $community, User $owner, Closure $join): void {
        DB::table('communities')->update(['plan_key' => 'oak']);
        $close = fn () => app(UpdatesCommunityJoinPolicy::class)->update($owner->fresh(), Community::query()->findOrFail($community->id), ['join_policy' => 'invitation']);

        expect(changesAtTheSameMoment($close, $join('by themselves'), PLAN_LOCK))->toBe('This community is by invitation only. Ask the team for an invitation.')->and($community->users()->count())->toBe(1);
    });
})->with(['with plans' => true, 'without plans' => false]);

test('one person who comes in by two ways at the same moment, without plans: the second way says that they are a member already', function (string $first, string $second) {
    planJoinRace(false, function (Community $community, User $owner, Closure $join) use ($first, $second): void {
        // No lock of the community stops the second one: the unique rule of the members does
        expect(changesAtTheSameMoment($join($first), $join($second), '/^insert into "community_members"/'))->toBe('You are already a member of this community')
            ->and($community->users()->count())->toBe(2);
    });
})->with([
    'by themselves, after an invitation' => ['with an invitation', 'by themselves'],
    'with an invitation, after a join by themselves' => ['by themselves', 'with an invitation'],
    'through a link, after an invitation' => ['with an invitation', 'through a link'],
    'with an invitation, after a link' => ['through a link', 'with an invitation'],
]);

/**
 * An events space of the community, with an event of the owner in a live room that starts after this many hours. Oak is the smallest plan
 * with live rooms
 *
 * @param  Closure(Community, User, Event): void  $test
 */
function planRoomRace(KnowiiEventState $state, float $hours, Closure $test): void
{
    planRace('oak', function (Community $community, User $owner) use ($state, $hours, $test): void {
        roomsConfigured();
        $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
        $start = now()->addMinutes((int) ($hours * 60))->startOfMinute();
        $test($community, $owner, Event::factory()->inSpace($space)->hostedBy($owner)->withRoom()->create(['state' => $state, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour()]));
    });
}

test('an act that gives an event a live room, and waits for the end of a plan, reads the plan of after it', function (KnowiiEventState $state, float $hours, Closure $act, string $words) {
    planRoomRace($state, $hours, function (Community $community, User $owner, Event $event) use ($act, $words): void {
        $before = $event->fresh()->getAttributes();
        $answer = changesAtTheSameMoment(
            fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']),
            fn (): string => planRaceAnswer(fn () => $act($owner->fresh(), Event::query()->findOrFail($event->id))),
            '/from "communities" .* for no key update$/',
        );
        expect($answer)->toStartWith($words)->and($event->fresh()->getAttributes())->toBe($before)->and(Event::query()->count())->toBe(1)->and(RoomSession::query()->exists())->toBeFalse();
    });
})->with([
    'a publication' => [KnowiiEventState::Draft, 24, fn (User $owner, Event $event) => app(SetsEventStates::class)->setState($owner, $event, ['state' => 'published']), 'Live rooms are in the plan'],
    'an event that is over and moves' => [KnowiiEventState::Published, -30, fn (User $owner, Event $event) => app(UpdatesEvents::class)->update($owner, $event, ['starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDay()->addHour()->toIso8601String(), 'time_zone' => 'UTC']), 'Live rooms are in the plan'],
    'a new event' => [KnowiiEventState::Published, 24, fn (User $owner, Event $event) => app(CreatesEvents::class)->create($owner, $event->space, ['title' => 'One more', 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(3)->addHour()->toIso8601String(), 'time_zone' => 'UTC', 'has_room' => true]), 'Live rooms are in the plan'],
    'a room that opens' => [KnowiiEventState::Published, 0.5, fn (User $owner, Event $event) => app(RunsRooms::class)->open($owner, $event), 'The room of this event cannot open: live rooms are in the plan'],
]);

test('the end of a plan waits for a live room that came first, and the next one is refused', function (KnowiiEventState $state, float $hours, Closure $act) {
    planRoomRace($state, $hours, function (Community $community, User $owner, Event $event) use ($act): void {
        $first = null;
        changesAtTheSameMoment(
            function () use ($act, $owner, $event, &$first): void {
                $first = planRaceAnswer(fn () => $act($owner->fresh(), Event::query()->findOrFail($event->id)));
            },
            fn (): bool => CommunityPlan::settle(Community::query()->findOrFail($community->id)),
            '/from "communities" .* for no key update$/',
        );
        expect($first)->toBe('done')->and($community->fresh()->plan_key)->toBe('acorn');
        // What the plan of before gives stops too
        DB::table('communities')->update(['kept_plan_key' => null]);
        $new = ['title' => 'One more', 'starts_at' => now()->addDays(4)->toIso8601String(), 'ends_at' => now()->addDays(4)->addHour()->toIso8601String(), 'time_zone' => 'UTC', 'has_room' => true];
        expect(planRaceAnswer(fn () => app(CreatesEvents::class)->create($owner->fresh(), $event->space, $new)))->toStartWith('Live rooms are in the plan');
    });
})->with([
    'a publication' => [KnowiiEventState::Draft, 24, fn (User $owner, Event $event) => app(SetsEventStates::class)->setState($owner, $event, ['state' => 'published'])],
    'an event that is over and moves' => [KnowiiEventState::Published, -30, fn (User $owner, Event $event) => app(UpdatesEvents::class)->update($owner, $event, ['starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDay()->addHour()->toIso8601String(), 'time_zone' => 'UTC'])],
    'a new event' => [KnowiiEventState::Published, 24, fn (User $owner, Event $event) => app(CreatesEvents::class)->create($owner, $event->space, ['title' => 'One more', 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(3)->addHour()->toIso8601String(), 'time_zone' => 'UTC', 'has_room' => true])],
    'a room that opens' => [KnowiiEventState::Published, 0.5, fn (User $owner, Event $event) => app(RunsRooms::class)->open($owner, $event)],
]);

test('"no room" and "a room" on one event at the same moment: the second one asks with the event of now', function (KnowiiEventState $state) {
    planRoomRace($state, 24, function (Community $community, User $owner, Event $event): void {
        DB::table('communities')->update(['plan_key' => 'acorn']);
        $save = fn (bool $hasRoom): string => planRaceAnswer(fn () => app(UpdatesEvents::class)->update($owner->fresh(), Event::query()->findOrFail($event->id), ['has_room' => $hasRoom]));

        // The event that the second request read has its room still, so alone it would change nothing and ask nothing
        expect($save(true))->toBe('done');
        $answer = changesAtTheSameMoment(fn () => $save(false), fn (): string => $save(true), '/from "events" .* for update$/');
        expect($answer)->toStartWith('Live rooms are in the plan')->and($event->fresh()->has_room)->toBeFalse();
    });
})->with(['published' => [KnowiiEventState::Published], 'a draft' => [KnowiiEventState::Draft]]);
