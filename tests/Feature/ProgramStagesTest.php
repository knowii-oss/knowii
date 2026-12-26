<?php

use App\Actions\Programs\ProgramPublication;
use App\Actions\Programs\SaveProgramPath;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramPaths;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Several stages in a program (#1865, ADR 0085, design 3.2 and 4.2): the save, what a publication asks for, and the numbers
 * that a reader gets of each stage.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->program = Program::factory()->create(['community_id' => $this->community->id, 'outcome' => 'A set of notes that you use each day']);
});

/**
 * Saves these stages as the whole path, as the owner
 *
 * @param  list<array<string, mixed>>  $stages
 */
function saveStages(array $stages, ?int $version = null): Program
{
    return app(SavesProgramPaths::class)->save(test()->c['owner'], test()->program->fresh(['community']), ['stages' => $stages, ...($version === null ? [] : ['expected_version' => $version])]);
}

/**
 * An entry of the body: a stage with these steps
 *
 * @param  list<array<string, mixed>>  $steps
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function stageOf(string $title, array $steps, array $more = []): array
{
    return ['title' => $title, 'result' => 'The result of '.$title, ...$more, 'steps' => $steps];
}

/**
 * An entry of the body: a new step to a web address
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function linkTo(string $title, array $more = []): array
{
    return ['target' => ['type' => 'link', 'url' => 'https://example.com/'.rawurlencode($title)], 'title' => $title, ...$more];
}

/**
 * The stored path: the title of each stage with the titles of its steps, in their order
 *
 * @return list<array{string|null, list<string|null>}>
 */
function storedStages(): array
{
    return test()->program->stages()->with('steps')->get()->map(static fn (ProgramStage $stage): array => [$stage->title, $stage->steps->map(static fn (ProgramStep $step): ?string => $step->title)->all()])->all();
}

function stageNamed(string $title): ProgramStage
{
    return ProgramStage::query()->where('program_id', test()->program->id)->where('title', $title)->sole();
}

function stepNamed(string $title): ProgramStep
{
    return ProgramStep::query()->where('program_id', test()->program->id)->where('title', $title)->sole();
}

/**
 * Stored stages with this number of steps each
 *
 * @return list<ProgramStage>
 */
function stagesInARow(int $count, int $steps = 1): array
{
    $stages = [];
    for ($at = 0; $at < $count; $at++) {
        $stage = ProgramStage::factory()->ofProgram(test()->program)->create(['position' => $at, 'title' => 'Stage '.$at, 'result' => 'Result '.$at]);
        for ($step = 0; $step < $steps; $step++) {
            ProgramStep::factory()->inStage($stage)->create(['position' => $step]);
        }
        $stages[] = $stage;
    }

    return $stages;
}

/**
 * @return array<string, list<string>>
 */
function stagesRefusedWith(Closure $call): array
{
    try {
        $call();
    } catch (BusinessException $exception) {
        return $exception->getErrors();
    }

    return [];
}

test('a program has several stages, with their words and their steps, in the order of the body', function () {
    saveStages([
        stageOf('Collect', [linkTo('One'), linkTo('Two')], ['text' => "First\nthis"]),
        stageOf('Connect', []),
        stageOf('Create', [linkTo('Three')]),
    ]);

    expect(storedStages())->toBe([['Collect', ['One', 'Two']], ['Connect', []], ['Create', ['Three']]])
        ->and(stageNamed('Collect')->only(['position', 'text', 'result']))->toBe(['position' => 0, 'text' => "First\nthis", 'result' => 'The result of Collect'])
        ->and(stageNamed('Create')->position)->toBe(2);

    // The same stages in another order keep their rows, their words and their steps
    $before = ProgramStage::query()->orderBy('id')->pluck('cuid', 'title')->all();
    $entry = static fn (string $title, string ...$steps): array => ['cuid' => stageNamed($title)->cuid, 'steps' => array_map(static fn (string $step): array => ['cuid' => stepNamed($step)->cuid], array_values($steps))];
    saveStages([$entry('Create', 'Three'), $entry('Collect', 'One', 'Two'), $entry('Connect')]);

    expect(storedStages())->toBe([['Create', ['Three']], ['Collect', ['One', 'Two']], ['Connect', []]])
        ->and(ProgramStage::query()->orderBy('id')->pluck('cuid', 'title')->all())->toBe($before);
});

