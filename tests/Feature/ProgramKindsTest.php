<?php

use App\Actions\Programs\MarkProgramSteps;
use App\ApiRoutes;
use App\Contracts\Pages\TracksLessonProgress;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Resources\UserProgramResource;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramCompletion;
use App\Support\ProgramPaths;
use App\Support\ProgramProgress;
use App\Support\RunningPrograms;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * Courses, events, resources and whole spaces as steps of a program (#1865, ADR 0085, design 3.6, 4 and 5.2). The person of
 * the tests is the member of the community.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->travelTo(now()->startOfSecond());
    // The moderator writes the programs too
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
});

/**
 * The word that no answer about a closed step holds: it is in the target and in its space
 */
const KIND_SECRET = 'zebra-crossing';

function kindSpace(KnowiiSpaceType $type, bool $open = true, array $more = []): Space
{
    return Space::factory()->inGroup(test()->group)->create(['type' => $type, 'visibility' => $open ? KnowiiSpaceVisibility::Members : KnowiiSpaceVisibility::Groups, 'name' => 'Space '.KIND_SECRET, 'description' => 'About the '.KIND_SECRET, ...$more]);
}

/**
 * The dates and the state of an event, by the word of the table of cases
 *
 * @return array<string, mixed>
 */
function kindEvent(string $state): array
{
    return match ($state) {
        'to come' => ['starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHour()],
        // It started a while ago
        'now' => ['starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHour()],
        'replay', 'over' => ['starts_at' => now()->subWeek(), 'ends_at' => now()->subWeek()->addHour()],
        'cancelled' => ['starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHour(), 'state' => KnowiiEventState::Cancelled],
        // To come, as most drafts: no other rule takes it out of the count
        'draft' => ['starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHour(), 'state' => KnowiiEventState::Draft],
        'deleted' => ['starts_at' => now()->subWeek(), 'ends_at' => now()->subWeek()->addHour()],
        default => ['starts_at' => now(), 'ends_at' => now()->addHour()],
    };
}

/**
 * Puts the event in this state, with its replay or without one
 */
function kindChangeEvent(Event $event, string $state): Event
{
    $event->update(['state' => KnowiiEventState::Published, ...kindEvent($state)]);
    $event->replay()->delete();
    if ($state === 'replay') {
        Replay::factory()->of($event)->create(['url' => 'https://example.com/'.KIND_SECRET]);
    }

    return $event;
}

/**
 * A step at the end of the stage, of this kind and with a target in this state
 *
 * @param  array<string, mixed>  $more
 * @param  array<string, mixed>  $space
 */
function kindStep(string $kind, string $state = 'there', bool $open = true, array $more = [], array $space = []): ProgramStep
{
    [$of, $target] = match ($kind) {
        'page' => [KnowiiProgramStepKind::Page, Page::factory()->inSpace(kindSpace(KnowiiSpaceType::Pages, $open, $space))->create(['title' => 'Page '.KIND_SECRET])],
        'lesson' => [KnowiiProgramStepKind::Page, Page::factory()->inSpace(kindSpace(KnowiiSpaceType::Course, $open, $space))->create(['title' => 'Lesson '.KIND_SECRET])],
        'resource' => [KnowiiProgramStepKind::Resource, CommunityResource::factory()->create(['space_id' => kindSpace(KnowiiSpaceType::Resources, $open, $space)->id, 'name' => 'Resource '.KIND_SECRET])],
        'event' => [KnowiiProgramStepKind::Event, kindChangeEvent(Event::factory()->inSpace(kindSpace(KnowiiSpaceType::Events, $open, $space))->hostedBy(test()->c['owner'])->create(['title' => 'Event '.KIND_SECRET]), $state)],
        'space' => [KnowiiProgramStepKind::Space, kindSpace(KnowiiSpaceType::Discussion, $open, $space)],
        'course' => [KnowiiProgramStepKind::Space, kindSpace(KnowiiSpaceType::Course, $open, $space)],
    };
    if ($kind === 'course' && $state !== 'without a lesson') {
        // A section heading is no lesson
        foreach ($state === 'with a heading only' ? [KnowiiPageKind::Section] : [KnowiiPageKind::Section, KnowiiPageKind::Page, KnowiiPageKind::Page] as $position => $pageKind) {
            Page::factory()->inSpace($target)->create(['kind' => $pageKind, 'position' => $position, 'title' => 'Lesson '.$position, 'created_at' => now()->subMonth()])->setRelation('space', $target);
        }
    }
    $step = ProgramStep::factory()->inStage(test()->stage)->to($of, $target)->create(['position' => ProgramStep::query()->count(), 'minutes' => 10, 'created_at' => now()->subDay(), ...$more]);
    if ($state === 'deleted') {
        $target->delete();
    }

    return $step->refresh();
}

function kindMember(string $role = 'member'): User
{
    return User::findOrFail(test()->c[$role]->id);
}

/**
 * The person did the item, whatever happened to it since
 */
function kindDone(ProgramStep $step, string $role = 'member'): void
{
    $space = $step->space;
    if ($space?->type === KnowiiSpaceType::Course) {
        foreach (kindLessons($step) as $lesson) {
            kindLessonDone($lesson, $role);
        }

        return;
    }
    DB::table('program_marks')->insert(['user_id' => test()->c[$role]->id, 'community_id' => test()->community->id, (string) $step->kind->column() => $step->targetId(), 'marked_at' => now()->subHour()]);
}

function kindLessonDone(Page $lesson, string $role = 'member'): void
{
    DB::table('lesson_progress')->insert(['user_id' => test()->c[$role]->id, 'community_id' => $lesson->community_id, 'space_id' => $lesson->space_id, 'page_id' => $lesson->id, 'completed_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * @return Collection<int, Page> In their order
 */
function kindLessons(ProgramStep $step): Collection
{
    return Page::query()->with('space.community')->where('space_id', $step->space_id)->where('kind', KnowiiPageKind::Page)->orderBy('position')->get();
}

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function kindCall(string $method, string $rest = '', array $body = [], string $role = 'member', array $abilities = ['*']): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(kindMember($role), $abilities);
    $program = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]);

    return test()->json($method, $program.$rest, $body);
}

/**
 * The steps of the program, as an answer gives them to this person, by their cuid
 *
 * @return array<string, array<string, mixed>>
 */
function kindSteps(string $role = 'member'): array
{
    return collect(kindCall('GET', role: $role)->assertOk()->json('data.stages.0.steps'))->keyBy('cuid')->all();
}

function kindStart(string $role = 'member'): void
{
    app(FollowsPrograms::class)->start(kindMember($role), test()->program);
}

/**
 * The cases of the design (4.2). The screens read the same file (program-steps.spec.ts)
 *
 * @return array<string, array{array<string, mixed>}>
 */
function programStepCases(): array
{
    /** @var list<array<string, mixed>> $cases */
    $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/apps/knowii/src/Components/Programs/step-cases.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_combine(array_column($cases, 'case'), array_map(static fn (array $case): array => [$case], $cases));
}

/**
 * The steps that count for this person, in a list and in the path
 *
 * @return array{int, int}
 */
function kindTotals(string $role = 'member'): array
{
    $read = static fn (): Collection => Program::query()->whereKey(test()->program->id)->with('community')->get();
    ProgramPaths::counts(kindMember($role), $list = $read());
    ProgramPaths::load(kindMember($role), $path = $read(), $role !== 'member');

    return [$list->sole()->counts->steps, $path->sole()->counts->steps];
}

// ---------------------------------------------------------------------------------------------------------------------
// What counts, what "Continue" opens and what completes a program: one table

test('the design has the table of cases that the tests read', function () {
    $word = static fn (?bool $value): string => $value === null ? '-' : ($value ? 'yes' : 'no');
    $rows = array_map(static fn (array $of): string => '| '.implode(' | ', [$of[0]['case'], ...array_map($word, [$of[0]['shown'], $of[0]['counts'], $of[0]['continue'], $of[0]['next'], $of[0]['mark']])]).' |', array_values(programStepCases()));
    $design = (string) preg_replace('/ +/', ' ', (string) file_get_contents(base_path('documentation/design/programs/design.md')));

    expect($design)->toContain(implode("\n", $rows));
});

test('a step counts, is opened and completes the program as the table says', function (array $case) {
    $step = kindStep($case['kind'], $case['state'], $case['open']);
    if ($case['done']) {
        kindDone($step);
    }
    // Another step, which is left: "Continue" goes there when it passes this one
    kindDone($other = kindStep('page'));
    DB::table('program_marks')->where('page_id', $other->page_id)->delete();

    $programs = Program::query()->whereKey($this->program->id)->get();
    ProgramPaths::load(kindMember(), $programs, false);
    $program = $programs->sole();
    $shown = $program->stages->sole()->steps->firstWhere('id', $step->id);
    // A closed course has no state: whether it is done says how many lessons it has now
    $isDone = $case['done'] && $case['shown'];
    $steps = $case['counts'] ? 2 : 1;

    expect($shown !== null)->toBe($case['shown'])
        ->and($program->counts->steps)->toBe($steps)
        ->and($program->counts->minutes)->toBe($steps * 10)
        ->and($program->progress->done)->toBe($isDone ? 1 : 0)
        ->and($program->progress->next?->id)->toBe($case['continue'] ? $step->id : $other->id);
    if ($shown !== null) {
        $answer = $shown->toResource()->resolve();
        // Only an open step says that nobody can do it now
        expect(array_key_exists('counts', $answer))->toBe(! $case['counts']);
    }

    // A list of programs says the same numbers, without the path
    $list = Program::query()->whereKey($this->program->id)->get();
    ProgramPaths::counts(kindMember(), $list);
    expect($list->sole()->counts->steps)->toBe($steps)->and($list->sole()->counts->minutes)->toBe($steps * 10);

    // The day of the completion: nothing that counts is left, and the other step is done
    kindDone($other);
    kindStart();
    expect(ProgramEnrolment::query()->sole()->completed_at !== null)->toBe(! $case['counts'] || $isDone);

    if ($case['mark'] !== null) {
        $status = kindCall('PUT', '/steps/'.$step->cuid.'/mark')->status();
        expect($status)->toBe(match (true) {
            $case['mark'] => 200,
            ! $case['shown'] => 404,
            ! $case['open'] => 403,
            default => 422,
        });
    }
})->with(fn (): array => programStepCases());

test('a mark never makes the progress go back: what a person did counts, whatever happens to the event', function () {
    $event = kindStep('event', 'now');
    kindStep('page');
    kindStart();
    kindCall('PUT', '/steps/'.$event->cuid.'/mark')->assertOk();
    $progress = fn (): array => [kindCall('GET')->json('data.progress.done'), kindCall('GET')->json('data.counts.steps')];
    expect($progress())->toBe([1, 2]);

    // Over without a replay, then cancelled
    $this->travel(2)->hours();
    expect($progress())->toBe([1, 2]);
    $event->event->update(['state' => KnowiiEventState::Cancelled]);
    expect($progress())->toBe([1, 2]);
    // The mark is there already: a second press is no error
    kindCall('PUT', '/steps/'.$event->cuid.'/mark')->assertOk();

    // Taken back, nobody can do it any more
    kindCall('DELETE', '/steps/'.$event->cuid.'/mark')->assertOk();
    expect($progress())->toBe([0, 1]);
});

test('an event that gets its replay is a step again, and a completed program stays completed', function () {
    $event = kindStep('event', 'over');
    $page = kindStep('page');
    kindStart();
    kindCall('PUT', '/steps/'.$page->cuid.'/mark')->assertOk()->assertJsonPath('data.progress.next_step', null);
    expect(kindCall('GET')->json('data.progress.completed_at'))->not->toBeNull();

    Replay::factory()->of($event->event)->create();

    $program = kindCall('GET')->assertJsonPath('data.counts.steps', 2)->assertJsonPath('data.progress.next_step', $event->cuid);
    expect($program->json('data.progress.completed_at'))->not->toBeNull()
        // Left, not new: the step was there before the day
        ->and($program->json('data.progress.new_steps'))->toBe(0);
});

test('an undo takes the day back when nothing that counts is left', function () {
    $event = kindStep('event', 'over');
    kindStart();
    kindCall('PUT', '/steps/'.$event->cuid.'/mark')->assertOk();
    expect(kindCall('GET')->json('data.progress.completed_at'))->not->toBeNull();

    $program = kindCall('DELETE', '/steps/'.$event->cuid.'/mark')->assertOk()->assertJsonPath('data.counts.steps', 0);
    expect($program->json('data.progress'))->completed_at->toBeNull()->done->toBe(0);
});

test('"Continue" passes a draft for the people who write the program too, whatever its hours', function (string $state) {
    $draft = kindStep('event', $state);
    $draft->event->update(['state' => KnowiiEventState::Draft]);
    $page = kindStep('page');
    kindStart('owner');

    expect(kindSteps('owner')[$draft->cuid])->can_open->toBeTrue()->counts->toBeFalse()
        ->and(kindCall('GET', role: 'owner')->json('data.progress.next_step'))->toBe($page->cuid);
})->with(['to come', 'now', 'replay', 'over']);

test('a draft to come does not count for a writer who sees it, in the path and in a list', function () {
    kindStep('event', 'draft');
    kindStep('page');
    expect(kindTotals('owner'))->toBe([1, 1]);
});

test('the mark of another person changes no total', function () {
    kindDone(kindStep('event', 'over'), 'owner');
    kindStep('page');
    expect(kindTotals())->toBe([1, 1]);
});

test('an event that started a while ago and runs now counts, in the path and in a list', function () {
    kindStep('event', 'now');
    kindStep('page');
    expect(kindTotals())->toBe([2, 2]);
});

test('a course with a section heading only does not count, in the path and in a list', function () {
    $step = kindStep('course', 'with a heading only');
    expect(kindSteps()[$step->cuid])->counts->toBeFalse()->course->toBe(['lessons' => 0, 'done' => 0, 'new_lessons' => 0]);
    $list = Program::query()->whereKey($this->program->id)->get();
    ProgramPaths::counts(kindMember(), $list);
    expect($list->sole()->counts->steps)->toBe(0);
});

test('a page load writes the day when time makes the last step impossible', function () {
    kindStep('event', 'now');
    kindDone(kindStep('page'));
    kindStart();
    expect(ProgramEnrolment::query()->sole()->completed_at)->toBeNull();

    $this->travel(2)->hours();
    ProgramCompletion::settleNow(kindMember(), $this->program);

    expect(ProgramEnrolment::query()->sole()->completed_at?->toISOString())->toBe(now()->toISOString());
});

// ---------------------------------------------------------------------------------------------------------------------
// What an answer says of a step

test('an open step of each kind gives its type, its title and what its address needs', function () {
    $course = kindStep('course');
    $event = kindStep('event', 'replay');
    $resource = kindStep('resource');
    $space = kindStep('space', more: ['title' => 'Say hello']);
    $steps = kindSteps();
    $line = ['minutes' => 10, 'required' => true, 'only_if' => null, 'can_open' => true];
    $mine = ['done' => false, 'is_new' => false];
    $in = static fn (Space $of): array => ['cuid' => $of->cuid, 'slug' => $of->slug];

    expect($steps[$course->cuid])->toEqual(['cuid' => $course->cuid, 'type' => 'course', 'title' => 'Space '.KIND_SECRET, ...$line, ...$mine,
        'target' => ['type' => 'course', ...$in($course->space), 'lesson' => ['slug' => kindLessons($course)->first()->slug, 'title' => 'Lesson 1']],
        'course' => ['lessons' => 2, 'done' => 0, 'new_lessons' => 0]])
        ->and($steps[$event->cuid])->toEqual(['cuid' => $event->cuid, 'type' => 'event', 'title' => 'Event '.KIND_SECRET, ...$line, ...$mine,
            'target' => ['type' => 'event', 'cuid' => $event->event->cuid, 'slug' => $event->event->slug, 'space' => $in($event->event->space)],
            // The address of the replay is on the page of the event
            'event' => ['starts_at' => $event->event->starts_at->toJSON(), 'ends_at' => $event->event->ends_at->toJSON(), 'state' => 'published', 'has_replay' => true, 'replay' => 'published']])
        ->and($steps[$resource->cuid])->toEqual(['cuid' => $resource->cuid, 'type' => 'resource', 'title' => 'Resource '.KIND_SECRET, ...$line, ...$mine,
            'target' => ['type' => 'resource', 'cuid' => $resource->communityResource->cuid, 'slug' => $resource->communityResource->slug, 'space' => $in($resource->communityResource->space)],
            'resource_type' => 'article'])
        ->and($steps[$space->cuid])->toEqual(['cuid' => $space->cuid, 'type' => 'space', 'title' => 'Say hello', ...$line, ...$mine,
            'target' => ['type' => 'space', ...$in($space->space), 'space_type' => 'discussion']]);
});

test('a closed step of each kind gives nothing of its target, to a member and to a moderator who writes the program', function (string $kind, bool $locked, string $role) {
    $step = kindStep($kind, $kind === 'event' ? 'replay' : 'there', open: false, space: $locked ? ['name' => 'Advanced', 'show_locked' => true] : []);

    $answer = kindCall('GET', role: $role)->assertOk();
    $space = Space::query()->sole();
    $shown = $answer->json('data.stages.0.steps.0');
    expect($shown)->toEqual([
        'cuid' => $step->cuid, 'type' => $kind, 'title' => null, 'minutes' => 10, 'required' => true, 'only_if' => null, 'can_open' => false, 'done' => false, 'is_new' => false,
        ...($locked ? ['locked_space' => ['cuid' => $space->cuid, 'name' => 'Advanced', 'slug' => $space->slug, 'emoji' => $space->emoji ?? '', 'type' => $space->type->value, 'space_group_cuid' => $this->group->cuid, 'locked' => true]] : []),
        ...($role === 'moderator' ? ['own_title' => null, 'target_title' => null, 'gone' => false] : []),
    ]);
    $target = $step->event ?? $step->communityResource;
    $secrets = [KIND_SECRET, ...($target === null ? [] : [$target->cuid, $target->slug]), ...($locked ? [] : [$space->cuid, $space->slug])];
    foreach ($secrets as $secret) {
        expect($answer->getContent())->not->toContain($secret);
    }
})->with(['course', 'event', 'resource', 'space'])->with(['hidden' => false, 'shown locked' => true])->with(['member', 'moderator']);

test('a closed event and a closed course answer the same whatever happens to them, and the total does not move (rule 3)', function (string $kind, array $states) {
    $step = kindStep($kind, $states[0], open: false);
    kindStep('page');
    kindStart();
    $answers = [];
    foreach ($states as $state) {
        if ($kind === 'event') {
            kindChangeEvent($step->event, $state);
        } elseif ($state === 'without a lesson') {
            Page::query()->where('space_id', $step->space_id)->delete();
        }
        $answers[] = kindCall('GET')->assertOk()->assertJsonPath('data.counts.steps', 2)->json('data');
        $list = Program::query()->whereKey($this->program->id)->get();
        ProgramPaths::counts(kindMember(), $list);
        expect($list->sole()->counts->steps)->toBe(2);
    }

    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
})->with([
    ['event', ['to come', 'now', 'replay', 'over', 'cancelled']],
    ['course', ['with lessons', 'without a lesson']],
]);

test('a closed course says that the person did lessons there, without a number and with nothing about the course', function () {
    $step = kindStep('course', open: false);
    expect(kindSteps()[$step->cuid])->not->toHaveKey('did_lessons');
    kindLessonDone(kindLessons($step)->first());

    $shown = kindSteps()[$step->cuid];
    expect($shown)->did_lessons->toBeTrue()->done->toBeFalse()->not->toHaveKeys(['course', 'target']);

    // One lesson or every one that it has: the same answer
    kindLessonDone(kindLessons($step)->last());
    expect(kindSteps()[$step->cuid])->toBe($shown);
});

test('an event that is a draft is for the people who can see it and write the program', function (string $role, ?array $expected) {
    $draft = kindStep('event', 'draft');
    kindStep('page');
    $shown = kindSteps($role)[$draft->cuid] ?? null;

    // A moderator writes the program and does not see the drafts of others: the step is closed, without a reason, and it counts
    expect($shown === null ? null : ['open' => $shown['can_open'], 'state' => $shown['event']['state'] ?? null, 'counts' => $shown['counts'] ?? true])->toBe($expected);
    if ($role !== 'owner') {
        expect(kindCall('GET', role: $role)->getContent())->not->toContain('Event '.KIND_SECRET)->not->toContain($draft->event->cuid);
    }
    // The list gives the numbers of the page
    $list = Program::query()->whereKey($this->program->id)->get();
    ProgramPaths::counts(kindMember($role), $list);
    expect($list->sole()->counts->steps)->toBe($role === 'moderator' ? 2 : 1)
        ->and(kindCall('GET', role: $role)->json('data.counts.steps'))->toBe($role === 'moderator' ? 2 : 1);
})->with([
    ['member', null],
    ['moderator', ['open' => false, 'state' => null, 'counts' => true]],
    ['owner', ['open' => true, 'state' => 'draft', 'counts' => false]],
]);

test('a draft that a person who writes the programs cannot see is a closed step for them everywhere', function () {
    $draft = kindStep('event', 'draft');
    $page = kindStep('page');
    foreach (['moderator' => true, 'owner' => false] as $role => $isClosedStep) {
        kindStart($role);
        // The line and the path beside the page, where everybody follows the program as a member
        expect(kindVisit(kindPageUrl($page, false), $role)->assertOk()->json('props.inProgram.step'))->toBe($isClosedStep ? 2 : 1);
        $visit = kindVisit(kindPageUrl($page), $role)->assertOk();
        $beside = $visit->json('props.program.data') ?? $visit->json('props.program');
        expect($beside['counts']['steps'])->toBe($isClosedStep ? 2 : 1)
            ->and(array_column($beside['stages'][0]['steps'], 'can_open'))->toBe($isClosedStep ? [false, true] : [true])
            ->and(json_encode($beside))->not->toContain('Event '.KIND_SECRET)->not->toContain($draft->event->cuid);

        // The page is the only thing to do. The program is complete only for the person who has no closed step
        kindCall('PUT', '/steps/'.$page->cuid.'/mark', role: $role)->assertOk();
        $progress = kindCall('GET', role: $role)->json('data.progress');
        expect($progress)->done->toBe(1)->next_step->toBeNull()
            ->and($progress['completed_at'] === null)->toBe($isClosedStep);
    }
    kindCall('PUT', '/steps/'.$draft->cuid.'/mark', role: 'moderator')->assertForbidden();

    // It is published and starts: the step opens, and its mark completes the program
    $draft->event->update(['state' => KnowiiEventState::Published, ...kindEvent('now')]);
    kindCall('PUT', '/steps/'.$draft->cuid.'/mark', role: 'moderator')->assertOk();
    expect(kindCall('GET', role: 'moderator')->json('data.progress'))->done->toBe(2)->completed_at->not->toBeNull();
});

test('the draft of a host who cannot open its space any more is a closed step for them', function () {
    $draft = kindStep('event', 'draft', open: false);
    $draft->event->update(['host_id' => $this->c['moderator']->id]);

    expect(kindSteps('moderator')[$draft->cuid])->can_open->toBeFalse()->title->toBeNull()->not->toHaveKeys(['counts', 'event', 'target'])
        ->and(kindCall('GET', role: 'moderator')->json('data.counts.steps'))->toBe(1);
    $list = Program::query()->whereKey($this->program->id)->get();
    ProgramPaths::counts(kindMember('moderator'), $list);
    expect($list->sole()->counts->steps)->toBe(1);
});

/**
 * A step of this kind whose target exists, with its target field and with what its answer has only for a reader of the kind
 */
dataset('kinds with their ability', [
    'page' => ['page', 'pages:read', []],
    'lesson' => ['lesson', 'pages:read', []],
    'course' => ['course', 'pages:read', ['course']],
    'event' => ['event', 'events:read', ['event']],
    'resource' => ['resource', 'resources:read', ['resource_type']],
    'space' => ['space', 'communities:read', []],
]);

test('a token gets the facts of a target with the ability to read its kind only', function (string $kind, string $ability, array $facts) {
    $step = kindStep($kind, $kind === 'event' ? 'replay' : 'there');
    $all = ['pages:read', 'events:read', 'resources:read', 'communities:read'];
    $read = static fn (array $abilities, string $role = 'member'): array => kindCall('GET', role: $role, abilities: ['programs:read', ...$abilities])->assertOk()->json('data.stages.0.steps.0');
    $full = $read($all);
    expect($full['title'])->toContain(KIND_SECRET)->and($full)->toHaveKeys(['target', ...$facts])->and($read([$ability]))->toBe($full);

    // The words of the program, and what the person did
    $without = ['cuid' => $step->cuid, 'type' => $kind, 'title' => null, 'minutes' => 10, 'required' => true, 'only_if' => null, 'can_open' => true, 'target' => null, ...array_fill_keys($facts, null), 'done' => false, 'is_new' => false];
    $others = array_values(array_diff($all, [$ability]));
    expect($read($others))->toBe($without);
    foreach (['owner', 'moderator'] as $role) {
        expect($read($others, $role))->toBe([...$without, 'own_title' => null, 'target_title' => null, 'gone' => false]);
    }

    $step->update(['title' => 'Do this']);
    $kind === 'lesson' ? kindLessonDone($step->page) : kindDone($step);
    expect($read($others))->toBe([...$without, 'title' => 'Do this', 'done' => true]);
})->with('kinds with their ability');

test('without the ability, a token gets the same step whatever happens to the target', function (string $kind, array $states) {
    $answers = [];
    foreach ($states as $state) {
        $step = kindStep($kind, $state, open: $state !== 'closed', space: $state === 'closed' ? ['name' => 'Advanced', 'show_locked' => true] : []);
        if ($state === 'closed') {
            kindLessonDone(kindLessons($step)->first());
        }
        $answer = collect(kindCall('GET', abilities: ['programs:read'])->assertOk()->json('data.stages.0.steps'))->firstWhere('cuid', $step->cuid);
        unset($answer['cuid'], $answer['can_open']);
        $answers[] = $answer;
    }
    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
})->with([
    ['event', ['to come', 'now', 'replay', 'over', 'cancelled']],
    ['course', ['with lessons', 'without a lesson', 'closed']],
]);

test('a web address is a part of the program: a token needs no other ability for it', function () {
    ProgramStep::factory()->inStage($this->stage)->create(['kind' => KnowiiProgramStepKind::Link, 'url' => 'https://example.com/read', 'title' => 'Read this']);
    expect(kindCall('GET', abilities: ['programs:read'])->json('data.stages.0.steps.0'))->title->toBe('Read this')->target->toBe(['type' => 'link', 'url' => 'https://example.com/read']);
});

test('every answer with steps has the rule of the tokens: also the one of a mark and of a save', function () {
    $step = kindStep('resource');
    kindStart();
    kindStart('owner');
    $abilities = ['programs:read', 'programs:write', 'user:read'];
    $marked = kindCall('PUT', '/steps/'.$step->cuid.'/mark', abilities: $abilities)->assertOk();
    $saved = kindCall('PUT', '/path', ['stages' => [['cuid' => $this->stage->cuid, 'steps' => [['cuid' => $step->cuid]]]]], 'owner', $abilities)->assertOk();
    foreach ([$marked, $saved] as $answer) {
        expect($answer->json('data.stages.0.steps.0'))->target->toBeNull()->title->toBeNull()
            ->and($answer->getContent())->not->toContain(KIND_SECRET);
    }
});

test('a target that was deleted leaves its step to the managers, with the word for its kind', function (string $kind, string $type) {
    $step = kindStep($kind, 'deleted', more: ['title' => 'The third step']);

    expect(kindSteps())->toBe([])
        ->and(kindSteps('owner')[$step->cuid])->toEqual(['cuid' => $step->cuid, 'type' => $type, 'title' => 'The third step', 'minutes' => 10, 'required' => true, 'only_if' => null, 'can_open' => false, 'done' => false, 'is_new' => false, 'own_title' => 'The third step', 'target_title' => null, 'gone' => true]);
})->with([['course', 'space'], ['event', 'event'], ['resource', 'resource'], ['space', 'space']]);

// ---------------------------------------------------------------------------------------------------------------------
// The marks

test('a mark on each kind is of the item: it is there in every program, and the person takes it back', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there');
    $twin = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram(Program::factory()->published()->create(['community_id' => $this->community->id]))->create())->to($step->kind, $step->event ?? $step->communityResource ?? $step->space)->create();
    kindStart();
    app(FollowsPrograms::class)->start(kindMember(), Program::findOrFail($twin->program_id));

    kindCall('PUT', '/steps/'.$step->cuid.'/mark')->assertOk()->assertJsonPath('data.stages.0.steps.0.done', true);
    // Both programs are complete with it
    expect(ProgramMark::query()->sole()->{$step->kind->column()})->toBe($step->targetId())
        ->and(ProgramEnrolment::query()->whereNotNull('completed_at')->count())->toBe(2);

    kindCall('DELETE', '/steps/'.$step->cuid.'/mark')->assertOk()->assertJsonPath('data.stages.0.steps.0.done', false);
    expect(ProgramMark::query()->count())->toBe(0)
        ->and(ProgramEnrolment::query()->whereNotNull('completed_at')->count())->toBe(0);
})->with(['event', 'resource', 'space']);

test('a person takes back their mark on a step that closed since', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there', open: false);
    kindDone($step);
    kindStart();

    kindCall('PUT', '/steps/'.$step->cuid.'/mark')->assertForbidden()->assertJsonPath('message', MarkProgramSteps::CLOSED);
    kindCall('DELETE', '/steps/'.$step->cuid.'/mark')->assertOk();
    expect(ProgramMark::query()->count())->toBe(0);
})->with(['event', 'resource', 'space']);

test('an event is marked from its start on, and a course by its lessons only', function () {
    $event = kindStep('event', 'to come');
    $cancelled = kindStep('event', 'cancelled');
    $course = kindStep('course');
    kindStart();

    kindCall('PUT', '/steps/'.$event->cuid.'/mark')->assertUnprocessable()->assertJsonPath('message', MarkProgramSteps::NOT_STARTED_YET);
    kindCall('PUT', '/steps/'.$cancelled->cuid.'/mark')->assertUnprocessable()->assertJsonPath('message', MarkProgramSteps::CANCELLED);
    foreach (['PUT', 'DELETE'] as $method) {
        kindCall($method, '/steps/'.$course->cuid.'/mark')->assertUnprocessable()->assertJsonPath('message', MarkProgramSteps::BY_ITS_LESSONS);
    }
    expect(ProgramMark::query()->count())->toBe(0);

    $this->travelTo($event->event->starts_at);
    kindCall('PUT', '/steps/'.$event->cuid.'/mark')->assertOk();
});

test('a course is done when each lesson is done, on whatever page the person does it', function () {
    $step = kindStep('course');
    kindStart();
    [$first, $second] = kindLessons($step)->all();
    $track = app(TracksLessonProgress::class);

    $track->complete(kindMember(), $first);
    expect(kindSteps()[$step->cuid])->done->toBeFalse()
        ->course->toBe(['lessons' => 2, 'done' => 1, 'new_lessons' => 0])
        ->target->lesson->toBe(['slug' => $second->slug, 'title' => 'Lesson 2']);

    $track->complete(kindMember(), $second);
    expect(kindSteps()[$step->cuid])->done->toBeTrue()->target->lesson->toBeNull()
        ->and(ProgramEnrolment::query()->sole()->completed_at)->not->toBeNull();

    $track->reopen(kindMember(), $second);
    expect(kindSteps()[$step->cuid])->done->toBeFalse()
        ->and(ProgramEnrolment::query()->sole()->completed_at)->toBeNull();
});

test('a course that gets a lesson is open again, and the lesson is new only for a person who did all the others', function (int $done, int $new) {
    $step = kindStep('course');
    kindStart();
    foreach (kindLessons($step)->take($done) as $lesson) {
        app(TracksLessonProgress::class)->complete(kindMember(), $lesson);
    }
    $this->travel(1)->day();
    Page::factory()->inSpace($step->space)->create(['position' => 9, 'title' => 'The new one']);

    $program = kindCall('GET')->json('data');
    expect($program['stages'][0]['steps'][0])->done->toBeFalse()->course->toBe(['lessons' => 3, 'done' => $done, 'new_lessons' => $new])
        ->and($program['progress'])->next_step->toBe($step->cuid)->done->toBe(0)
        // The day stays
        ->and($program['progress']['completed_at'] !== null)->toBe($done === 2)
        // The step is left, not new: its row says that the lesson is new
        ->and($program['progress']['new_steps'])->toBe(0);
})->with([[0, 0], [1, 0], [2, 1]]);

test('a lesson that was there before the last lesson was done is not new', function () {
    $course = kindStep('course');
    kindStart();
    [$first, $second] = kindLessons($course)->all();
    app(TracksLessonProgress::class)->complete(kindMember(), $first);
    $this->travel(1)->day();
    Page::factory()->inSpace($course->space)->create(['position' => 9]);
    $this->travel(1)->day();
    app(TracksLessonProgress::class)->complete(kindMember(), $second);
    expect(kindSteps()[$course->cuid]['course'])->toBe(['lessons' => 3, 'done' => 2, 'new_lessons' => 0]);
});

test('"I know this already" marks each kind that a person can do now and each lesson of the courses, and its undo takes back these only', function () {
    $course = kindStep('course');
    $others = [kindStep('resource'), kindStep('space'), kindStep('event', 'replay')];
    // Left as they are
    kindStep('event', 'to come');
    kindStep('event', 'over');
    kindStep('event', 'cancelled');
    kindStep('course', 'without a lesson');
    kindStep('space', more: ['required' => false]);
    kindStep('resource', open: false);
    kindStart();
    [$before, $left] = kindLessons($course)->all();
    app(TracksLessonProgress::class)->complete(kindMember(), $before);

    $marked = kindCall('PUT', '/stages/'.$this->stage->cuid.'/marks')->assertOk()->json('metadata');
    expect($marked)->toBe(['marked' => array_map(static fn (ProgramStep $step): string => $step->cuid, [$course, ...$others]), 'marked_lessons' => [$left->cuid]])
        ->and(ProgramMark::query()->count())->toBe(3)
        ->and(LessonProgress::query()->count())->toBe(2);

    // A lesson of a course that is not one of the steps stays
    $foreign = Page::factory()->inSpace(kindSpace(KnowiiSpaceType::Course))->create();
    app(TracksLessonProgress::class)->complete(kindMember(), $foreign);
    kindCall('DELETE', '/stages/'.$this->stage->cuid.'/marks', ['steps' => $marked['marked'], 'lessons' => [...$marked['marked_lessons'], $foreign->cuid]])->assertOk();
    expect(ProgramMark::query()->count())->toBe(0)
        ->and(LessonProgress::query()->orderBy('id')->pluck('page_id')->all())->toBe([$before->id, $foreign->id]);
});

test('a token marks the lessons of a course only with the ability to read pages', function () {
    kindStep('course');
    kindStep('resource');
    kindStart();

    kindCall('PUT', '/stages/'.$this->stage->cuid.'/marks', abilities: ['programs:read'])->assertForbidden();
    expect(ProgramMark::query()->count() + LessonProgress::query()->count())->toBe(0);
    kindCall('PUT', '/stages/'.$this->stage->cuid.'/marks', abilities: ['programs:read', 'pages:read'])->assertOk();
    expect(LessonProgress::query()->count())->toBe(2);
});

test('a token marks an event only with the ability to read events, and gets one answer whatever its state', function () {
    $steps = array_map(static fn (string $state): ProgramStep => kindStep('event', $state), ['to come', 'now', 'over', 'cancelled']);
    kindStart();
    $messages = [];
    foreach ($steps as $step) {
        foreach (['PUT', 'DELETE'] as $method) {
            $messages[] = kindCall($method, '/steps/'.$step->cuid.'/mark', abilities: ['programs:read', 'pages:read'])->assertForbidden()->json('message');
        }
    }
    expect(array_unique($messages))->toBe(['This token cannot mark this step: it needs the ability events:read']);

    // Also a stage whose events cannot be marked now
    $steps[1]->delete();
    kindCall('PUT', '/stages/'.$this->stage->cuid.'/marks', abilities: ['programs:read'])->assertForbidden();
    kindCall('PUT', '/steps/'.$steps[2]->cuid.'/mark', abilities: ['programs:read', 'events:read'])->assertOk();
});

test('a mark locks the space of its item, then the item, then writes', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there');
    kindStart();
    $table = ['event' => 'events', 'resource' => 'community_resources'][$kind];
    $locks = [];
    DB::listen(function ($query) use (&$locks, $table, $step) {
        $name = match (1) {
            preg_match('/from "spaces" .* order by "id" asc for key share$/', $query->sql) => 'space',
            preg_match('/from "'.$table.'" .* order by "id" asc for key share$/', $query->sql) => 'item',
            preg_match('/^insert into "program_marks"/', $query->sql) => 'mark',
            default => null,
        };
        if ($name !== null) {
            $locks[] = $name;
            expect($query->toRawSql())->toMatch('/\b'.$step->targetId().'\b/');
        }
    });
    kindCall('PUT', '/steps/'.$step->cuid.'/mark')->assertOk();

    expect($locks)->toBe(['space', 'item', 'mark']);
})->with(['event', 'resource']);

