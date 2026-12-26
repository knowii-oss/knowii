<?php

use App\Actions\Programs\MarkStageResult;
use App\ApiRoutes;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\MarksStageResults;
use App\Contracts\Programs\SavesProgramPaths;
use App\Enums\KnowiiProgramState;
use App\Models\Community;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use App\Support\StartedProgram;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * "I have the result" of a stage (#1865, design 4.1): the word of a member about the result, private to them. It decides on
 * nothing: not on the stage, not on the completion of the program, not on the next step.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $this->stages = ProgramStage::factory()->count(2)->ofProgram($this->program)->sequence(['position' => 0, 'title' => 'Collect', 'result' => 'Ten notes'], ['position' => 1, 'title' => 'Connect', 'result' => 'Five links'])->create();
    $this->steps = $this->stages->map(static fn (ProgramStage $stage): ProgramStep => ProgramStep::factory()->inStage($stage)->create(['created_at' => now()->subDay()]));
    $this->travelTo(now()->startOfSecond());
});

/**
 * @param  array<string, mixed>  $body
 */
function resultCall(string $method, string $rest = '', string $role = 'member', array $body = []): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]).$rest, $body);
}

function resultOf(int $stage): string
{
    return '/stages/'.test()->stages[$stage]->cuid.'/result';
}

function resultStart(string $role = 'member'): void
{
    app(FollowsPrograms::class)->start(test()->c[$role], test()->program->fresh(['community']));
}

/**
 * Which stages have the mark of this person, as the API gives them
 *
 * @return list<bool>
 */
function resultsOf(string $role = 'member'): array
{
    return array_column(resultCall('GET', role: $role)->assertOk()->json('data.stages'), 'has_result');
}

test('a member says that they have the result of a stage, once, and takes it back', function () {
    resultStart();
    $day = now();
    foreach ([1, 2] as $time) {
        expect(array_column(resultCall('PUT', resultOf(1))->assertOk()->json('data.stages'), 'has_result'))->toBe([false, true]);
        $this->travel(1)->hours();
    }
    expect(ProgramMark::query()->sole()->only(['user_id', 'community_id', 'program_stage_id', 'marked_at']))->toEqual(['user_id' => $this->c['member']->id, 'community_id' => $this->community->id, 'program_stage_id' => $this->stages[1]->id, 'marked_at' => $day]);

    foreach ([1, 2] as $time) {
        expect(array_column(resultCall('DELETE', resultOf(1))->assertOk()->json('data.stages'), 'has_result'))->toBe([false, false]);
    }
    expect(ProgramMark::query()->count())->toBe(0);
});

test('a mark on a result needs a start, a result and a stage of the program', function () {
    resultCall('PUT', resultOf(0))->assertUnprocessable()->assertJsonPath('message', StartedProgram::START_FIRST);
    resultStart();
    $this->stages[1]->update(['result' => null]);
    resultCall('PUT', resultOf(1))->assertUnprocessable()->assertJsonPath('message', MarkStageResult::NO_RESULT);
    $other = ProgramStage::factory()->ofProgram(Program::factory()->published()->create(['community_id' => $this->community->id]))->create(['result' => 'Another one']);
    foreach (['PUT', 'DELETE'] as $method) {
        resultCall($method, '/stages/'.$other->cuid.'/result')->assertNotFound();
    }

    expect(ProgramMark::query()->count())->toBe(0);
});

test('a program that the managers took back meanwhile takes no mark on a result', function () {
    resultStart();
    $asRead = Program::query()->with('community')->findOrFail($this->program->id);
    $this->program->update(['state' => KnowiiProgramState::Draft]);

    expect(fn () => app(MarksStageResults::class)->mark($this->c['member'], $asRead, $this->stages[0]->cuid))->toThrow(ModelNotFoundException::class)
        ->and(ProgramMark::query()->count())->toBe(0);
});

test('a result decides on nothing: not on its stage, not on the next step and not on the day of completion', function () {
    resultStart();
    $numbers = fn (): array => [array_column(resultCall('GET')->json('data.stages'), 'counts'), resultCall('GET')->json('data.progress')];
    $before = $numbers();
    foreach ([0, 1] as $stage) {
        resultCall('PUT', resultOf($stage))->assertOk();
    }
    expect($numbers())->toBe($before)->and($before[1])->toMatchArray(['done' => 0, 'completed_at' => null, 'next_step' => $this->steps[0]->cuid]);

    // The last step and a result, in one second. Then a new step: to take the result back leaves the day of the last step
    resultCall('DELETE', resultOf(0))->assertOk();
    foreach ($this->steps as $step) {
        app(MarksProgramSteps::class)->mark($this->c['member'], $this->program->fresh(['community']), $step->cuid);
    }
    resultCall('PUT', resultOf(0))->assertOk();
    ProgramStep::factory()->inStage($this->stages[1])->create(['position' => 1]);
    resultCall('DELETE', resultOf(0))->assertOk();
    expect(ProgramEnrolment::query()->sole()->completed_at)->toEqual(now());
});

