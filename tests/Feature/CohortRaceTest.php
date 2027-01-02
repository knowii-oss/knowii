<?php

use App\Contracts\Cohorts\ClosesCohorts;
use App\Contracts\Cohorts\CreatesCohorts;
use App\Contracts\Cohorts\DeletesCohorts;
use App\Contracts\Cohorts\KeepsCohortPlaces;
use App\Contracts\Cohorts\OpensCohorts;
use App\Contracts\Cohorts\OpensCohortSpaces;
use App\Contracts\Cohorts\SetsCohortHosts;
use App\Contracts\Cohorts\UpdatesCohorts;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\ConflictException;
use App\Exceptions\PlanRefusalException;
use App\Jobs\TellAboutCohort;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortPlace;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * The cohorts of a program and another change at the same moment (#2062): the one that comes second reads what the first one left. The locks
 * have one order: the community, the program, the accounts, the cohort, the members, the groups. Each race has two real connections.
 */

/**
 * Each act, with the models read again on the connection of the act
 *
 * @return array<string, Closure(): mixed>
 */
function cohortActs(): array
{
    ['community' => $community, 'owner' => $owner, 'admin' => $admin, 'member' => $host, 'moderator' => $other, 'program' => $program, 'cohort' => $cohort] = array_map(static fn ($model) => $model->id, test()->c);
    $person = static fn (int $id): User => User::query()->findOrFail($id);
    $one = static fn (): Cohort => Cohort::query()->findOrFail($cohort);
    $path = static fn (): Program => Program::query()->findOrFail($program);
    $all = static fn (): Community => Community::query()->findOrFail($community);

    return [
        'make a cohort' => fn () => app(CreatesCohorts::class)->create($person($admin), $path(), ['title' => 'Autumn', 'starts_on' => '2027-09-01', 'ends_on' => '2027-10-01']),
        'change it' => fn () => app(UpdatesCohorts::class)->update($person($host), $one(), ['places' => 7]),
        'open it' => fn () => app(OpensCohorts::class)->open($person($host), $one()),
        'close it' => fn () => app(ClosesCohorts::class)->close($person($host), $one()),
        'name the hosts' => fn () => app(SetsCohortHosts::class)->set($person($admin), $one(), ['hosts' => [$person($other)->cuid]]),
        'delete it' => fn () => app(DeletesCohorts::class)->delete($person($admin), $one()),
        'take the program back to draft' => fn () => app(UnpublishesPrograms::class)->unpublish($person($owner), $path()),
        'archive the program' => fn () => app(ArchivesPrograms::class)->archive($person($owner), $path()),
        'delete the program' => fn () => app(DeletesPrograms::class)->delete($person($owner), $path()),
        'the host leaves' => fn () => app(LeavesCommunities::class)->leave($person($host), $all()),
        'the new host leaves' => fn () => app(LeavesCommunities::class)->leave($person($other), $all()),
        'the admin becomes a member' => fn () => app(UpdatesCommunityMemberRoles::class)->update($person($owner), $all(), $person($admin)->cuid, ['role' => 'member']),
        'the plan gets smaller' => fn () => DB::table('communities')->where('id', $community)->update(['plan_key' => 'birch']),
        'delete the community' => fn () => app(DeletesCommunities::class)->delete($person($owner), $all()),
    ];
}

function cohortRaceSetUp(bool $hasCohort = true): void
{
    $c = communityWithMembers();
    DB::table('communities')->update(['plan_key' => 'forest']);
    $program = Program::factory()->published()->create(['community_id' => $c['community']->id]);
    test()->c = [...$c, 'program' => $program, 'cohort' => Cohort::factory()->of($program)->hostedBy($c['member'])->create()];
    // The race is about a program without one
    $hasCohort || DB::table('cohorts')->delete();
}

function cohortAnswer(Closure $act): string
{
    try {
        $act();
    } catch (ConflictException $e) {
        return (string) ($e->getMetadata()['reason'] ?? 'conflict');
    } catch (AuthorizationException|ModelNotFoundException|PlanRefusalException|ValidationException $e) {
        return class_basename($e);
    }

    return 'done';
}

test('the one that comes second reads what the first one left', function (string $first, string $second, string $waitsAt, string $answer, Closure $check, bool $hasCohort = true) {
    // Without plans, two acts of a cohort share the row of the community: the row of the program or of the cohort then makes them wait
    $waitsAt !== 'communities' || plansConfigured();
    withoutTestTransaction(function () use ($first, $second, $waitsAt, $answer, $check, $hasCohort): void {
        cohortRaceSetUp($hasCohort);
        $acts = cohortActs();
        $second = fn (): string => cohortAnswer($acts[$second]);

        expect(changesAtTheSameMoment($acts[$first], $second, "/from \"{$waitsAt}\" .* for /"))->toBe($answer);
        $check();
        // A host is in the group, a person who is no host is not, and nothing is there without its cohort
        expect(AccessGroup::query()->whereNotNull('cohort_id')->count())->toBe(Cohort::query()->count())
            ->and(AccessGroupGrant::query()->where('kind', 'cohort')->whereNull('ended_at')->pluck('user_id')->sort()->values()->all())->toBe(CohortHost::query()->pluck('user_id')->sort()->values()->all());
    });
})->with([
    'a draft again, then a cohort' => ['take the program back to draft', 'make a cohort', 'programs', 'program_not_published', fn () => expect(Cohort::query()->count())->toBe(0), false],
    'a cohort, then a draft again' => ['make a cohort', 'take the program back to draft', 'programs', 'program_has_cohorts', fn () => expect(Program::query()->sole()->state->value)->toBe('published'), false],
    'no program any more, then a cohort' => ['delete the program', 'make a cohort', 'programs', 'ModelNotFoundException', fn () => expect(Cohort::query()->count())->toBe(0), false],
    'a cohort, then no program any more' => ['make a cohort', 'delete the program', 'programs', 'program_has_cohorts', fn () => expect(Program::query()->count())->toBe(1), false],
    'no new people in the program, then the opening' => ['archive the program', 'open it', 'programs', 'program_not_published', fn () => expect(Cohort::query()->sole()->state->value)->toBe('draft')],
    'the host leaves, then opens' => ['the host leaves', 'open it', 'communities', 'AuthorizationException', fn () => expect(Cohort::query()->sole()->state->value)->toBe('draft')],
    'other hosts, then a change by the one of before' => ['name the hosts', 'change it', 'communities', 'AuthorizationException', fn () => expect(Cohort::query()->sole()->places)->toBeNull()],
    'a person leaves, then is a host' => ['the new host leaves', 'name the hosts', 'communities', 'ValidationException', fn () => expect(CohortHost::query()->sole()->user_id)->toBe(test()->c['member']->id)],
    'a person is a host, then leaves' => ['name the hosts', 'the new host leaves', 'communities', 'done', fn () => expect(CohortHost::query()->count())->toBe(0)],
    'another role, then a cohort' => ['the admin becomes a member', 'make a cohort', 'communities', 'AuthorizationException', fn () => expect(Cohort::query()->count())->toBe(1)],
    'another role, then the hosts' => ['the admin becomes a member', 'name the hosts', 'communities', 'AuthorizationException', fn () => expect(CohortHost::query()->sole()->user_id)->toBe(test()->c['member']->id)],
    'another role, then the delete' => ['the admin becomes a member', 'delete it', 'communities', 'AuthorizationException', fn () => expect(Cohort::query()->count())->toBe(1)],
    'a smaller plan, then a cohort' => ['the plan gets smaller', 'make a cohort', 'communities', 'PlanRefusalException', fn () => expect(Cohort::query()->count())->toBe(1)],
    'a smaller plan, then the opening' => ['the plan gets smaller', 'open it', 'communities', 'PlanRefusalException', fn () => expect(Cohort::query()->sole()->state->value)->toBe('draft')],
    'two openings' => ['open it', 'open it', 'cohorts', 'done', fn () => expect(Cohort::query()->sole()->state->value)->toBe('open')],
    'no cohort any more, then a change' => ['delete it', 'change it', 'communities', 'ModelNotFoundException', fn () => expect(Cohort::query()->count())->toBe(0)],
    'no community any more, then a cohort' => ['delete the community', 'make a cohort', 'communities', 'ModelNotFoundException', fn () => expect(Cohort::query()->count() + Program::query()->count())->toBe(0)],
]);

test('two presses at the same moment, and a job that runs again, tell each person one time', function (string $act) {
    withoutTestTransaction(function () use ($act): void {
        cohortRaceSetUp();
        ['cohort' => $cohort, 'member' => $host, 'moderator' => $kept] = $this->c;
        if ($act === 'open it') {
            CohortPlace::query()->create(['cohort_id' => $cohort->id, 'community_id' => $cohort->community_id, 'user_id' => $kept->id, 'given_at' => now()]);
        } else {
            $cohort->update(['state' => 'open', 'opened_at' => now()]);
        }
        $acts = [...cohortActs(), 'keep a place' => fn () => app(KeepsCohortPlaces::class)->keep(User::query()->findOrFail($host->id), Cohort::query()->findOrFail($cohort->id), ['people' => [$kept->cuid]])];

        expect(changesAtTheSameMoment($acts[$act], fn (): string => cohortAnswer($acts[$act]), '/from "cohorts" .* for /'))->toBe('done');
        (new TellAboutCohort([Notification::query()->sole()->id]))->handle();
        expect(Notification::query()->sole()->user_id)->toBe($kept->id)->and(MailDelivery::query()->count())->toBe(1);
    });
})->with(['open it', 'keep a place']);

test('a person who cannot open a space any more opens it for nobody', function (string $second, string $answer) {
    plansConfigured();
    withoutTestTransaction(function () use ($second, $answer): void {
        cohortRaceSetUp();
        ['owner' => $owner, 'admin' => $admin, 'community' => $community, 'program' => $program, 'cohort' => $cohort] = $this->c;
        $community->update(['moderator_permissions' => [...$community->moderatorPermissions(), 'manage_spaces' => true]]);
        [$opened, $closed] = Space::factory()->count(2)->create(['community_id' => $community->id, 'visibility' => KnowiiSpaceVisibility::Groups, 'type' => KnowiiSpaceType::Pages])->all();
        ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->toPage(Page::factory()->inSpace($closed)->create())->create();
        $cohort->accessGroup->spaces()->attach($opened);
        $person = static fn (int $id): User => User::query()->findOrFail($id);
        $one = static fn (): Cohort => Cohort::query()->findOrFail($cohort->id);
        $acts = [
            'open the cohort' => fn () => app(OpensCohorts::class)->open($person($admin->id), $one()),
            'open a space for it' => fn () => app(OpensCohortSpaces::class)->open($person($admin->id), $one(), ['spaces' => [$closed->cuid]]),
        ];

        // A moderator who writes the programs: they change the cohort, and open no space for some groups
        $smaller = fn () => app(UpdatesCommunityMemberRoles::class)->update($person($owner->id), Community::query()->findOrFail($community->id), $admin->cuid, ['role' => 'moderator']);
        expect(changesAtTheSameMoment($smaller, fn (): string => cohortAnswer($acts[$second]), '/from "communities" .* for /'))->toBe($answer);
        expect($one()->state->value)->toBe('draft')->and($cohort->accessGroup->spaces()->pluck('spaces.id')->all())->toBe([$opened->id]);
    });
})->with([
    'the cohort opens' => ['open the cohort', 'cohort_spaces'],
    'a space is opened for it' => ['open a space for it', 'AuthorizationException'],
]);

test('the owner gives the community away, then makes a cohort with the right of before: refused', function () {
    withoutTestTransaction(function (): void {
        cohortRaceSetUp();
        ['owner' => $owner, 'admin' => $admin, 'community' => $community, 'program' => $program] = $this->c;
        $make = fn (): string => cohortAnswer(fn () => app(CreatesCohorts::class)->create(User::query()->findOrFail($owner->id), Program::query()->findOrFail($program->id), ['title' => 'Autumn', 'starts_on' => '2027-09-01', 'ends_on' => '2027-10-01']));
        $gives = transferAsked($owner, $community, $admin);

        $answer = changesAtTheSameMoment(function () use ($gives, $community, $owner): void {
            $gives();
            // The owner of before becomes an admin, and the new one takes that role at once
            $community->users()->updateExistingPivot($owner->id, ['role' => KnowiiCommunityMemberRole::Member]);
        }, $make, '/from "communities" .* for /');
        expect($answer)->toBe('AuthorizationException')->and(Cohort::query()->count())->toBe(1);
    });
});

test('each act takes its locks in the one order', function (string $name) {
    plansConfigured();
    cohortRaceSetUp();
    $act = cohortActs()[$name];
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/ from "(communities|programs|users|cohorts|community_members|access_groups)" .* for (update|no key update|share|key share)$/', strtolower($query->sql), $match) === 1) {
            $locks[] = $match[1];
        }
    });
    $act();

    $firsts = array_values(array_unique($locks));
    expect($firsts)->toBe(array_values(array_intersect(['communities', 'programs', 'users', 'cohorts', 'community_members', 'access_groups'], $firsts)))->toContain('communities', 'cohorts');
})->with(['make a cohort', 'change it', 'open it', 'name the hosts', 'delete it']);

test('the deletion of a community, and of the account of its owner, takes the cohorts', function (string $what) {
    cohortRaceSetUp();
    $what === 'the community'
        ? app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community'])
        : app(DeletesUsers::class)->delete($this->c['owner']);

    foreach (['communities' => 0, 'programs' => 0, 'cohorts' => 0, 'cohort_hosts' => 0, 'access_group_grants' => 0, 'access_group_members' => 0] as $table => $left) {
        expect(DB::table($table)->when($table === 'communities', fn ($rows) => $rows->where('id', $this->c['community']->id))->count())->toBe($left, $table);
    }
})->with(['the community', 'the account of the owner']);