test('an item that somebody deletes during the mark is not found', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there');
    kindStart();
    $table = ['event' => 'events', 'resource' => 'community_resources', 'space' => 'spaces'][$kind];
    $deleted = false;
    DB::listen(function ($query) use (&$deleted, $table, $step) {
        // After the read of the path, and before the lock of the item
        if (! $deleted && str_contains($query->sql, 'from "programs" where "id" in')) {
            $deleted = true;
            DB::table($table)->where('id', $step->targetId())->delete();
        }
    });

    kindCall('PUT', '/steps/'.$step->cuid.'/mark')->assertNotFound();
    expect($deleted)->toBeTrue()->and(ProgramMark::query()->count())->toBe(0);
})->with(['event', 'resource', 'space']);

test('a leave that forgets takes the marks of each kind, but not the ones on an item of another program of the person', function () {
    $steps = [kindStep('event', 'now'), kindStep('resource'), kindStep('space')];
    $other = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($other)->create())->to(KnowiiProgramStepKind::Resource, $steps[1]->communityResource)->create();
    kindStart();
    app(FollowsPrograms::class)->start(kindMember(), $other);
    app(MarksProgramSteps::class)->markStage(kindMember(), $this->program, $this->stage->cuid);
    expect(ProgramMark::query()->count())->toBe(3);

    kindCall('DELETE', '/enrolment', ['forget' => true])->assertNoContent();
    expect(ProgramMark::query()->sole()->community_resource_id)->toBe($steps[1]->community_resource_id);
});

