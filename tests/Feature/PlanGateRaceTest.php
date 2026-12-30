<?php

use App\Actions\Communities\TransferCommunityOwnership;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\ResendsInvitationImports;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Rooms\RunsRooms;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\InviteLinkUnusableException;
use App\Exceptions\PlanRefusalException;
use App\Exceptions\TechnicalException;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\CommunityJoinBlock;
use App\Models\Event;
use App\Models\InvitationImport;
use App\Models\InvitationImportRow;
use App\Models\InviteLink;
use App\Models\MailDelivery;
use App\Models\MemberAlert;
use App\Models\MemberTag;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\CommunityPlan;
use App\Support\MemberAlerts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

// A join by themselves: nobody passes it, with and without plans
const FULL_LOCK = '/from "communities" .* for update$/';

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

/**
 * The owner gives the community to the member while this change is under way. Birch has two places in the team here, and the admin has one.
 * The answer: what the owner is now, or the words of the refusal
 *
 * @param  Closure(Community, User, User): mixed  $change  With the community, the member who is the new owner, and the owner of before
 */
function transferThatWaits(Closure $change, bool $agrees, string $waitsAt = PLAN_LOCK): string
{
    $answer = '';
    planTeamRace(true, function (Community $community, User $owner, User $admin, User $member) use ($change, $agrees, $waitsAt, &$answer): void {
        config()->set('plans.plans.1.limits.team', 2);
        $transfer = static function () use ($community, $owner, $member, $agrees): string {
            try {
                app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $member->cuid, 'password' => 'password', 'accept_member_role' => $agrees]);
            } catch (BusinessException|ValidationException $e) {
                return $e->getMessage();
            }

            return 'done';
        };
        $answer = changesAtTheSameMoment(fn () => $change($community, $member, $owner), $transfer, $waitsAt);
        $isDone = $answer === 'done';
        expect($community->fresh()->owner_id)->toBe($isDone ? $member->id : $owner->id)
            ->and($community->getMemberById($owner->id) !== null)->toBe($isDone);
        $answer = $isDone ? (string) $community->getMemberById($owner->id)?->role->value : $answer;
    });

    return $answer;
}

/**
 * The owner gives a role in the team to this person, which is the last place
 */
function lastPlaceInTheTeam(Community $community, User $owner, User $person): void
{
    app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $person->cuid, ['role' => 'moderator']);
}