test('a rule about the stages refuses the save, and nothing changes', function (Closure $stages, array $errors) {
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', [linkTo('Two')])]);
    $path = storedStages();

    expect(stagesRefusedWith(fn () => saveStages($stages())))->toBe($errors)
        ->and(storedStages())->toBe($path)
        ->and($this->program->fresh()->version)->toBe(2);
})->with([
    'a stage twice' => [fn () => [['cuid' => stageNamed('Collect')->cuid, 'steps' => []], ['cuid' => stageNamed('Collect')->cuid, 'steps' => []]], ['stages.1.cuid' => [SaveProgramPath::ENTRY_TWICE]]],
    'a stage of another program' => [fn () => [stageOf('One', []), ['cuid' => ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => test()->community->id]))->create()->cuid, 'steps' => []]], ['stages.1.cuid' => [SaveProgramPath::NO_SUCH_STAGE]]],
    'a step in two stages' => [fn () => [stageOf('One', [['cuid' => stepNamed('One')->cuid]]), stageOf('Two', [['cuid' => stepNamed('One')->cuid]])], ['stages.1.steps.0.cuid' => [SaveProgramPath::ENTRY_TWICE]]],
    'a stage too many' => [fn () => array_fill(0, Constants::MAX_STAGES_PER_PROGRAM + 1, ['steps' => []]), ['stages' => ['A program can have at most 12 stages']]],
    'a step too many, over the stages' => [fn () => [stageOf('One', array_fill(0, 60, linkTo('One'))), stageOf('Two', array_fill(0, 41, linkTo('Two')))], ['stages' => ['A program can have at most 100 steps']]],
]);

test('one page is a step of one stage only', function () {
    $page = ['target' => ['type' => 'page', 'cuid' => Page::factory()->inSpace($this->space)->create()->cuid]];

    expect(stagesRefusedWith(fn () => saveStages([stageOf('Collect', [$page]), stageOf('Connect', [$page])])))->toBe(['stages.1.steps.0.target' => [SaveProgramPath::TWICE_IN_THE_PROGRAM]]);
});

test('twelve stages are not too many', function () {
    saveStages(array_map(static fn (int $number): array => stageOf('Stage '.$number, []), range(1, 12)));

    expect(storedStages())->toHaveCount(12);
});

test('a step that moves to another stage keeps its row and the marks of the members, also when its old stage goes', function (bool $staysThere) {
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', [linkTo('Two'), linkTo('Three')])]);
    app(PublishesPrograms::class)->publish($this->c['owner'], $this->program->fresh(['community']));
    $member = User::findOrFail($this->c['member']->id);
    app(FollowsPrograms::class)->start($member, $this->program->fresh(['community']));
    foreach (['Two', 'Three'] as $title) {
        app(MarksProgramSteps::class)->mark($member, $this->program->fresh(['community']), stepNamed($title)->cuid);
    }
    $rows = ProgramStep::query()->orderBy('id')->pluck('title', 'id')->all();
    $marks = ProgramMark::query()->orderBy('id')->pluck('program_step_id')->all();

    $collect = ['cuid' => stageNamed('Collect')->cuid, 'steps' => array_map(static fn (string $title): array => ['cuid' => stepNamed($title)->cuid], $staysThere ? ['One', 'Two'] : ['One', 'Two', 'Three'])];
    saveStages([$collect, ...($staysThere ? [['cuid' => stageNamed('Connect')->cuid, 'steps' => [['cuid' => stepNamed('Three')->cuid]]]] : [])]);

    expect(storedStages())->toBe($staysThere ? [['Collect', ['One', 'Two']], ['Connect', ['Three']]] : [[null, ['One', 'Two', 'Three']]])
        ->and(ProgramStep::query()->orderBy('id')->pluck('title', 'id')->all())->toBe($rows)
        ->and(ProgramMark::query()->orderBy('id')->pluck('program_step_id')->all())->toBe($marks);
})->with(['the old stage stays' => [true], 'the old stage goes' => [false]]);