test('a deleted program takes the marks on the items that no other program holds', function () {
    $steps = [kindStep('event', 'now'), kindStep('resource'), kindStep('space')];
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => $this->community->id]))->create())->to(KnowiiProgramStepKind::Space, $steps[2]->space)->create();
    array_map(kindDone(...), $steps);

    kindCall('DELETE', role: 'owner')->assertNoContent();
    expect(ProgramMark::query()->sole()->space_id)->toBe($steps[2]->space_id);
});

// ---------------------------------------------------------------------------------------------------------------------
// "Continue"

test('"Continue" leads to the page of each kind, with its program in the address', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there');
    kindStart();
    $address = '/community/'.$this->community->slug.'/space/'.match ($kind) {
        'event' => $step->event?->space->slug.'/event/'.$step->event?->slug,
        'resource' => $step->communityResource?->space->slug.'/resource/'.$step->communityResource?->slug,
        'space' => $step->space?->slug,
        // The lesson to go on with, without a stop on the page of the course
        'course' => $step->space?->slug.'/page/'.kindLessons($step)->first()?->slug,
    };

    app('auth')->forgetGuards();
    $this->actingAs(kindMember(), 'web')->get('/community/'.$this->community->slug.'/program/'.$this->program->slug.'/continue')
        ->assertRedirect(url($address).'?program='.$this->program->slug);
})->with(['course', 'event', 'resource', 'space']);