test('a transfer that waits reads the team, the new owner and their communities of now', function (Closure $change, bool $agrees, string $answer, string $waitsAt = PLAN_LOCK) {
    expect(transferThatWaits($change, $agrees, $waitsAt))->toBe($answer);
})->with([
    // The new owner leaves this place, and the owner before takes it
    'the new owner gets the last place in the team' => [fn (Community $community, User $member, User $owner) => lastPlaceInTheTeam($community, $owner, $member), false, 'admin'],
    'somebody else gets it, and the owner agreed to nothing' => [function (Community $community, User $member, User $owner): void {
        $community->users()->attach($other = User::factory()->withUserProfile()->create(), ['role' => KnowiiCommunityMemberRole::Member]);
        lastPlaceInTheTeam($community, $owner, $other);
    }, false, TransferCommunityOwnership::BECOMES_A_MEMBER],
    'somebody else gets it, and the owner agreed to become a member' => [function (Community $community, User $member, User $owner): void {
        $community->users()->attach($other = User::factory()->withUserProfile()->create(), ['role' => KnowiiCommunityMemberRole::Member]);
        lastPlaceInTheTeam($community, $owner, $other);
    }, true, 'member'],
    'the new owner leaves' => [fn (Community $community, User $member) => app(LeavesCommunities::class)->leave(User::query()->findOrFail($member->id), Community::query()->findOrFail($community->id)), false, TransferCommunityOwnership::NOT_A_MEMBER],
    // A create locks the row of its account too
    'the new owner makes the last community that one account can own' => [function (Community $community, User $member): void {
        config()->set('communities.max_owned', 1);
        User::query()->whereKey($member->id)->lockForUpdate()->value('id');
        Community::factory()->create(['owner_id' => $member->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    }, false, TransferCommunityOwnership::CANNOT_OWN, '/from "users" .* for update$/'],
]);

test('two runs of the job of a message, or of its email, at the same moment write one line and one email for each manager', function (bool $isAboutTheEmail) {
    // By day: in the quiet hours of the managers no email goes at once
    $this->travelTo('2027-02-01T10:00:00Z');
    planRace('birch', function (Community $community, User $owner, User $admin) use ($isAboutTheEmail): void {
        // The owner and the admin fill it
        config()->set('plans.plans.1.limits.members', 2);
        $alert = MemberAlert::query()->create(['community_id' => $community->id, 'percent' => MemberAlert::FULL, 'used' => 2, 'most' => 2]);
        $run = static fn () => MemberAlerts::tell(MemberAlert::query()->findOrFail($alert->id));
        if ($isAboutTheEmail) {
            $run();
            MailDelivery::query()->update(['status' => KnowiiMailDeliveryStatus::Skipped]);
            $run = static fn () => MemberAlerts::mailAgain($owner, MemberAlert::query()->findOrFail($alert->id));
        }
        changesAtTheSameMoment($run, $run, '/from "users" .* for no key update$/');

        $waits = MailDelivery::query()->where('status', '<>', KnowiiMailDeliveryStatus::Skipped)->pluck('user_id')->all();
        expect(Notification::query()->where('member_alert_id', $alert->id)->pluck('user_id')->all())->toEqualCanonicalizing([$owner->id, $admin->id])
            ->and($waits)->toEqualCanonicalizing($isAboutTheEmail ? [$owner->id] : [$owner->id, $admin->id]);
    });
})->with(['the job' => false, 'an email that is moved' => true]);

test('an owner who gives the community away changes the role of no admin any more', function () {
    planTeamRace(false, function (Community $community, User $owner, User $admin, User $member, Closure $role): void {
        $community->users()->updateExistingPivot($member->id, ['role' => KnowiiCommunityMemberRole::Admin]);
        $answer = changesAtTheSameMoment(
            fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']),
            $role($owner, 'moderator'),
            PLAN_LOCK,
        );
        expect($answer)->toBe('You cannot change the role of this member')->and($community->getMemberById($member->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
    });
});

test('a person who loses the role at the same moment invites nobody with the rights of before', function (string $by, string $role, string $words) {
    planTeamRace(true, function (Community $community, User $owner, User $admin) use ($by, $role, $words): void {
        $inviter = $by === 'the owner' ? $owner : $admin;
        $answer = changesAtTheSameMoment(
            $by === 'the owner'
                ? fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password'])
                : fn () => app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $admin->cuid, ['role' => 'member']),
            static function () use ($inviter, $community, $role): string {
                try {
                    app(InvitesCommunityMembers::class)->invite(User::query()->findOrFail($inviter->id), Community::query()->findOrFail($community->id), ['email' => 'new@example.com', 'role' => $role]);
                } catch (AuthorizationException $e) {
                    return $e->getMessage();
                }

                return 'done';
            },
            PLAN_LOCK,
        );
        expect($answer)->toBe($words)->and(CommunityInvitation::query()->count())->toBe(0);
    });
})->with([
    'an admin, for a member' => ['an admin', 'member', 'This action is unauthorized.'],
    'an admin, for a moderator' => ['an admin', 'moderator', 'This action is unauthorized.'],
    // The owner is an admin now
    'the owner, for an admin' => ['the owner', 'admin', 'You cannot give this role'],
]);

test('a person who loses the role at the same moment sends no file again with the rights of before', function (string $by, string $role, string $words) {
    planTeamRace(false, function (Community $community, User $owner, User $admin) use ($by, $role, $words): void {
        $sender = $by === 'the owner' ? $owner : $admin;
        $import = InvitationImport::factory()->create(['community_id' => $community->id, 'user_id' => $sender->id, 'state' => 'done', 'confirmed_at' => now()->subDays(4), 'finished_at' => now()->subDays(4)]);
        $invitation = $community->communityInvitations()->create(['email' => 'a@example.com', 'role' => $role]);
        InvitationImportRow::factory()->create(['invitation_import_id' => $import->id, 'email' => 'a@example.com', 'role' => $role, 'community_invitation_id' => $invitation->id, 'outcome' => 'sent', 'queued_at' => now()->subDays(4), 'sent_at' => now()->subDays(4), 'queued_count' => 1]);
        $answer = changesAtTheSameMoment(
            $by === 'the owner'
                ? fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password'])
                : fn () => app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $admin->cuid, ['role' => 'member']),
            static function () use ($sender, $import): string {
                try {
                    app(ResendsInvitationImports::class)->resend(User::query()->findOrFail($sender->id), InvitationImport::query()->findOrFail($import->id), ['rows' => 'not_joined']);
                } catch (AuthorizationException $e) {
                    return $e->getMessage();
                }

                return 'done';
            },
            PLAN_LOCK,
        );
        expect($answer)->toBe($words)->and($import->rows()->sole()->queued_count)->toBe(1);
    });
})->with([
    'an admin' => ['an admin', 'member', 'This action is unauthorized.'],
    // The owner is an admin now
    'the owner, with a row for an admin' => ['the owner', 'admin', 'You cannot give the role of every row'],
]);

test('a file that is sent and waits reads the plan, and the rank of the person, of after it', function (string $what, string $role, string $reason) {
    planTeamRace(true, function (Community $community, User $owner, User $admin) use ($what, $role, $reason): void {
        $import = InvitationImport::factory()->create(['community_id' => $community->id, 'user_id' => $owner->id]);
        InvitationImportRow::factory()->create(['invitation_import_id' => $import->id, 'email' => 'a@example.com', 'role' => $role]);
        changesAtTheSameMoment(
            $what === 'the end of a plan'
                ? fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn'])
                : fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']),
            fn () => app(ConfirmsInvitationImports::class)->confirm(User::query()->findOrFail($owner->id), InvitationImport::query()->findOrFail($import->id)),
            PLAN_LOCK,
        );
        expect($import->rows()->sole()->reason?->value)->toBe($reason)->and(CommunityInvitation::query()->count())->toBe(0);
    });
})->with(['the end of a plan' => ['the end of a plan', 'moderator', 'team_full'], 'a transfer' => ['a transfer', 'admin', 'role_not_allowed']]);

test('after a deadlock each act that takes or gives a place runs again, one time', function (string $what, string $statement) {
    $run = static function (Closure $act) use ($statement): void {
        $ended = deadlockOnce($statement);
        expect($act())->toBe('done')->and($ended)->toHaveCount(1);
    };
    match ($what) {
        'a role' => planTeamRace(true, function (Community $community, User $owner, User $admin, User $member, Closure $role) use ($run): void {
            $run($role($owner, 'moderator'));
            expect($community->getMemberById($member->id)?->role)->toBe(KnowiiCommunityMemberRole::Moderator);
        }),
        'a removal' => planTeamRace(true, function (Community $community, User $owner, User $admin, User $member) use ($run): void {
            $run(static fn (): string => planRaceAnswer(static fn () => app(RemovesCommunityMembers::class)->remove($owner->fresh(), $community->fresh(), $member->cuid)));
            expect($community->users()->whereKey($member->id)->exists())->toBeFalse()->and(CommunityJoinBlock::query()->count())->toBe(1);
        }),
        'a leave' => planTeamRace(true, function (Community $community, User $owner, User $admin, User $member) use ($run): void {
            $run(static fn (): string => planRaceAnswer(static fn () => app(LeavesCommunities::class)->leave($member->fresh(), $community->fresh())));
            expect($community->users()->whereKey($member->id)->exists())->toBeFalse();
        }),
        'an invitation' => planTeamRace(true, function (Community $community, User $owner) use ($run): void {
            $run(static fn (): string => planRaceAnswer(static fn () => app(InvitesCommunityMembers::class)->invite($owner->fresh(), $community->fresh(), ['email' => 'new@example.com', 'role' => 'moderator'])));
            expect(CommunityInvitation::query()->count())->toBe(1)->and(DB::table('invitation_mails')->count())->toBe(1);
        }),
        default => planJoinRace(true, function (Community $community, User $owner, Closure $join) use ($run, $what): void {
            $run($join($what));
            expect($community->users()->count())->toBe(2);
        }),
    };
})->with([
    'a role' => ['a role', 'update "community_members"'],
    'a removal' => ['a removal', 'insert into "community_join_blocks"'],
    'a leave' => ['a leave', 'delete from "community_members"'],
    'an invitation' => ['an invitation', 'insert into "community_invitations"'],
    'a join by themselves' => ['by themselves', 'insert into "community_members"'],
    'a join with an invitation' => ['with an invitation', 'delete from "community_invitations"'],
    'a join through a link' => ['through a link', 'insert into "invite_link_uses"'],
]);

test('a member who gets the community while they leave stays its owner, with and without plans', function (bool $hasPlans) {
    planTeamRace($hasPlans, function (Community $community, User $owner, User $admin, User $member): void {
        $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Moss']);
        AccessGroupMemberships::give($group, $member, AccessReason::manual($owner->id));
        $leave = static function () use ($member, $community): string {
            try {
                app(LeavesCommunities::class)->leave(User::query()->findOrFail($member->id), Community::query()->findOrFail($community->id));
            } catch (BusinessException $e) {
                return $e->getMessage();
            }

            return 'done';
        };
        $transfer = fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $member->cuid, 'password' => 'password', 'accept_member_role' => true]);

        expect(changesAtTheSameMoment($transfer, $leave, PLAN_LOCK))->toStartWith('The owner cannot leave the community.')
            ->and($community->fresh()->owner_id)->toBe($member->id)
            // Nothing of the leave stays
            ->and($group->members()->whereKey($member->id)->exists())->toBeTrue();
    });
})->with(['with plans' => true, 'without plans' => false]);