test('the last stage that is left has no title, and it keeps its other words', function () {
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', [linkTo('Two')])]);

    saveStages([['cuid' => stageNamed('Collect')->cuid, 'steps' => [['cuid' => stepNamed('One')->cuid]]]]);

    expect($this->program->stages()->sole()->only(['title', 'result']))->toBe(['title' => null, 'result' => 'The result of Collect']);
});

test('each change of a stage raises the version, and the same stages again keep it', function (Closure $change, bool $raises) {
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', [linkTo('Two')])]);
    $entries = $this->program->stages()->with('steps')->get()->map(static fn (ProgramStage $stage): array => ['cuid' => $stage->cuid, 'steps' => $stage->steps->map(static fn (ProgramStep $step): array => ['cuid' => $step->cuid])->all()])->all();

    expect(saveStages($change($entries), 2)->version)->toBe($raises ? 3 : 2);
})->with([
    'the same' => [fn (array $stages): array => $stages, false],
    'a title' => [fn (array $stages): array => [[...$stages[0], 'title' => 'Gather'], $stages[1]], true],
    'a result' => [fn (array $stages): array => [$stages[0], [...$stages[1], 'result' => 'Links']], true],
    'the order' => [fn (array $stages): array => array_reverse($stages), true],
    'a new stage' => [fn (array $stages): array => [...$stages, ['steps' => []]], true],
    'a stage that goes' => [fn (array $stages): array => [[...$stages[0], 'steps' => [...$stages[0]['steps'], ...$stages[1]['steps']]]], true],
    'a step in another stage' => [fn (array $stages): array => [[...$stages[0], 'steps' => []], [...$stages[1], 'steps' => [...$stages[0]['steps'], ...$stages[1]['steps']]]], true],
]);

test('a stage that another person added does not go with a save that did not see it', function () {
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', [linkTo('Two')])]);
    $read = $this->program->fresh()->version;
    $mine = [['cuid' => stageNamed('Collect')->cuid, 'title' => 'Mine', 'steps' => []], ['cuid' => stageNamed('Connect')->cuid, 'steps' => []]];
    saveStages([...array_map(static fn (string $title, string $step): array => ['cuid' => stageNamed($title)->cuid, 'steps' => [['cuid' => stepNamed($step)->cuid]]], ['Collect', 'Connect'], ['One', 'Two']), stageOf('Create', [linkTo('Three')])], $read);

    expect(fn () => saveStages($mine, $read))->toThrow(ConflictException::class)
        ->and(fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $this->program->fresh(['community']), ['stages' => $mine, 'expected_version' => $read]))->toThrow(ConflictException::class)
        ->and(storedStages())->toBe([['Collect', ['One']], ['Connect', ['Two']], ['Create', ['Three']]]);
});