test('"Continue" goes on with the lesson that was open last, and with the first one that is left when it is done', function () {
    $step = kindStep('course');
    kindStart();
    [$first, $second] = kindLessons($step)->all();
    $lesson = fn (): array => kindSteps()[$step->cuid]['target']['lesson'];
    // The words say the lesson that opens
    $of = static fn (Page $page): array => ['slug' => $page->slug, 'title' => $page->title];

    app(FollowsPrograms::class)->visited(kindMember(), $this->program, $step->id, $second->id);
    expect($lesson())->toBe($of($second));
    app(TracksLessonProgress::class)->complete(kindMember(), $second);
    expect($lesson())->toBe($of($first));

    // Another step keeps it
    app(FollowsPrograms::class)->visited(kindMember(), $this->program, $step->id);
    expect(ProgramEnrolment::query()->sole()->last_page_id)->toBe($second->id);
    $second->delete();
    expect(ProgramEnrolment::query()->sole())->last_page_id->toBeNull()->last_step_id->toBe($step->id);
});

test('the home has the program that waits for an event to come, with the event that is first in time', function () {
    $page = kindStep('page');
    $later = kindStep('event', 'to come');
    $first = kindStep('event', 'to come');
    Event::query()->whereKey($first->event_id)->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    // None of them is a day to wait for: optional, cancelled, a draft, closed
    foreach ([['to come', true, ['required' => false]], ['cancelled', true, []], ['draft', true, []], ['to come', false, []]] as [$state, $open, $more]) {
        $other = kindStep('event', $state, $open, $more);
        Event::query()->whereKey($other->event_id)->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
    }
    kindStart();
    $home = function (): ?array {
        app('auth')->forgetGuards();

        return $this->withoutVite()->actingAs(kindMember(), 'web')->get('/community/'.$this->community->slug, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertOk()->json('props.runningProgram');
    };
    // A step to do comes first
    expect($home())->toHaveKey('next.cuid', $page->cuid);
    kindDone($page);
    expect($home())->toHaveKey('next.cuid', $first->cuid)->toHaveKey('next.event.state', 'published')->toHaveKey('next.target.type', 'event');

    // A program with a step to do comes before the one that waits, whatever the person used last
    $busy = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($busy)->create())->create();
    app(FollowsPrograms::class)->start(kindMember(), $busy);
    DB::table('program_enrolments')->where('program_id', $this->program->id)->update(['last_activity_at' => now()->addMinute()]);
    expect($home()['cuid'])->toBe($busy->cuid);
    $busy->update(['state' => KnowiiProgramState::Draft]);

    foreach ([$first, $later] as $step) {
        expect($home())->toHaveKey('next.cuid', $step->cuid);
        Event::query()->whereKey($step->event_id)->update(['state' => KnowiiEventState::Cancelled]);
    }
    // Only a closed event is left: it says nothing of its day
    expect($home())->toBeNull();
});