test('the owner who gives the community away while they delete it does not delete the community of the new owner', function (bool $hasPlans) {
    planTeamRace($hasPlans, function (Community $community, User $owner, User $admin, User $member): void {
        $delete = static function () use ($owner, $community): string {
            try {
                app(DeletesCommunities::class)->delete(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id));
            } catch (AuthorizationException) {
                return 'not the owner any more';
            } catch (TechnicalException $e) {
                // The end of the wait for the lock, for the helper
                throw $e->getPrevious() ?? $e;
            }

            return 'done';
        };
        $transfer = fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $member->cuid, 'password' => 'password', 'accept_member_role' => true]);

        expect(changesAtTheSameMoment($transfer, $delete, '/from "communities" .* for update$/'))->toBe('not the owner any more')
            ->and($community->fresh()?->owner_id)->toBe($member->id);
    });
})->with(['with plans' => true, 'without plans' => false]);

test('a member who leaves at the same moment gets no role, and the answer says so', function () {
    planTeamRace(false, function (Community $community, User $owner, User $admin, User $member, Closure $role): void {
        $leave = fn () => app(LeavesCommunities::class)->leave(User::query()->findOrFail($member->id), Community::query()->findOrFail($community->id));

        expect(changesAtTheSameMoment($leave, $role($owner, 'moderator'), PLAN_LOCK))->toBe('no member any more')->and($community->users()->count())->toBe(1);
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
        $answer = changesAtTheSameMoment(fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']), $join($way), $way === 'by themselves' ? FULL_LOCK : PLAN_LOCK);

        expect($answer)->toContain(' is full at the moment.')->and($community->users()->count())->toBe(1)->and(CommunityInvitation::query()->count())->toBe(1);
    });
})->with(['by themselves', 'with an invitation', 'through a link']);

test('a person whose invitation has a role, and who waits for the end of a plan, gets the role only when the plan of after it has a place', function () {
    planJoinRace(true, function (Community $community, User $owner, Closure $join): void {
        config()->set(['plans.plans.0.limits.members' => 9, 'plans.plans.0.limits.team' => 1]);
        CommunityInvitation::query()->update(['role' => 'moderator']);
        $person = User::query()->where('email', CommunityInvitation::query()->sole()->email)->sole();

        expect(changesAtTheSameMoment(fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']), $join('with an invitation'), PLAN_LOCK))->toBe('done')
            ->and($community->getMemberById($person->id)?->role)->toBe(KnowiiCommunityMemberRole::Member);
    });
});

test('a link of a community that is deleted at the same moment does not work any more', function () {
    planJoinRace(true, function (Community $community, User $owner, Closure $join): void {
        expect(fn () => changesAtTheSameMoment(fn () => app(DeletesCommunities::class)->delete(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id)), $join('through a link'), PLAN_LOCK))
            ->toThrow(InviteLinkUnusableException::class);
    });
});

test('a person who joins and waits for a community that closes does not come in, with and without plans', function (bool $hasPlans) {
    planJoinRace($hasPlans, function (Community $community, User $owner, Closure $join): void {
        DB::table('communities')->update(['plan_key' => 'oak']);
        $close = fn () => app(UpdatesCommunityJoinPolicy::class)->update($owner->fresh(), Community::query()->findOrFail($community->id), ['join_policy' => 'invitation']);

        expect(changesAtTheSameMoment($close, $join('by themselves'), FULL_LOCK))->toBe('This community is by invitation only. Ask the team for an invitation.')->and($community->users()->count())->toBe(1);
    });
})->with(['with plans' => true, 'without plans' => false]);

test('one person who comes in by two ways at the same moment, without plans: they are in one time, and an invitation still gives its groups', function (string $first, string $second, string $waitsAt, string $answer) {
    planJoinRace(false, function (Community $community, User $owner, Closure $join) use ($first, $second, $waitsAt, $answer): void {
        $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Course 2026']);
        CommunityInvitation::query()->sole()->accessGroups()->attach($group);

        expect(changesAtTheSameMoment($join($first), $join($second), $waitsAt))->toBe($answer)
            ->and($community->users()->count())->toBe(2)->and($group->members()->count())->toBe(1)->and(CommunityInvitation::query()->count())->toBe(0);
    });
})->with([
    'by themselves, after an invitation' => ['with an invitation', 'by themselves', '/from "communities" .* for update$/', 'You are already a member of this community'],
    'with an invitation, after a join by themselves' => ['by themselves', 'with an invitation', PLAN_LOCK, 'done'],
    'through a link, after an invitation' => ['with an invitation', 'through a link', PLAN_LOCK, 'You are already a member of this community'],
    'with an invitation, after a link' => ['through a link', 'with an invitation', PLAN_LOCK, 'done'],
]);

test('a member whom a manager removes comes back only with an invitation, also at the same moment', function (string $way, bool $hasPlans, bool $isDecision) {
    planJoinRace($hasPlans, function (Community $community, User $owner, Closure $join) use ($way, $isDecision): void {
        $person = User::query()->where('email', CommunityInvitation::query()->sole()->email)->sole();
        $community->users()->attach($person, ['role' => KnowiiCommunityMemberRole::Member]);
        $remove = fn () => app(RemovesCommunityMembers::class)->remove(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $person->cuid, $isDecision ? ['ground' => 'policy_spam', 'note' => 'Ten adverts.'] : []);
        $answer = changesAtTheSameMoment($remove, $join($way), $way === 'by themselves' ? FULL_LOCK : PLAN_LOCK);

        $isBack = $way === 'with an invitation';
        expect($answer)->toBe($isBack ? 'done' : 'You cannot join this community by yourself. Ask the team for an invitation.')
            ->and($community->users()->whereKey($person->id)->exists())->toBe($isBack)
            ->and(CommunityJoinBlock::query()->count())->toBe($isBack ? 0 : 1);
    });
})->with(['by themselves', 'with an invitation', 'through a link'])->with(['with plans' => true, 'without plans' => false])->with(['a removal' => false, 'a removal with a rule' => true]);

test('a removal and a decision that removes the member lock the community before any other row, and a decision that keeps the member does not', function (string $what, string $first) {
    $c = communityWithMembers();
    $case = null;
    if (str_starts_with($what, 'a decision')) {
        app(ReportsContent::class)->report($c['moderator'], $c['community'], ['item_kind' => 'profile', 'item_cuid' => $c['member']->cuid, 'reason' => 'spam']);
        $case = ModerationCase::query()->sole();
    }
    $locks = [];
    DB::listen(static function ($query) use (&$locks): void {
        if (preg_match('/^select .* from "(\w+)" .* (for (?:no key )?update|for (?:key )?share)$/', $query->sql, $found) === 1) {
            $locks[] = "{$found[1]} {$found[2]}";
        }
    });

    $case === null
        ? app(RemovesCommunityMembers::class)->remove($c['owner'], $c['community'], $c['member']->cuid, $what === 'with a rule' ? ['ground' => 'policy_spam', 'note' => 'Ten adverts.'] : [])
        : app(DecidesModerationCases::class)->decide($c['owner'], $c['community'], $case, $what === 'a decision that keeps' ? ['content_action' => 'kept'] : ['content_action' => 'kept', 'remove_member' => true, 'ground' => 'policy_spam', 'note' => 'Ten adverts.']);
    expect($locks[0])->toBe($first)->and($c['community']->users()->whereKey($c['member']->id)->exists())->toBe($what === 'a decision that keeps')
        // The full lock would stop each post and each message of the community, and could meet one of them
        ->and($locks)->not->toContain('communities for update');
})->with([
    ['for another reason', 'communities for no key update'], ['with a rule', 'communities for no key update'], ['a decision', 'communities for no key update'],
    ['a decision that keeps', 'moderation_cases for update'],
]);

test('the people who write in the community do not wait for a removal or for a decision that removes the member', function (string $what) {
    planTeamRace(false, function (Community $community, User $owner, User $admin, User $member) use ($what): void {
        if ($what === 'a decision') {
            app(ReportsContent::class)->report($admin->fresh(), $community, ['item_kind' => 'profile', 'item_cuid' => $member->cuid, 'reason' => 'spam']);
        }
        config(['database.connections.second_change' => config('database.connections.'.(string) config('database.default'))]);
        $other = DB::connection('second_change');
        $other->statement("set lock_timeout = '300ms'");
        // The lock that the insert of a post, a message or an answer takes, at the last step of the removal
        $written = [];
        DB::listen(static function ($query) use (&$written, $other, $community): void {
            if ($written === [] && str_starts_with($query->sql, 'insert into "community_join_blocks"')) {
                $written = $other->select('select id from communities where id = ? for key share', [$community->id]);
            }
        });
        $rule = ['ground' => 'policy_spam', 'note' => 'Ten adverts.'];
        try {
            $what === 'a decision'
                ? app(DecidesModerationCases::class)->decide($owner->fresh(), $community, ModerationCase::query()->sole(), ['content_action' => 'kept', 'remove_member' => true, ...$rule])
                : app(RemovesCommunityMembers::class)->remove($owner->fresh(), $community, $member->cuid, $what === 'with a rule' ? $rule : []);
        } finally {
            DB::purge('second_change');
        }
        expect($written)->toHaveCount(1)->and($community->users()->whereKey($member->id)->exists())->toBeFalse();
    });
})->with(['for another reason', 'with a rule', 'a decision']);

test('a removal reads the right and the member of now, after a change of a role or a transfer at the same moment', function (string $what, array $input) {
    planTeamRace(false, function (Community $community, User $owner, User $admin, User $member, Closure $role) use ($what, $input): void {
        $transfer = fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']);
        [$first, $by, $target] = match ($what) {
            // Who may decide on a report does not always remove members
            'the admin becomes a moderator' => [fn () => app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $admin->cuid, ['role' => 'moderator']), $admin, $member],
            'the admin loses the role' => [fn () => app(UpdatesCommunityMemberRoles::class)->update(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), $admin->cuid, ['role' => 'member']), $admin, $member],
            'the member becomes an admin' => [$role($owner, 'admin'), $admin, $member],
            'the admin becomes the owner' => [$transfer, $owner, $admin],
            // An admin removes no other admin
            'the owner becomes an admin' => [$transfer, $owner, $member],
        };
        $what === 'the owner becomes an admin' && $community->users()->updateExistingPivot($member->id, ['role' => KnowiiCommunityMemberRole::Admin]);
        $answer = changesAtTheSameMoment($first, static function () use ($by, $target, $community, $input): string {
            try {
                app(RemovesCommunityMembers::class)->remove(User::query()->findOrFail($by->id), Community::query()->findOrFail($community->id), $target->cuid, $input);
            } catch (AuthorizationException|BusinessException|ModelNotFoundException) {
                return 'refused';
            }

            return 'done';
        }, PLAN_LOCK);

        expect($answer)->toBe('refused')->and(CommunityJoinBlock::query()->count())->toBe(0)
            ->and($target->fresh()->belongsToCommunity($community->fresh()))->toBeTrue();
    });
})->with(['the admin becomes a moderator', 'the admin loses the role', 'the member becomes an admin', 'the admin becomes the owner', 'the owner becomes an admin'])->with(['for another reason' => [[]], 'with a rule' => [['ground' => 'policy_spam', 'note' => 'Ten adverts.']]]);