test('a publication of several stages asks for a title, a result and a required step in each one', function (array $second, array $errors) {
    saveStages([stageOf('Collect', [linkTo('One')]), $second]);
    $publish = fn (): Program => app(PublishesPrograms::class)->publish($this->c['owner'], $this->program->fresh(['community']));

    expect(stagesRefusedWith($publish))->toBe($errors)
        ->and($this->program->fresh()->state)->toBe($errors === [] ? KnowiiProgramState::Published : KnowiiProgramState::Draft);
})->with([
    'nothing is missing' => [fn () => stageOf('Connect', [linkTo('Two')]), []],
    'no title' => [fn () => stageOf('Connect', [linkTo('Two')], ['title' => null]), ['stages.1.title' => ['Write the title of stage 2.']]],
    'no result' => [fn () => stageOf('Connect', [linkTo('Two')], ['result' => ' ']), ['stages.1.result' => ['Write the result of stage 2.']]],
    'no step' => [fn () => stageOf('Connect', []), ['stages.1.steps' => ['Add a step to stage 2, or delete it.']]],
    'optional steps only' => [fn () => stageOf('Connect', [linkTo('Two', ['required' => false])]), ['stages.1.steps' => ['Choose a required step in stage 2.']]],
    'nothing at all' => [fn () => ['steps' => []], ['stages.1.title' => ['Write the title of stage 2.'], 'stages.1.result' => ['Write the result of stage 2.'], 'stages.1.steps' => ['Add a step to stage 2, or delete it.']]],
]);

test('a program with one stage is published without a result, and one with empty stages needs a step first', function () {
    $publish = fn (): Program => app(PublishesPrograms::class)->publish($this->c['owner'], $this->program->fresh(['community']));
    saveStages([['steps' => []], ['steps' => []]]);
    expect(stagesRefusedWith($publish))->toBe(['stages' => [ProgramPublication::NO_STEP]]);

    saveStages([['steps' => [linkTo('One')]]]);
    expect($publish()->state)->toBe(KnowiiProgramState::Published);
});

test('a published program keeps its stages complete, by each way to save them', function (array $second, string $place) {
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', [linkTo('Two')])]);
    app(PublishesPrograms::class)->publish($this->c['owner'], $this->program->fresh(['community']));
    $stages = [['cuid' => stageNamed('Collect')->cuid, 'steps' => [['cuid' => stepNamed('One')->cuid]]], $second];

    foreach ([fn () => saveStages($stages), fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $this->program->fresh(['community']), ['stages' => $stages])] as $save) {
        expect(array_keys(stagesRefusedWith($save)))->toBe([$place])
            ->and($save)->toThrow(BusinessException::class, ProgramPublication::STAGES_STAY_COMPLETE)
            ->and(storedStages())->toBe([['Collect', ['One']], ['Connect', ['Two']]]);
    }
})->with([
    'no title' => [fn () => stageOf('Connect', [linkTo('New')], ['title' => null]), 'stages.1.title'],
    'no result' => [fn () => stageOf('Connect', [linkTo('New')], ['result' => null]), 'stages.1.result'],
    'no step' => [fn () => stageOf('Connect', []), 'stages.1.steps'],
]);

/**
 * The stages of the program as this person gets them from the API
 *
 * @return array<array<string, mixed>>
 */
function stagesReadBy(string $role): array
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);

    return test()->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]))->assertOk()->json('data');
}

test('each stage gives the numbers of its required steps, and what its reader did', function () {
    saveStages([
        stageOf('Collect', [linkTo('One', ['minutes' => 10]), linkTo('Two', ['minutes' => 5]), linkTo('More', ['minutes' => 60, 'required' => false])]),
        stageOf('Connect', [linkTo('Three', ['minutes' => 20]), linkTo('Four')]),
    ]);
    app(PublishesPrograms::class)->publish($this->c['owner'], $this->program->fresh(['community']));
    $member = User::findOrFail($this->c['member']->id);
    app(FollowsPrograms::class)->start($member, $this->program->fresh(['community']));
    foreach (['Two', 'More'] as $title) {
        app(MarksProgramSteps::class)->mark($member, $this->program->fresh(['community']), stepNamed($title)->cuid);
    }

    expect(array_column(stagesReadBy('member')['stages'], 'counts'))->toBe([['steps' => 2, 'minutes' => 15, 'done' => 1], ['steps' => 2, 'minutes' => null, 'done' => 0]])
        ->and(array_column(stagesReadBy('admin')['stages'], 'counts'))->toBe([['steps' => 2, 'minutes' => 15, 'done' => 0], ['steps' => 2, 'minutes' => null, 'done' => 0]]);
});