test('the home takes the last program that waits, never a draft nor an event that is done already, and no more queries', function () {
    $waiting = function (?Program $program = null): array {
        $program ??= Program::factory()->published()->create(['community_id' => $this->community->id]);
        $this->stage = ProgramStage::factory()->ofProgram($program)->create();
        $step = kindStep('event', 'to come');
        $this->travel(1)->minutes();
        app(FollowsPrograms::class)->start(kindMember('owner'), $program);

        return [$program, $step];
    };
    $latest = fn (): ?Program => RunningPrograms::latest(kindMember('owner'), Community::query()->findOrFail($this->community->id));
    [$first] = $waiting();
    [$last, $event] = $waiting();
    expect($latest()?->cuid)->toBe($last->cuid)->not->toBe($first->cuid);

    // The home reads the path as a member does, also for the owner: a draft is not in it
    $draft = kindStep('event', 'draft');
    Event::query()->whereKey($draft->event_id)->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
    // It was moved after the mark
    $done = kindStep('event', 'to come');
    Event::query()->whereKey($done->event_id)->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
    kindDone($done, 'owner');
    $program = $latest();
    expect($program?->cuid)->toBe($last->cuid)
        ->and(ProgramProgress::nextEvent($program)?->cuid)->toBe($event->cuid);

    // The same queries as for a program with a step to do
    $count = function () use ($latest): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        UserProgramResource::make($latest())->resolve();

        return count(DB::getQueryLog());
    };
    $waits = $count();
    Event::query()->whereKey($event->event_id)->update(['starts_at' => now()->subHour()]);
    expect($waits)->toBe($count());
});