test('a removal finds no member when the person leaves, or the community goes, at the same moment', function (string $what, array $input) {
    planTeamRace(false, function (Community $community, User $owner, User $admin, User $member) use ($what, $input): void {
        $first = $what === 'the person leaves'
            ? fn () => app(LeavesCommunities::class)->leave(User::query()->findOrFail($member->id), Community::query()->findOrFail($community->id))
            : fn () => app(DeletesCommunities::class)->delete(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id));
        $answer = changesAtTheSameMoment($first, static function () use ($admin, $member, $community, $input): string {
            try {
                app(RemovesCommunityMembers::class)->remove(User::query()->findOrFail($admin->id), $community, $member->cuid, $input);
            } catch (ModelNotFoundException) {
                return 'not found';
            }

            return 'done';
        }, PLAN_LOCK);

        // A person who left can come back by themselves
        expect($answer)->toBe('not found')->and(CommunityJoinBlock::query()->count())->toBe(0)->and(ModerationCase::query()->count())->toBe(0);
    });
})->with(['the person leaves', 'the community goes'])->with(['for another reason' => [[]], 'with a rule' => [['ground' => 'policy_spam', 'note' => 'Ten adverts.']]]);

test('a removal that cannot write its block removes nobody', function () {
    $c = communityWithMembers();
    CommunityJoinBlock::creating(static fn () => throw new RuntimeException('No block today'));

    expect(fn () => app(RemovesCommunityMembers::class)->remove($c['owner'], $c['community'], $c['member']->cuid))->toThrow(RuntimeException::class, 'No block today')
        ->and($c['community']->users()->whereKey($c['member']->id)->exists())->toBeTrue();
});