test('a stage without a step to show is for the managers only, and the numbers of the list say the same', function (Closure $lose) {
    $event = Event::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events]))->create(['host_id' => $this->c['owner']->id]);
    saveStages([stageOf('Collect', [linkTo('One')]), stageOf('Connect', []), stageOf('Create', [linkTo('Three')])]);
    ProgramStep::factory()->inStage(stageNamed('Connect'))->to(KnowiiProgramStepKind::Event, $event)->create();
    $this->program->update(['state' => KnowiiProgramState::Published, 'published_at' => now()]);
    $counted = function (string $role): array {
        $list = new Collection([$this->program->fresh()]);
        ProgramPaths::counts(User::findOrFail($this->c[$role]->id), $list, $role === 'owner');
        $page = stagesReadBy($role);
        app('auth')->forgetGuards();
        $this->actingAs(User::findOrFail($this->c[$role]->id), 'web');
        $catalog = $this->get(route('programs.index', ['communitySlug' => $this->community->slug]), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->json('props.programs');
        foreach ([$page['counts']['stages'], $list->sole()->counts->stages, $catalog[0]['counts']['stages']] as $stages) {
            expect($stages)->toBe(count($page['stages']));
        }

        return array_column($page['stages'], 'title');
    };
    expect($counted('member'))->toBe(['Collect', 'Connect', 'Create']);

    $lose($event);

    expect($counted('member'))->toBe(['Collect', 'Create'])->and($counted('owner'))->toBe(['Collect', 'Connect', 'Create']);
})->with([
    'its event is deleted' => [fn (Event $event) => $event->delete()],
    'its step is taken out' => [fn () => stageNamed('Connect')->steps()->delete()],
    'its event is a draft' => [fn (Event $event) => $event->update(['state' => KnowiiEventState::Draft])],
]);

/**
 * The bodies that the editor sends: path-stages.spec.ts holds that the editor makes these very ones
 */
test('the server takes each body of the editor, for a draft and for a published program', function (string $name, array $stored, array $after, KnowiiProgramState $state) {
    $file = dirname(__DIR__, 2).'/apps/knowii/src/Components/Programs/editor-bodies.json';
    $bodies = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $this->program->update(['state' => $state, 'published_at' => now()]);
    foreach ([['stageaaaaaaaaaaaaaaaaaaa', 'Collect', 'Ten notes'], ['stagebbbbbbbbbbbbbbbbbbb', 'Connect', 'Five links']] as $at => [$cuid, $title, $result]) {
        if (array_key_exists($at, $stored)) {
            $stage = ProgramStage::factory()->ofProgram($this->program)->create(['cuid' => $cuid, 'position' => $at, 'title' => count($stored) > 1 ? $title : null, 'result' => $result]);
            foreach ($stored[$at] as $position => [$step, $word]) {
                ProgramStep::factory()->inStage($stage)->create(['cuid' => $step, 'position' => $position, 'title' => $word, 'url' => 'https://example.com/'.$word]);
            }
        }
    }
    Sanctum::actingAs(User::findOrFail($this->c['owner']->id), ['*']);

    $this->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $this->program->cuid]), [...$bodies[$name], 'expected_version' => $this->program->version])->assertOk();

    expect(storedStages())->toBe($after)->and(array_keys($bodies))->toHaveCount(4);
})->with([
    'one stage' => ['one stage', [[['stepaaaaaaaaaaaaaaaaaaaa', 'One'], ['stepbbbbbbbbbbbbbbbbbbbb', 'Two']]], [[null, ['One', 'Two']]]],
    'two stages' => ['two stages', [[['stepaaaaaaaaaaaaaaaaaaaa', 'One']], [['stepbbbbbbbbbbbbbbbbbbbb', 'Two']]], [['Collect', ['One']], ['Connect', ['Two']]]],
    'two stages that became one' => ['two stages that became one', [[['stepaaaaaaaaaaaaaaaaaaaa', 'One']], [['stepbbbbbbbbbbbbbbbbbbbb', 'Two']]], [[null, ['One', 'Two']]]],
    'one stage that became two' => ['one stage that became two', [[['stepaaaaaaaaaaaaaaaaaaaa', 'One'], ['stepbbbbbbbbbbbbbbbbbbbb', 'Two']]], [['Collect', ['One']], ['Connect', ['Two']]]],
])->with([KnowiiProgramState::Draft, KnowiiProgramState::Published]);