test('nobody else gets the word of a member about a result', function (string $role) {
    resultStart();
    $before = resultCall('GET', role: $role)->assertOk()->json();
    resultCall('PUT', resultOf(0))->assertOk();

    expect(resultCall('GET', role: $role)->json())->toBe($before)->and(resultsOf($role))->toBe([false, false])->and(resultsOf())->toBe([true, false]);

    // And the mark of another person is their own
    resultStart($role);
    resultCall('PUT', resultOf(1), $role)->assertOk();
    resultCall('DELETE', resultOf(0), $role)->assertOk();
    expect(resultsOf($role))->toBe([false, true])->and(resultsOf())->toBe([true, false]);
})->with(['owner', 'admin']);

test('the mark on a result goes with its stage, and stays while the managers change the rest', function () {
    resultStart();
    foreach ([0, 1] as $stage) {
        resultCall('PUT', resultOf($stage))->assertOk();
    }
    $save = fn (array $stages) => app(SavesProgramPaths::class)->save($this->c['owner'], $this->program->fresh(['community']), ['stages' => $stages]);
    [$first, $second] = [['cuid' => $this->steps[0]->cuid], ['cuid' => $this->steps[1]->cuid]];

    $save([['cuid' => $this->stages[1]->cuid, 'result' => 'Six links', 'steps' => [$first]], ['cuid' => $this->stages[0]->cuid, 'title' => 'Gather', 'steps' => [$second]]]);
    expect(resultsOf())->toBe([true, true]);

    // Without a result there is nothing to have
    $this->stages[1]->update(['result' => null]);
    expect(resultsOf())->toBe([false, true]);
    $this->stages[1]->update(['result' => 'Five links']);

    $save([['cuid' => $this->stages[1]->cuid, 'steps' => [$first, $second]]]);
    expect(resultsOf())->toBe([true])->and(ProgramMark::query()->pluck('program_stage_id')->all())->toBe([$this->stages[1]->id]);
});

test('a member who left takes a result back, and a leave can forget the results of this program', function () {
    resultStart();
    foreach ([0, 1] as $stage) {
        resultCall('PUT', resultOf($stage))->assertOk();
    }
    app(FollowsPrograms::class)->leave($this->c['member'], $this->program, false);
    expect(resultsOf())->toBe([true, true]);
    resultCall('DELETE', resultOf(0))->assertOk();
    expect(resultsOf())->toBe([false, true]);

    app(FollowsPrograms::class)->leave($this->c['member'], $this->program, true);
    expect(ProgramMark::query()->count())->toBe(0);
});

test('a mark on a result writes no log line and sends no live event, and it is a use of the program', function () {
    resultStart();
    $row = DB::table('programs')->where('id', $this->program->id)->first();
    $heard = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$heard) {
        $heard[] = $line->message;
    });
    Event::listen('App\\Events\\*', function (string $name) use (&$heard) {
        $heard[] = $name;
    });
    $this->travel(1)->hours();

    app(MarksStageResults::class)->mark($this->c['member'], $this->program, $this->stages[0]->cuid);
    app(MarksStageResults::class)->unmark($this->c['member'], $this->program, $this->stages[0]->cuid);

    expect($heard)->toBe([])->and(DB::table('programs')->where('id', $this->program->id)->first())->toEqual($row)
        ->and(ProgramEnrolment::query()->sole()->last_activity_at)->toEqual(now());
});

test('a person who started an archived program marks a result', function () {
    resultStart();
    $this->program->update(['state' => KnowiiProgramState::Archived]);

    app(MarksStageResults::class)->mark($this->c['member'], $this->program->fresh(['community']), $this->stages[0]->cuid);

    expect(ProgramMark::query()->sole()->program_stage_id)->toBe($this->stages[0]->id);
});

test('a stage that the member does not see takes no mark', function () {
    resultStart();
    $this->steps[1]->delete();

    expect(fn () => app(MarksStageResults::class)->mark($this->c['member'], $this->program->fresh(['community']), $this->stages[1]->cuid))->toThrow(ModelNotFoundException::class)
        ->and(ProgramMark::query()->count())->toBe(0);
});

test('the word about a result goes with the membership and with the account', function (Closure $leave) {
    resultStart();
    app(MarksStageResults::class)->mark($this->c['member'], $this->program->fresh(['community']), $this->stages[0]->cuid);
    expect(ProgramMark::query()->count())->toBe(1);

    $leave($this->community, $this->c['member']);

    expect(ProgramMark::query()->count())->toBe(0);
})->with([
    'the membership' => [static fn (Community $community, User $member) => $community->removeUser($member)],
    'the account' => [static fn (Community $community, User $member) => $member->forceDelete()],
]);