test('"Continue" passes an event to come, also when the person opened it last', function () {
    $page = kindStep('page');
    $event = kindStep('event', 'to come');
    kindStart();
    app(FollowsPrograms::class)->visited(kindMember(), $this->program, $event->id);

    expect(kindCall('GET')->json('data.progress.next_step'))->toBe($page->cuid);
    $this->travelTo($event->event->starts_at);
    expect(kindCall('GET')->json('data.progress.next_step'))->toBe($event->cuid);
});

// ---------------------------------------------------------------------------------------------------------------------
// The program beside the page of each kind (design 6.3)

/**
 * The page of the target of a step, with the program in its address or not
 */
function kindPageUrl(ProgramStep $step, bool $withProgram = true): string
{
    $community = test()->community->slug;
    $query = $withProgram ? ['program' => test()->program->slug] : [];
    $target = $step->event ?? $step->communityResource ?? $step->page;

    return match (true) {
        $step->event !== null => route('events.show', ['communitySlug' => $community, 'spaceSlug' => $target->space->slug, 'eventSlug' => $target->slug, ...$query]),
        $step->communityResource !== null => route('resources.show', ['communitySlug' => $community, 'spaceSlug' => $target->space->slug, 'resourceSlug' => $target->slug, ...$query]),
        $step->page !== null => route('pages.show', ['communitySlug' => $community, 'spaceSlug' => $target->space->slug, 'pageSlug' => $target->slug, ...$query]),
        default => route('spaces.show', ['communitySlug' => $community, 'spaceSlug' => $step->space->slug, ...$query]),
    };
}