test('a path takes the same number of queries for 1 stage and for 12, with their results', function (string $role) {
    $queries = [];
    foreach ([1, Constants::MAX_STAGES_PER_PROGRAM] as $total) {
        ProgramStage::query()->where('program_id', $this->program->id)->delete();
        stagesInARow($total, 5);
        $reader = User::findOrFail($this->c[$role]->id);
        $count = static function (Closure $read): int {
            $programs = Program::query()->whereKey(test()->program->id)->with('community')->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $read($programs);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $queries[] = [
            $count(fn (Collection $programs) => ProgramPaths::load($reader, $programs, $role === 'owner')),
            $count(fn (Collection $programs) => ProgramPaths::counts($reader, $programs, $role === 'owner')),
        ];
    }

    expect($queries[1])->toBe($queries[0])->and($queries[0][0])->toBeLessThanOrEqual(15);
})->with(['member', 'owner']);

test('the delete of a stage without a step raises the version', function () {
    [$first, $second] = stagesInARow(2);
    $second->steps()->delete();

    // The stage that stays is the first one still: only the delete is a change
    $saved = saveStages([['cuid' => $first->cuid, 'steps' => [['cuid' => $first->steps()->sole()->cuid]]]]);

    expect($saved->version)->toBe($this->program->version + 1)->and($this->program->stages()->count())->toBe(1);
});

test('"Continue" and the end pass the stages in which nothing can be done', function () {
    $this->program->update(['state' => KnowiiProgramState::Published, 'published_at' => now()]);
    [$optional, $toCome, $closed, $last] = stagesInARow(4, 0);
    $space = fn (string $type, string $visibility = 'members'): Space => Space::factory()->inGroup($this->group)->create(['type' => $type, 'visibility' => $visibility]);
    $event = Event::factory()->inSpace($space('events'))->hostedBy($this->c['owner'])->create(['starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHour()]);
    ProgramStep::factory()->inStage($optional)->create(['required' => false, 'position' => 0]);
    ProgramStep::factory()->inStage($toCome)->to(KnowiiProgramStepKind::Event, $event)->create(['position' => 1]);
    ProgramStep::factory()->inStage($closed)->toPage(Page::factory()->inSpace($space('pages', 'groups'))->create())->create(['position' => 2]);
    $open = ProgramStep::factory()->inStage($last)->create(['position' => 3]);
    $member = User::findOrFail($this->c['member']->id);
    app(FollowsPrograms::class)->start($member, $this->program->fresh(['community']));
    $read = function () use ($member): array {
        app('auth')->forgetGuards();
        Sanctum::actingAs($member, ['*']);
        $data = test()->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]))->assertOk()->json('data');

        return [$data['progress']['next_step'], $data['progress']['done'], $data['counts']['steps'], $data['progress']['completed_at'] !== null, array_map(static fn (array $stage): array => [$stage['counts']['steps'], $stage['counts']['done']], $data['stages'])];
    };
    expect($read())->toBe([$open->cuid, 0, 3, false, [[0, 0], [1, 0], [1, 0], [1, 0]]]);

    app(MarksProgramSteps::class)->mark($member, $this->program->fresh(['community']), $open->cuid);
    // The event to come and the closed step stay: nothing to do now, and no end
    expect($read())->toBe([null, 1, 3, false, [[0, 0], [1, 0], [1, 0], [1, 1]]]);
});
