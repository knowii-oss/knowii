<?php

use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use App\Support\CommunityPlan;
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