/**
 * The props of a page, as a link of the application asks for it
 */
function kindVisit(string $url, string $role = 'member'): TestResponse
{
    test()->withoutVite();
    app('auth')->forgetGuards();
    test()->actingAs(kindMember($role), 'web');

    return test()->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
}

test('the page of each kind carries the program of its address, and becomes the step that was open last', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there');
    kindStart();

    $answer = kindVisit(kindPageUrl($step))->assertOk();
    expect($answer->json('props.program.slug'))->toBe($this->program->slug)
        ->and($answer->json('props.program.stages.0.steps.0.cuid'))->toBe($step->cuid)
        ->and($answer->json('props.inProgram'))->toBeNull()
        ->and(ProgramEnrolment::query()->sole())->last_step_id->toBe($step->id)->last_page_id->toBeNull();
})->with(['event', 'resource', 'space', 'course']);

test('without the parameter, and for a person who did not start it, the page of each kind is the one of today', function (string $kind) {
    $step = kindStep($kind, $kind === 'event' ? 'now' : 'there');
    kindStart();

    $line = ['title' => $this->program->title, 'slug' => $this->program->slug, 'step' => 1];
    expect(kindVisit(kindPageUrl($step, false))->assertOk()->json('props'))->program->toBeNull()->inProgram->toBe($line)
        ->and(kindVisit(kindPageUrl($step), 'owner')->assertOk()->json('props'))->program->toBeNull()->inProgram->toBeNull()
        ->and(ProgramEnrolment::query()->sole()->last_step_id)->toBeNull();
})->with(['event', 'resource', 'space', 'course']);

test('a lesson of a whole course carries the program, with the progress of the course, and "Continue" comes back to it', function () {
    kindStep('page');
    $step = kindStep('course');
    kindStart();
    [, $second] = kindLessons($step)->all();
    $url = static fn (array $query): string => route('pages.show', ['communitySlug' => test()->community->slug, 'spaceSlug' => $step->space->slug, 'pageSlug' => $second->slug, ...$query]);

    expect(kindVisit($url([]))->assertOk()->json('props.inProgram.step'))->toBe(2);
    $answer = kindVisit($url(['program' => $this->program->slug]))->assertOk();
    expect($answer->json('props.program.progress.next_step'))->toBeString()
        ->and($answer->json('props.progress.done'))->toBeFalse()
        ->and($answer->json('props.progress.course.total'))->toBe(2)
        ->and(ProgramEnrolment::query()->sole())->last_step_id->toBe($step->id)->last_page_id->toBe($second->id)
        ->and(kindSteps()[$step->cuid]['target']['lesson']['slug'])->toBe($second->slug);

    // A page of a space that is no course is no part of its step
    $pages = kindSpace(KnowiiSpaceType::Pages);
    ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Space, $pages)->create(['position' => 9]);
    $page = Page::factory()->inSpace($pages)->create();
    expect(kindVisit(route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $pages->slug, 'pageSlug' => $page->slug, 'program' => $this->program->slug]))->assertOk()->json('props'))->program->toBeNull()->inProgram->toBeNull();
});

test('the page of another step keeps the lesson that was open last in a course', function () {
    $course = kindStep('course');
    $page = kindStep('page');
    kindStart();
    [, $second] = kindLessons($course)->all();
    kindVisit(route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $course->space->slug, 'pageSlug' => $second->slug, 'program' => $this->program->slug]))->assertOk();
    kindVisit(kindPageUrl($page))->assertOk();
    expect(ProgramEnrolment::query()->sole())->last_step_id->toBe($page->id)->last_page_id->toBe($second->id);
});

test('a visit whose lesson somebody deletes meanwhile still writes its step', function () {
    $course = kindStep('course');
    kindStart();
    $lesson = kindLessons($course)->first();
    $id = $lesson->id;
    $lesson->delete();
    app(FollowsPrograms::class)->visited(kindMember(), $this->program, $course->id, $id);
    expect(ProgramEnrolment::query()->sole())->last_step_id->toBe($course->id)->last_page_id->toBeNull();
});