test('an admin who becomes the owner at the same moment and accepts an old invitation gets no second place, and gets its tag', function () {
    planTeamRace(true, function (Community $community, User $owner, User $admin): void {
        $old = $community->communityInvitations()->create(['email' => $admin->email, 'role' => KnowiiCommunityMemberRole::Moderator]);
        $old->memberTags()->attach(MemberTag::query()->create(['community_id' => $community->id, 'name' => 'Early', 'color' => 'blue']));
        changesAtTheSameMoment(
            fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']),
            fn () => app(AcceptsCommunityInvitations::class)->accept(User::query()->findOrFail($admin->id), CommunityInvitation::query()->findOrFail($old->id)),
            PLAN_LOCK,
        );
        expect($community->fresh()->owner_id)->toBe($admin->id)->and($community->users()->whereKey($admin->id)->exists())->toBeFalse()
            ->and(CommunityInvitation::query()->count())->toBe(0)->and(DB::table('member_tag_members')->where('user_id', $admin->id)->count())->toBe(1);
    });
});

test('an owner who gives the community away replaces no invitation of an admin any more', function () {
    planTeamRace(true, function (Community $community, User $owner, User $admin): void {
        $community->communityInvitations()->create(['email' => 'new@example.com', 'role' => KnowiiCommunityMemberRole::Admin]);
        $answer = changesAtTheSameMoment(
            fn () => app(TransfersCommunityOwnership::class)->transfer(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $admin->cuid, 'password' => 'password']),
            static function () use ($owner, $community): string {
                try {
                    app(InvitesCommunityMembers::class)->invite(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['email' => 'new@example.com', 'role' => 'member']);
                } catch (AuthorizationException|BusinessException|ValidationException $e) {
                    return $e->getMessage();
                }

                return 'done';
            },
            PLAN_LOCK,
        );
        expect($answer)->toContain('a role that you cannot give')->and(CommunityInvitation::query()->sole()->role)->toBe(KnowiiCommunityMemberRole::Admin);
    });
});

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