test('the number of a step in the line is the one of the path: a step that does not count has none and moves no other', function () {
    $draft = kindStep('event', 'draft');
    $over = kindStep('event', 'over');
    kindStep('event', 'over', open: false);
    kindStep('course', 'without a lesson');
    kindStep('space', more: ['required' => false]);
    $resource = kindStep('resource');
    kindStart();
    $number = static fn (ProgramStep $step): ?int => kindVisit(kindPageUrl($step, false))->assertOk()->json('props.inProgram.step');

    // The closed one, then the resource
    expect($number($resource))->toBe(2)
        ->and($number($over))->toBeNull();
    kindCall('PUT', '/steps/'.$over->cuid.'/mark')->assertOk();
    expect($number($resource))->toBe(3)->and($number($over))->toBe(1);

    // The host sees the draft, which is no step of theirs as a member
    kindStart('owner');
    expect(kindVisit(kindPageUrl($draft), 'owner')->assertOk()->json('props'))->program->toBeNull()->inProgram->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// The queries (rule 13)

test('a path takes the same number of queries for 3 steps and for 60, with every kind in every state', function (string $role) {
    $queries = [];
    foreach ([1, 6] as $rounds) {
        for ($round = ProgramStep::query()->count() / 11; $round < $rounds; $round++) {
            array_map(static fn (string $kind) => kindStep($kind), ['page', 'lesson', 'resource', 'space', 'course']);
            kindStep('course', 'without a lesson');
            foreach (['now', 'over', 'cancelled', 'draft'] as $state) {
                kindStep('event', $state);
            }
            kindStep('event', 'over', open: false);
        }
        $count = static function (Closure $read): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $read(Program::query()->whereKey(test()->program->id)->with('community')->get());
            DB::disableQueryLog();

            // Not the read of the program itself, with its community
            return count(DB::getQueryLog()) - 2;
        };
        $queries[] = [$count(fn (Collection $programs) => ProgramPaths::load(kindMember($role), $programs, $role !== 'member')), $count(fn (Collection $programs) => ProgramPaths::counts(kindMember($role), $programs))];
    }

    expect($queries[1])->toBe($queries[0]);
    // The account is read by the test. The replays of the events are one query (#1936)
    expect($queries[0][0] - 1)->toBeLessThanOrEqual(16)->and($queries[0][1] - 1)->toBeLessThanOrEqual(4);
})->with(['member', 'moderator', 'owner']);

test('a closed event and a closed course take the same queries in each state, in the path, in a list and in the line of a page', function (string $kind, array $states, string $role) {
    // The first step of its kind in the program, and no other that asks for the rights of the reader
    $step = kindStep($kind, $states[0], open: false);
    $page = kindStep('page');
    kindStart($role);
    $count = static function (Closure $read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // The first visit of the day writes its date
    kindVisit(kindPageUrl($page, false), $role);

    $queries = [];
    foreach ($states as $state) {
        if ($kind === 'event') {
            kindChangeEvent($step->event, $state);
        } elseif ($state === 'without a lesson') {
            Page::query()->where('space_id', $step->space_id)->delete();
        }
        $programs = static fn (): Collection => Program::query()->whereKey(test()->program->id)->with('community')->get();
        $queries[] = [
            $count(fn () => ProgramPaths::load(kindMember($role), $programs(), $role !== 'member')),
            $count(fn () => ProgramPaths::counts(kindMember($role), $programs())),
            $count(fn () => kindVisit(kindPageUrl($page, false), $role)->assertOk()->assertJsonPath('props.inProgram.step', 2)),
        ];
    }

    expect(array_unique($queries, SORT_REGULAR))->toHaveCount(1);
})->with([
    ['event', ['to come', 'now', 'replay', 'over', 'cancelled']],
    ['course', ['with lessons', 'without a lesson']],
])->with(['member', 'moderator']);

/**
 * A program with one step on hold of each kind: in a space of every member, in one that a group opens, in one whose space group
 * a group opens, and in one that is closed for the member
 */
function kindProgramOnHold(AccessGroup $group): void
{
    $program = Program::factory()->published()->create(['community_id' => test()->community->id]);
    test()->stage = ProgramStage::factory()->ofProgram($program)->create();
    $groupSpace = kindStep('event', 'over', open: false);
    $groupSpace->event->space->accessGroups()->attach($group);
    $opened = SpaceGroup::factory()->create(['community_id' => test()->community->id]);
    $opened->accessGroups()->attach($group);
    kindStep('course', 'without a lesson', open: false, space: ['space_group_id' => $opened->id]);
    kindStep('event', 'cancelled');
    kindStep('event', 'cancelled', open: false);
    kindStep('event', 'draft');
    kindStep('page');
}

test('the catalog takes the same number of queries for 1 and for 20 programs with steps on hold, at most 2 more than without', function (string $role) {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    inGroup($group, $this->c['member']);
    $catalog = function () use ($role): int {
        app('auth')->forgetGuards();
        $this->actingAs(kindMember($role), 'web');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('programs.index', ['communitySlug' => $this->community->slug]), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'Programs/Index',
            'X-Inertia-Partial-Data' => 'programs,canManage',
        ])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // The first visit of the day writes its date
    $catalog();
    $without = $catalog();
    kindProgramOnHold($group);
    $one = $catalog();
    while (Program::query()->count() < 21) {
        kindProgramOnHold($group);
    }

    expect($catalog())->toBe($one)->and($one)->toBeLessThanOrEqual($without + 2);
})->with(['member', 'moderator', 'admin', 'owner']);

test('the numbers of the catalog are the ones of the path, for a step on hold behind each kind of door', function (string $role, int $steps) {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    inGroup($group, $this->c['member']);
    kindProgramOnHold($group);
    $manages = $role !== 'member';
    $read = static fn (): Collection => Program::query()->where('id', '!=', test()->program->id)->get();

    ProgramPaths::counts(kindMember($role), $list = $read());
    ProgramPaths::load(kindMember($role), $paths = $read()->load('community'), $manages);

    expect($list->sole()->counts->steps)->toBe($steps)
        ->and($paths->sole()->counts->steps)->toBe($steps);
})->with([
    // The page and the closed event. A moderator outside the group: also the two spaces of the group, and the draft
    ['member', 2],
    ['moderator', 5],
    ['owner', 1],
]);

// ---------------------------------------------------------------------------------------------------------------------
// The migration

test('the way back of the migration keeps the pages and the links, and the way up gives the same tables again', function () {
    $tables = "('program_steps', 'program_marks', 'program_enrolments', 'spaces', 'events', 'community_resources')";
    $shape = static fn (): array => array_map(static fn (string $query): array => array_map(static fn (object $row): string => implode(' | ', (array) $row), DB::select($query)), [
        'SELECT conrelid::regclass::text, conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid::regclass::text IN '.$tables.' ORDER BY 1, 2',
        'SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN '.$tables.' ORDER BY 1',
        'SELECT table_name, column_name, is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN '.$tables.' ORDER BY 1, 2',
    ]);
    foreach (['page', 'resource', 'space', 'event'] as $kind) {
        kindDone(kindStep($kind));
    }
    $course = kindStep('course');
    kindStart();
    app(FollowsPrograms::class)->visited(kindMember(), $this->program, $course->id, kindLessons($course)->first()->id);
    $before = $shape();

    $migration = require base_path('database/migrations/2026_12_28_100000_add_every_kind_of_program_step.php');
    $migration->down();
    expect(DB::table('program_steps')->pluck('kind')->all())->toBe(['page'])
        ->and(DB::table('program_marks')->pluck('page_id')->all())->toBe([ProgramStep::query()->sole()->page_id])
        ->and(DB::table('program_enrolments')->count())->toBe(1);
    $migration->up();
    expect($shape())->toBe($before);
});
