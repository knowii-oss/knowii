<?php

use App\ApiRoutes;
use App\Contracts\Pages\TracksLessonProgress;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\ProgressQueryException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramCompletion;
use App\Support\RunningPrograms;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The progress of a person in a program (#1864, ADR 0085, points 10 to 12, design 4): the start, the marks, the completion,
 * "Continue" and the leave. The person of the tests is the member of the community.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility = KnowiiSpaceVisibility::Members): Space => Space::factory()->inGroup($this->group)->create(['type' => $type, 'visibility' => $visibility]);
    $this->course = ($this->space)(KnowiiSpaceType::Course);
    $this->guides = ($this->space)(KnowiiSpaceType::Pages);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Notes that work']);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->travelTo(now()->startOfSecond());
    $this->withoutVite();
});

/**
 * A step at the end of the stage: `page`, `lesson`, `link`, `closed` (a page), `closed lesson` or `gone`
 *
 * @param  array<string, mixed>  $more
 */
function progressStep(string $target, array $more = [], ?ProgramStage $stage = null): ProgramStep
{
    $stage ??= test()->stage;
    $page = match ($target) {
        'page' => Page::factory()->inSpace(test()->guides)->create(),
        'lesson' => Page::factory()->inSpace(test()->course)->create(),
        'closed' => Page::factory()->inSpace((test()->space)(KnowiiSpaceType::Pages, KnowiiSpaceVisibility::Groups))->create(),
        'closed lesson' => Page::factory()->inSpace((test()->space)(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Groups))->create(),
        default => null,
    };
    $factory = ProgramStep::factory()->inStage($stage);

    // It came before the start of the person: a later one is new
    return ($target === 'link' ? $factory : $factory->toPage($page))->create(['position' => ProgramStep::query()->count(), 'created_at' => now()->subDay(), ...$more]);
}

function progressUrl(string $rest = '', ?Program $program = null): string
{
    $program ??= test()->program;

    return ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $program->community->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]).$rest;
}

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function progressCall(string $method, string $rest = '', array $body = [], string $role = 'member', array $abilities = ['*'], ?Program $program = null): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), $abilities);

    return test()->json($method, progressUrl($rest, $program), $body);
}

function progressStart(?Program $program = null, string $role = 'member'): void
{
    app(FollowsPrograms::class)->start(test()->c[$role], $program ?? test()->program);
}

function progressMark(ProgramStep $step, string $role = 'member'): void
{
    app(MarksProgramSteps::class)->mark(test()->c[$role], $step->stage->program, $step->cuid);
}

function progressUnmark(ProgramStep $step, string $role = 'member'): void
{
    app(MarksProgramSteps::class)->unmark(test()->c[$role], $step->stage->program, $step->cuid);
}

/**
 * The progress of the person in the program, as the answer gives it
 *
 * @return array<string, mixed>
 */
function progressNow(?Program $program = null, string $role = 'member'): array
{
    return progressCall('GET', role: $role, program: $program)->assertOk()->json('data.progress');
}

function progressEnrolment(string $role = 'member', ?Program $program = null): ?ProgramEnrolment
{
    return ProgramEnrolment::query()->where('user_id', test()->c[$role]->id)->where('program_id', ($program ?? test()->program)->id)->first();
}

/**
 * @param  array<string, string>  $headers
 */
function progressVisit(string $rest = '', array $headers = [], string $method = 'GET', string $role = 'member'): TestResponse
{
    app('auth')->forgetGuards();
    // The page itself as the application asks for it: the answer then holds the props
    $headers = [...$headers, ...($rest === '' && $method === 'GET' ? ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())] : [])];

    return test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web')->call($method, '/community/'.test()->community->slug.'/program/'.test()->program->slug.$rest, server: array_combine(
        array_map(static fn (string $name): string => 'HTTP_'.strtoupper(str_replace('-', '_', $name)), array_keys($headers)), array_values($headers),
    ));
}

// ---------------------------------------------------------------------------------------------------------------------
// To start and to leave
// ---------------------------------------------------------------------------------------------------------------------

test('a member starts a published program once, and a second start keeps the first date', function (string $role) {
    $first = progressStep('page', ['minutes' => 5]);

    $before = progressCall('GET', role: $role)->assertOk()->json('data');
    expect($before['can_start'])->toBeTrue()
        ->and($before['progress'])->toBe(['started_at' => null, 'completed_at' => null, 'done' => 0, 'next_step' => $first->cuid, 'new_steps' => 0]);

    $answer = progressCall('PUT', '/enrolment', role: $role)->assertOk()->json('data.progress');
    $start = now();
    expect($answer['started_at'])->toBe($start->toJSON());

    $this->travel(3)->days();
    expect(progressCall('PUT', '/enrolment', role: $role)->assertOk()->json('data.progress.started_at'))->toBe($start->toJSON())
        ->and(ProgramEnrolment::query()->count())->toBe(1);
})->with(['member', 'moderator', 'admin', 'owner']);

test('nobody starts a draft or an archived program', function (KnowiiProgramState $state, string $role, int $status) {
    progressStep('page');
    $this->program->update(['state' => $state]);

    progressCall('PUT', '/enrolment', role: $role)->assertStatus($status);
    if ($status !== 404) {
        expect(progressCall('GET', role: $role)->json('data.can_start'))->toBeFalse();
    }
    expect(ProgramEnrolment::query()->count())->toBe(0);
})->with([
    [KnowiiProgramState::Draft, 'member', 404],
    [KnowiiProgramState::Draft, 'owner', 403],
    [KnowiiProgramState::Archived, 'member', 403],
]);

test('each route of the progress gives the answer of an unknown program to a person who does not see it', function (string $method, string $rest) {
    $step = progressStep('page');
    $rest = str_replace(['{step}', '{stage}'], [$step->cuid, $this->stage->cuid], $rest);
    $unknown = progressCall($method, $rest, role: 'outsider')->assertNotFound()->getContent();
    $foreign = Program::factory()->published()->create();
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->c['member'], ['*']);
    $url = str_replace($this->program->cuid, $foreign->cuid, progressUrl($rest));

    expect($this->json($method, $url)->assertNotFound()->getContent())->toBe($unknown);
    $this->program->update(['state' => KnowiiProgramState::Draft]);
    expect(progressCall($method, $rest)->assertNotFound()->getContent())->toBe($unknown);
})->with([['PUT', '/enrolment'], ['DELETE', '/enrolment'], ['PUT', '/steps/{step}/mark'], ['DELETE', '/steps/{step}/mark'], ['PUT', '/stages/{stage}/marks'], ['DELETE', '/stages/{stage}/marks']]);

test('a leave takes the start away and keeps the marks: a new start finds them', function () {
    [$page, $lesson, $link] = [progressStep('page'), progressStep('lesson'), progressStep('link')];
    progressStart();
    array_map(progressMark(...), [$page, $lesson, $link]);

    progressCall('DELETE', '/enrolment')->assertNoContent();
    progressCall('DELETE', '/enrolment')->assertNoContent();
    expect(progressEnrolment())->toBeNull()
        ->and(progressNow())->toMatchArray(['started_at' => null, 'done' => 3]);

    progressCall('PUT', '/enrolment')->assertOk()->assertJsonPath('data.progress.done', 3);
});

test('a leave can forget the marks: not the lessons, and not a page of another program that the person started', function () {
    [$page, $shared, $lesson, $link] = [progressStep('page'), progressStep('page'), progressStep('lesson'), progressStep('link')];
    $orphan = Page::factory()->inSpace($this->guides)->create();
    $elsewhere = Page::factory()->inSpace($this->guides)->create();
    foreach ([[$shared->page, true], [$elsewhere, false]] as [$target, $isStarted]) {
        $program = Program::factory()->published()->create(['community_id' => $this->community->id]);
        ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->toPage($target)->create();
        $isStarted && progressStart($program);
    }
    progressStart();
    progressStart(role: 'admin');
    array_map(progressMark(...), [$page, $shared, $lesson, $link]);
    progressMark($page, 'admin');
    foreach ([$orphan, $elsewhere] as $marked) {
        ProgramMark::query()->create(['user_id' => $this->c['member']->id, 'community_id' => $this->community->id, 'page_id' => $marked->id, 'marked_at' => now()]);
    }

    progressCall('DELETE', '/enrolment', ['forget' => true])->assertNoContent();

    // The page that no program holds any more goes too: no screen shows its mark
    expect(ProgramMark::query()->where('user_id', $this->c['member']->id)->orderBy('id')->pluck('page_id')->all())->toBe([$shared->page_id, $elsewhere->id])
        ->and(LessonProgress::query()->where('page_id', $lesson->page_id)->count())->toBe(1)
        ->and(ProgramMark::query()->where('user_id', $this->c['admin']->id)->pluck('page_id')->all())->toBe([$page->page_id]);
});

test('a person who started a program leaves it whatever its state, and it stays unknown to everybody else', function (KnowiiProgramState $state) {
    $page = progressStep('page');
    progressStart();
    progressMark($page);
    $this->program->update(['state' => $state]);

    if ($state === KnowiiProgramState::Draft) {
        progressCall('DELETE', '/enrolment', role: 'moderator')->assertNotFound();
        foreach ([['GET', ''], ['PUT', '/enrolment'], ['PUT', '/steps/'.$page->cuid.'/mark'], ['DELETE', '/steps/'.$page->cuid.'/mark'], ['PUT', '/stages/'.$this->stage->cuid.'/marks']] as [$method, $rest]) {
            progressCall($method, $rest)->assertNotFound();
        }
    }
    progressCall('DELETE', '/enrolment', ['forget' => true])->assertNoContent();
    expect(ProgramEnrolment::query()->count())->toBe(0)->and(ProgramMark::query()->count())->toBe(0);
    if ($state === KnowiiProgramState::Draft) {
        progressCall('DELETE', '/enrolment')->assertNotFound();
    }
})->with([KnowiiProgramState::Draft, KnowiiProgramState::Published, KnowiiProgramState::Archived]);

// ---------------------------------------------------------------------------------------------------------------------
// The marks
// ---------------------------------------------------------------------------------------------------------------------

test('a mark needs a start', function () {
    $step = progressStep('page');

    progressCall('PUT', '/steps/'.$step->cuid.'/mark')->assertUnprocessable();
    progressCall('PUT', '/stages/'.$this->stage->cuid.'/marks')->assertUnprocessable();
    expect(ProgramMark::query()->count())->toBe(0);
});

test('each kind of step has one place for what is done', function (string $target, string $table) {
    $step = progressStep($target);
    progressStep('page');
    progressStart();

    foreach ([1, 2] as $time) {
        $data = progressCall('PUT', '/steps/'.$step->cuid.'/mark')->assertOk()->json('data');
        expect(array_column($data['stages'][0]['steps'], 'done'))->toBe([true, false])->and($data['progress']['done'])->toBe(1);
        $this->travel($time)->hours();
    }
    expect(DB::table($table)->count())->toBe(1)
        ->and(LessonProgress::query()->count() + ProgramMark::query()->count())->toBe(1);

    progressCall('DELETE', '/steps/'.$step->cuid.'/mark')->assertOk()->assertJsonPath('data.progress.done', 0);
    progressCall('DELETE', '/steps/'.$step->cuid.'/mark')->assertOk();
    expect(DB::table($table)->count())->toBe(0);
})->with([['page', 'program_marks'], ['link', 'program_marks'], ['lesson', 'lesson_progress']]);

test('a lesson that was done on its own page is done in the program, and the other way', function () {
    $lesson = progressStep('lesson');
    app(TracksLessonProgress::class)->complete($this->c['member'], $lesson->page);

    expect(progressNow())->toMatchArray(['started_at' => null, 'done' => 1]);
    progressStart();
    progressUnmark($lesson);
    expect(LessonProgress::query()->count())->toBe(0);
});

test('a page that is in two programs is done in both, and a web address in its own step only', function () {
    [$page, $link] = [progressStep('page'), progressStep('link')];
    $twin = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $stage = ProgramStage::factory()->ofProgram($twin)->create();
    ProgramStep::factory()->inStage($stage)->toPage($page->page)->create();
    ProgramStep::factory()->inStage($stage)->create(['position' => 1, 'url' => $link->url]);
    progressStart();
    progressMark($page);
    progressMark($link);

    expect(array_column(progressCall('GET', program: $twin)->json('data.stages.0.steps'), 'done'))->toBe([true, false]);
});

test('a person marks only a step that is open for them, and takes back their own mark when it closed or after they left', function (string $target) {
    $closed = progressStep($target);
    $guide = progressStep(str_contains($target, 'lesson') ? 'lesson' : 'page');
    progressStart();

    progressCall('PUT', '/steps/'.$closed->cuid.'/mark')->assertForbidden();
    expect(ProgramMark::query()->count() + LessonProgress::query()->count())->toBe(0);

    progressMark($guide);
    $guide->page->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $step = progressCall('GET')->json('data.stages.0.steps.1');
    expect($step['can_open'])->toBeFalse()->and($step['done'])->toBeTrue();
    app(FollowsPrograms::class)->leave($this->c['member'], $this->program, false);
    progressCall('DELETE', '/steps/'.$guide->cuid.'/mark')->assertOk();
    expect(ProgramMark::query()->count() + LessonProgress::query()->count())->toBe(0);
})->with(['closed', 'closed lesson']);

test('a step that is not in the program, and one that lost its target, are not found', function () {
    progressStep('page');
    $gone = progressStep('gone', ['title' => 'An older guide']);
    $other = ProgramStep::factory()->create();
    progressStart();
    progressStart(role: 'owner');

    foreach (['member', 'owner'] as $role) {
        foreach ([$gone->cuid, $other->cuid, 'abcdefghijklmnopqrstuvwx'] as $cuid) {
            foreach (['PUT', 'DELETE'] as $method) {
                progressCall($method, '/steps/'.$cuid.'/mark', role: $role)->assertNotFound();
            }
        }
        progressCall('PUT', '/stages/'.$other->stage->cuid.'/marks', role: $role)->assertNotFound();
    }
});

test('"I know this already" marks the required steps that are open and not done in the stage, and its undo takes back these only', function () {
    $before = progressStep('page');
    [$page, $lesson, $link, $optional] = [progressStep('page'), progressStep('lesson'), progressStep('link'), progressStep('page', ['required' => false])];
    $closed = progressStep('closed');
    $other = progressStep('page', stage: ProgramStage::factory()->ofProgram($this->program)->create(['position' => 1]));
    progressStart();
    progressMark($before);
    progressMark($other);

    $answer = progressCall('PUT', '/stages/'.$this->stage->cuid.'/marks')->assertOk();
    $marked = $answer->json('metadata.marked');
    expect($marked)->toBe([$page->cuid, $lesson->cuid, $link->cuid])
        ->and(array_column($answer->json('data.stages.0.steps'), 'done', 'cuid'))->toBe([$before->cuid => true, $page->cuid => true, $lesson->cuid => true, $link->cuid => true, $optional->cuid => false, $closed->cuid => false])
        ->and($answer->json('data.stages.1.steps.0'))->toMatchArray(['cuid' => $other->cuid, 'done' => true])
        ->and(progressCall('PUT', '/stages/'.$this->stage->cuid.'/marks')->json('metadata.marked'))->toBe([]);

    $steps = progressCall('DELETE', '/stages/'.$this->stage->cuid.'/marks', ['steps' => [...$marked, 'a-step-that-left', $other->cuid]])->assertOk()->json('data.stages.0.steps');
    expect(array_column($steps, 'done'))->toBe([true, false, false, false, false, false]);
    // The step of another stage keeps its mark
    expect(progressNow()['done'])->toBe(2);
    progressCall('DELETE', '/stages/'.$this->stage->cuid.'/marks')->assertStatus(400);
});

test('a token marks a lesson only with the ability to read pages, and nothing of a stage without it', function () {
    [$page, $lesson] = [progressStep('page'), progressStep('lesson')];
    progressStart();
    $lessonUrl = '/steps/'.$lesson->cuid.'/mark';
    $stageUrl = '/stages/'.$this->stage->cuid.'/marks';

    progressCall('PUT', $lessonUrl, abilities: ['programs:read'])->assertForbidden();
    progressCall('PUT', $stageUrl, abilities: ['programs:read'])->assertForbidden();
    expect(LessonProgress::query()->count() + ProgramMark::query()->count())->toBe(0);

    progressCall('PUT', $lessonUrl, abilities: ['programs:read', 'pages:read'])->assertOk();
    progressCall('DELETE', $lessonUrl, abilities: ['programs:read'])->assertForbidden();
    progressCall('DELETE', $stageUrl, ['steps' => [$lesson->cuid]], abilities: ['programs:read'])->assertForbidden();
    expect(LessonProgress::query()->count())->toBe(1);
    progressCall('PUT', '/steps/'.$page->cuid.'/mark', abilities: ['programs:read'])->assertOk();
    progressCall('PUT', '/steps/'.$page->cuid.'/mark', abilities: ['programs:write', 'pages:read'])->assertForbidden();
});

// ---------------------------------------------------------------------------------------------------------------------
// "Continue"
// ---------------------------------------------------------------------------------------------------------------------

test('the next step follows the rule of the design, case by case', function (array $done, ?int $last, ?int $next) {
    // Stage 1: 0 and 1 required, 2 optional. Stage 2: 3 closed, 4 and 5 required. Stage 3: 6 required, 7 gone
    $steps = [progressStep('page'), progressStep('lesson'), progressStep('link', ['required' => false])];
    $second = ProgramStage::factory()->ofProgram($this->program)->create(['position' => 1]);
    $third = ProgramStage::factory()->ofProgram($this->program)->create(['position' => 2]);
    array_push($steps, progressStep('closed', stage: $second), progressStep('page', stage: $second), progressStep('page', stage: $second), progressStep('link', stage: $third), progressStep('gone', stage: $third));
    progressStart();
    foreach ($done as $index) {
        progressMark($steps[$index]);
    }
    progressEnrolment()->update(['last_step_id' => $last === null ? null : $steps[$last]->id]);

    expect(progressNow()['next_step'])->toBe($next === null ? null : $steps[$next]->cuid)
        ->and(app(FollowsPrograms::class)->next($this->c['member'], $this->program, true)?->cuid)->toBe($next === null ? null : $steps[$next]->cuid);
})->with([
    'just started: the first step' => [[], null, 0],
    'some done before: the first one that is not done' => [[0], null, 1],
    'the step that was open last, when it is not done' => [[0], 4, 4],
    'the step that was open last, also an optional one' => [[0], 2, 2],
    'the last one is done: its stage from its first step' => [[5], 5, 4],
    'its stage is done: the later one' => [[4, 5], 5, 6],
    'nothing later: the earlier ones' => [[4, 5, 6], 6, 0],
    'the last one is closed: its stage' => [[], 3, 4],
    'the last one lost its target: its stage has nothing, so the first one' => [[6], 7, 0],
    'only the closed one is left' => [[0, 1, 4, 5, 6], 6, null],
    'only the closed one is left, and an optional one was open last' => [[0, 1, 4, 5, 6], 2, 2],
]);

test('the address of "Continue" leads to the step, and it becomes the step that was open last', function () {
    [$page, $link] = [progressStep('page'), progressStep('link')];
    $home = route('programs.show', ['communitySlug' => $this->community->slug, 'programSlug' => $this->program->slug]);
    progressVisit('/continue')->assertStatus(303)->assertRedirect($home);
    expect(progressEnrolment())->toBeNull();

    progressStart();
    $this->travel(2)->hours();
    progressVisit('/continue')->assertStatus(303)
        ->assertRedirect(route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->guides->slug, 'pageSlug' => $page->page->slug, 'program' => $this->program->slug]))
        ->assertHeader('Cache-Control', 'no-store, private');
    expect(progressEnrolment())->last_step_id->toBe($page->id)->last_activity_at->equalTo(now())->toBeTrue();

    // A web address: its row on the page of the program, never another site
    progressMark($page);
    progressVisit('/continue')->assertRedirect($home.'#step-'.$link->cuid);
    progressMark($link);
    progressVisit('/continue')->assertRedirect($home);

});

test('"Continue" of a program that is not here leads a member to the catalog, with the same words for each reason', function (string $reason) {
    progressStep('page');
    progressStart();
    match ($reason) {
        'draft' => $this->program->update(['state' => KnowiiProgramState::Draft]),
        'deleted' => $this->program->delete(),
        'never there' => $this->program->slug = 'no-such-program',
    };

    progressVisit('/continue')->assertStatus(303)
        ->assertRedirect(route('programs.index', ['communitySlug' => $this->community->slug]))
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSessionHas('flash', ['banner' => 'This program is not here now.', 'bannerStyle' => 'info']);
    // A read in advance keeps the words for the visit
    session()->forget('flash');
    progressVisit('/continue', ['Purpose' => 'prefetch'])->assertStatus(303)->assertSessionMissing('flash');
})->with(['draft', 'deleted', 'never there']);

test('"Continue" of a program that is not here tells a person outside no more than one that is here', function () {
    $answer = static function (string $slug): array {
        test()->program->slug = $slug;
        $response = progressVisit('/continue', role: 'outsider');

        return [$response->status(), $response->headers->get('Location'), session('flash')];
    };
    progressStep('page');
    $here = $answer($this->program->slug);

    expect($here[0])->not->toBe(303)->and($here[2])->toBeNull()
        ->and($answer('no-such-program'))->toBe($here);

    // A personal community has no catalog to go to
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    progressVisit('/continue', role: 'owner')->assertNotFound();
});

test('a read in advance and a HEAD of "Continue" and of the program write nothing', function (string $method, array $headers) {
    $first = progressStep('page');
    $second = progressStep('page');
    progressStart();
    $enrolment = progressEnrolment()->getAttributes();
    $this->travel(2)->hours();

    progressVisit('/continue', $headers, $method)->assertStatus(303);
    expect(progressEnrolment()->getAttributes())->toBe($enrolment);

    // The managers take the last open step out: the next visit writes the day, a read in advance does not
    progressMark($first);
    $second->delete();
    progressVisit('', $headers, $method)->assertOk();
    expect(progressEnrolment()->completed_at)->toBeNull();
    progressVisit()->assertOk();
    expect(progressEnrolment()->completed_at->equalTo(now()))->toBeTrue();
})->with([
    'HEAD' => ['HEAD', []],
    'Purpose, as Inertia sends it' => ['GET', ['Purpose' => 'prefetch']],
    'Sec-Purpose' => ['GET', ['Sec-Purpose' => 'prefetch']],
    'Sec-Purpose of a page that the browser prepares' => ['GET', ['Sec-Purpose' => 'prefetch;prerender']],
    'X-Moz' => ['GET', ['X-Moz' => 'prefetch']],
]);

test('a mark and a read of the program do not move the step that was open last', function () {
    [$one, $two] = [progressStep('page'), progressStep('page')];
    progressStart();
    app(FollowsPrograms::class)->next($this->c['member'], $this->program, true);
    progressMark($two);
    progressUnmark($two);
    progressVisit()->assertOk();
    progressCall('GET')->assertOk();

    expect(progressEnrolment()->last_step_id)->toBe($one->id);
    $one->delete();
    expect(progressEnrolment()->last_step_id)->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// The completion
// ---------------------------------------------------------------------------------------------------------------------

test('the last step that counts completes the program, on whatever page the person does it', function (string $way) {
    $page = progressStep('page');
    $lesson = progressStep('lesson');
    progressStep('link', ['required' => false]);
    progressStep('gone');
    progressStart();
    progressMark($page);
    expect(progressEnrolment()->completed_at)->toBeNull();
    $this->travel(1)->days();

    match ($way) {
        'the mark of the program' => progressMark($lesson),
        'the page of the lesson' => app(TracksLessonProgress::class)->complete($this->c['member'], $lesson->page),
        'the whole stage' => app(MarksProgramSteps::class)->markStage($this->c['member'], $this->program, $this->stage->cuid),
    };

    expect(progressEnrolment()->completed_at->equalTo(now()))->toBeTrue()
        ->and(progressNow())->toMatchArray(['completed_at' => now()->toJSON(), 'done' => 2, 'next_step' => null, 'new_steps' => 0]);
})->with(['the mark of the program', 'the page of the lesson', 'the whole stage']);

test('a start of a program whose steps are all done completes it at once', function () {
    $lesson = progressStep('lesson');
    app(TracksLessonProgress::class)->complete($this->c['member'], $lesson->page);
    progressStart();

    expect(progressEnrolment()->completed_at->equalTo(now()))->toBeTrue();
});

test('a closed step that is left keeps the program open, and a draft waits for its publication', function () {
    [$page, $closed] = [progressStep('lesson'), progressStep('closed')];
    progressStart();
    progressMark($page);
    expect(progressEnrolment()->completed_at)->toBeNull()
        ->and(progressNow())->toMatchArray(['done' => 1, 'next_step' => null]);

    // The managers take it out while the program is a draft: the page says it after the publication
    $this->program->update(['state' => KnowiiProgramState::Draft]);
    $closed->delete();
    app(TracksLessonProgress::class)->complete($this->c['member'], $page->page);
    expect(progressEnrolment()->completed_at)->toBeNull();
    $this->program->update(['state' => KnowiiProgramState::Published]);
    progressCall('GET')->assertOk();
    expect(progressEnrolment()->completed_at)->toBeNull();
    $day = progressVisit()->assertOk()->json('props.program.progress.completed_at');
    expect($day)->not->toBeNull()->and(progressEnrolment()->completed_at->toJSON())->toBe($day);
});

test('a later change of the program keeps the day, and says how many steps are new', function () {
    $page = progressStep('page');
    progressStart();
    progressMark($page);
    $day = now()->toJSON();

    $this->travel(5)->days();
    $new = progressStep('page', ['created_at' => now()]);
    progressStep('page', ['created_at' => now(), 'required' => false]);
    $data = progressCall('GET')->json('data');
    expect($data['progress'])->toMatchArray(['completed_at' => $day, 'done' => 1, 'next_step' => $new->cuid, 'new_steps' => 1])
        ->and(array_column($data['stages'][0]['steps'], 'is_new'))->toBe([false, true, true]);

    $this->travel(1)->days();
    progressMark($new);
    expect(progressNow())->toMatchArray(['completed_at' => $day, 'new_steps' => 0]);
    // It did not write the day, so its undo does not take it away
    progressUnmark($new);
    expect(progressNow()['completed_at'])->toBe($day);
});

test('a step that the person takes back after the day of completion is not a new one', function () {
    [$first] = [progressStep('page'), progressStep('page')];
    progressStart();
    app(MarksProgramSteps::class)->markStage($this->c['member'], $this->program, $this->stage->cuid);
    $day = now()->toJSON();

    $this->travel(2)->days();
    progressUnmark($first);
    expect(progressNow())->toMatchArray(['completed_at' => $day, 'done' => 1, 'next_step' => $first->cuid, 'new_steps' => 0]);

    $new = progressStep('page', ['created_at' => now()]);
    expect(progressNow())->toMatchArray(['done' => 1, 'new_steps' => 1]);
    progressMark($new);
    expect(progressNow())->toMatchArray(['done' => 2, 'new_steps' => 0]);
});

test('new is counted from the completion, not from the start, and not from its own second', function () {
    $first = progressStep('page');
    progressStart();
    $this->travel(1)->days();
    $between = progressStep('page', ['created_at' => now()]);
    $this->travel(1)->days();
    progressMark($first);
    progressMark($between);
    $day = now()->toJSON();
    // In the same second nobody knows which came first: the page then says that the step is left, which is true in both cases
    progressStep('page', ['created_at' => now()]);
    expect(progressNow())->toMatchArray(['completed_at' => $day, 'done' => 2, 'new_steps' => 0]);

    $this->travel(2)->days();
    progressUnmark($between);
    expect(progressNow())->toMatchArray(['completed_at' => $day, 'done' => 1, 'new_steps' => 0]);
    $this->travel(1)->seconds();
    progressStep('page', ['created_at' => now()]);
    expect(progressNow()['new_steps'])->toBe(1);
});

test('only a step that came after the start is new', function () {
    progressStep('page');
    progressStart();
    $this->travel(1)->minutes();
    progressStep('page', ['created_at' => now()]);

    expect(array_column(progressCall('GET')->json('data.stages.0.steps'), 'is_new'))->toBe([false, true])
        ->and(array_column(progressCall('GET', role: 'admin')->json('data.stages.0.steps'), 'is_new'))->toBe([false, false]);
});

test('a page counts by its mark and a lesson by its own progress, never by the other one', function (string $target) {
    $step = progressStep($target);
    $owner = ['user_id' => $this->c['member']->id, 'community_id' => $this->community->id, 'page_id' => $step->page_id];
    // The managers changed the type of the space after the person did it
    $target === 'page'
        ? LessonProgress::query()->create([...$owner, 'space_id' => $step->page->space_id, 'completed_at' => now()])
        : ProgramMark::query()->create([...$owner, 'marked_at' => now()]);
    progressStart();

    expect(progressNow())->toMatchArray(['done' => 0, 'completed_at' => null, 'next_step' => $step->cuid]);
    progressMark($step);
    expect(progressNow())->toMatchArray(['done' => 1, 'completed_at' => now()->toJSON()]);
})->with(['page', 'lesson']);

test('a program without a step that counts is never complete', function () {
    $optional = progressStep('page', ['required' => false]);
    progressStart();
    progressMark($optional);

    expect(progressEnrolment()->completed_at)->toBeNull();
});

test('after a day an undo takes the mark away and the completion stays', function (int $seconds, bool $isBack) {
    $page = progressStep('page');
    progressStart();
    progressMark($page);
    $this->travel($seconds)->seconds();
    progressUnmark($page);

    expect(progressEnrolment()->completed_at === null)->toBe($isBack)->and(ProgramMark::query()->count())->toBe(0);
})->with([[86399, true], [86400, false]]);

test('the person takes the completion back with the mark that made it, and with no other one', function (string $way) {
    [$first, $last] = [progressStep('page'), progressStep('lesson')];
    $optional = progressStep('page', ['required' => false]);
    progressStart();
    progressMark($first);
    $this->travel(1)->minutes();
    progressMark($optional);
    $marked = app(MarksProgramSteps::class)->markStage($this->c['member'], $this->program, $this->stage->cuid);
    expect($marked)->toBe(['steps' => [$last->cuid], 'lessons' => []]);
    $this->travel(1)->minutes();

    match ($way) {
        'the mark that made it' => progressUnmark($last),
        'the page of the lesson' => app(TracksLessonProgress::class)->reopen($this->c['member'], $last->page),
        'the whole stage' => app(MarksProgramSteps::class)->unmarkStage($this->c['member'], $this->program, $this->stage->cuid, $marked),
        'an older mark' => progressUnmark($first),
        'an optional step of the same moment' => progressUnmark($optional),
    };

    expect(progressEnrolment()->completed_at === null)->toBe(in_array($way, ['the mark that made it', 'the page of the lesson', 'the whole stage'], true));
})->with(['the mark that made it', 'the page of the lesson', 'the whole stage', 'an older mark', 'an optional step of the same moment']);

// ---------------------------------------------------------------------------------------------------------------------
// Private to the person
// ---------------------------------------------------------------------------------------------------------------------

test('every answer holds the progress of its reader, and nobody gets the one of another person', function (string $reader) {
    $steps = [progressStep('page'), progressStep('lesson'), progressStep('link')];
    $list = fn (): array => $this->getJson(dirname(progressUrl()))->assertOk()->json();
    $answers = function () use ($reader, $list): array {
        $one = progressCall('GET', role: $reader)->json();

        return [$one, $list(), progressVisit(role: $reader)->assertOk()->json('props.program')];
    };
    $before = $answers();
    progressStart();
    foreach ($steps as $step) {
        progressMark($step);
    }

    expect($answers())->toBe($before)
        ->and($before[0]['data']['progress'])->toMatchArray(['started_at' => null, 'done' => 0])
        ->and(array_column($before[0]['data']['stages'][0]['steps'], 'done'))->toBe([false, false, false])
        ->and($before[1]['data'][0]['progress'])->toBe(['started_at' => null, 'completed_at' => null]);
})->with(['admin', 'owner', 'moderator']);

test('a start, a mark, "Continue" and a leave write no log line, send no live event and do not touch the program', function () {
    $steps = [progressStep('page'), progressStep('lesson'), progressStep('link')];
    $row = DB::table('programs')->where('id', $this->program->id)->first();
    $this->travel(1)->hours();
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines) {
        $lines[] = $line->message;
    });
    $events = [];
    Event::listen('App\\Events\\*', function (string $name) use (&$events) {
        $events[] = $name;
    });

    progressStart();
    app(FollowsPrograms::class)->next($this->c['member'], $this->program, true);
    app(MarksProgramSteps::class)->markStage($this->c['member'], $this->program, $this->stage->cuid);
    progressUnmark($steps[0]);
    progressMark($steps[0]);
    app(FollowsPrograms::class)->leave($this->c['member'], $this->program, true);

    expect($lines)->toBe([])->and($events)->toBe([])->and(DB::table('programs')->where('id', $this->program->id)->first())->toEqual($row);
});

test('each change of one person leaves the rows of the others, and their own rows of another community, as they are', function () {
    [$page, $lesson, $link] = [progressStep('page'), progressStep('lesson'), progressStep('link')];
    // The person is in a second community too, with a program that runs and a mark that no program holds
    $second = communityWithMembers()['community'];
    $second->users()->attach($this->c['member'], ['role' => 'member']);
    $elsewhere = Program::factory()->published()->create(['community_id' => $second->id]);
    $links = ProgramStep::factory()->count(2)->inStage(ProgramStage::factory()->ofProgram($elsewhere)->create())->sequence(['position' => 0], ['position' => 1])->create();
    progressStart($elsewhere);
    app(MarksProgramSteps::class)->mark($this->c['member'], $elsewhere, $links[0]->cuid);
    $orphan = Page::factory()->inSpace(Space::factory()->create(['community_id' => $second->id, 'type' => KnowiiSpaceType::Pages]))->create();
    ProgramMark::query()->create(['user_id' => $this->c['member']->id, 'community_id' => $second->id, 'page_id' => $orphan->id, 'marked_at' => now()]);
    // And runs another program of this community
    $beside = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($beside)->create())->create();
    progressStart($beside);
    // One person did a part, and one completes the program in the same second as the person of the test
    progressStart(role: 'admin');
    array_map(fn (ProgramStep $step) => progressMark($step, 'admin'), [$page, $lesson]);
    progressStart(role: 'owner');
    array_map(fn (ProgramStep $step) => progressMark($step, 'owner'), [$page, $lesson]);

    // And one did every step while the managers changed the path: their own next page load says that it is complete
    progressStart(role: 'moderator');
    array_map(fn (ProgramStep $step) => progressMark($step, 'moderator'), [$page, $lesson, $link]);
    progressEnrolment('moderator')->update(['completed_at' => null]);

    $others = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
        ->reject(fn (stdClass $row): bool => $row->user_id === $this->c['member']->id && $row->community_id === $this->community->id && ($row->program_id ?? null) !== $beside->id)
        ->map(fn (stdClass $row): array => (array) $row)->values()->all(), ['program_enrolments', 'program_marks', 'lesson_progress']);
    $follows = app(FollowsPrograms::class);
    $marks = app(MarksProgramSteps::class);
    $me = $this->c['member'];
    $before = $others();
    expect(array_map(count(...), $before))->toBe([5, 6, 3]);

    foreach ([
        'start' => fn () => $follows->start($me, $this->program),
        'Continue' => fn () => $follows->next($me, $this->program, true),
        'mark a page' => fn () => progressMark($page),
        'mark a lesson' => fn () => progressMark($lesson),
        'undo a page' => fn () => progressUnmark($page),
        'undo a lesson' => fn () => progressUnmark($lesson),
        'mark the stage' => fn () => $marks->markStage($me, $this->program, $this->stage->cuid),
        'undo the stage' => fn () => $marks->unmarkStage($me, $this->program, $this->stage->cuid, ['steps' => [$page->cuid, $lesson->cuid, $link->cuid]]),
        'complete' => fn () => $marks->markStage($me, $this->program, $this->stage->cuid),
        'somebody completes in the same second' => function () use ($link, $others, &$before) {
            progressMark($link, 'owner');
            expect(progressEnrolment('owner')->completed_at)->not->toBeNull()->and(progressEnrolment('owner')->completed_at)->toEqual(progressEnrolment()->completed_at);
            $before = $others();
        },
        'take the completion back' => fn () => progressUnmark($link),
        'a page load' => fn () => ProgramCompletion::settleNow($me, $this->program),
        'leave' => fn () => $follows->leave($me, $this->program, false),
        'start again' => fn () => $follows->start($me, $this->program),
        'leave and forget' => fn () => $follows->leave($me, $this->program, true),
    ] as $name => $change) {
        if ($name !== 'somebody completes in the same second') {
            $this->travel(1)->minutes();
        }
        $change();
        expect($others())->toBe($before, $name);
    }
});

test('an error of a query on a progress has no values and no address of a person in the log', function () {
    $file = storage_path('logs/progress-error-'.getmypid().'.log');
    config()->set(['logging.channels.progress_error' => ['driver' => 'single', 'path' => $file], 'logging.default' => 'progress_error']);
    // The framework adds the person of the request to an error that it reports itself
    $this->actingAs(User::findOrFail($this->c['member']->id), 'web');
    $words = '';
    foreach ([
        fn () => ProgramMark::query()->insertOrIgnore([['user_id' => 424242, 'community_id' => 515151, 'page_id' => 616161, 'program_step_id' => null, 'marked_at' => now()]]),
        fn () => LessonProgress::query()->where('user_id', 424242)->whereRaw('no_column = ?', [616161])->get(),
        fn () => ProgramEnrolment::query()->where('user_id', 424242)->whereRaw('no_column = ?', [616161])->update(['completed_at' => null]),
    ] as $query) {
        try {
            // A savepoint: the failed query does not stop the transaction of the test
            DB::transaction($query);
            $this->fail('The query did not fail');
        } catch (QueryException $e) {
            report($e);
            // As a failed job keeps it
            $words .= $e;
        }
    }
    $log = (string) file_get_contents($file);
    unlink($file);

    expect($log)->toContain('SQLSTATE[23503]')->toContain('SQLSTATE[42703]')->toContain('program_marks_user_id_foreign')->not->toContain('userId');
    foreach ([$log, $words] as $text) {
        expect($text)->not->toMatch('/424242|515151|616161|no_column|insert into|update "|select \\*/i');
    }
    // Another error keeps its words
    expect(fn () => DB::transaction(fn () => DB::select('select no_column from users where id = ?', [424242])))->toThrow(QueryException::class, 'no_column');
});

test('a deadlock on a progress keeps the words that start the transaction again', function () {
    $deadlock = new class('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected') extends PDOException
    {
        protected $code = '40P01';
    };
    $error = new QueryException('pgsql', 'insert into "program_marks" ("user_id") values (?)', [424242], $deadlock);

    $clean = ProgressQueryException::without($error);
    expect(ProgressQueryException::isAbout($error))->toBeTrue()
        ->and($clean->getCode())->toBe('40P01')
        ->and($clean->getMessage())->toContain('deadlock detected')->not->toContain('424242')
        ->and((new ConcurrencyErrorDetector)->causedByConcurrencyError($clean))->toBeTrue();
});

test('an answer to a manager is the same whether somebody started the program or not', function (string $change) {
    $page = progressStep('page');
    progressStep('page');
    $twin = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Notes that work', 'position' => 1]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($twin)->create())->toPage($page->page)->create(['created_at' => now()->subDay()]);
    progressStart();
    progressMark($page);

    $answers = array_map(function (Program $program) use ($change): array {
        $answer = match ($change) {
            'rename' => progressCall('PATCH', body: ['title' => 'Notes for every day'], role: 'owner', program: $program),
            'delete' => progressCall('DELETE', role: 'owner', program: $program),
            'an empty path' => progressCall('PUT', '/path', ['stages' => []], 'owner', program: $program),
        };

        return [$answer->status(), ...($answer->status() === 204 ? [] : [$answer->json('message'), $answer->json('errors'), array_keys($answer->json('data') ?? [])])];
    }, [$this->program, $twin]);

    expect($answers[0])->toBe($answers[1]);
})->with(['rename', 'delete', 'an empty path']);

// ---------------------------------------------------------------------------------------------------------------------
// The home of the community
// ---------------------------------------------------------------------------------------------------------------------

test('the home shows the program that the person used last, while a step is there to go on with', function () {
    $home = function (string $role = 'member'): ?array {
        app('auth')->forgetGuards();

        return $this->actingAs(User::findOrFail($this->c[$role]->id), 'web')->get('/community/'.$this->community->slug, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertOk()->json('props.runningProgram');
    };
    [$page, $closed] = [progressStep('page', ['minutes' => 5]), progressStep('closed')];
    $second = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Another one']);
    $link = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($second)->create())->create(['title' => 'The video']);
    expect($home())->toBeNull();

    progressStart();
    expect($home())->toMatchArray(['cuid' => $this->program->cuid, 'title' => 'Notes that work', 'slug' => $this->program->slug, 'steps' => 2, 'done' => 0])
        ->toHaveKey('next.cuid', $page->cuid)->toHaveKey('next.target.slug', $page->page->slug)
        ->and($home('owner'))->toBeNull()->and($home('admin'))->toBeNull();

    $this->travel(1)->hours();
    progressStart($second);
    expect($home())->toMatchArray(['cuid' => $second->cuid])->toHaveKey('next.cuid', $link->cuid);
    // Complete: the one before it. Only a closed step is left in it: nothing to go on with
    progressMark($link);
    expect($home()['cuid'])->toBe($this->program->cuid);
    progressMark($page);
    expect($home())->toBeNull();
    progressUnmark($page);
    $this->program->update(['state' => KnowiiProgramState::Draft]);
    expect($home())->toBeNull();
});

test('the home looks at an earlier program when the last ones wait for a manager, and never at a completed one or one of another community', function () {
    $second = communityWithMembers()['community'];
    $second->users()->attach($this->c['member'], ['role' => 'member']);
    $run = function (Community $community, string $target): Program {
        $program = Program::factory()->published()->create(['community_id' => $community->id]);
        progressStep($target, stage: ProgramStage::factory()->ofProgram($program)->create());
        $this->travel(1)->minutes();
        progressStart($program);

        return $program;
    };
    $running = $run($this->community, 'page');
    $run($this->community, 'closed');
    $run($this->community, 'closed');
    $latest = fn (): ?string => RunningPrograms::latest(User::findOrFail($this->c['member']->id), Community::findOrFail($this->community->id))?->cuid;
    expect($latest())->toBe($running->cuid);

    $run($second, 'link');
    expect($latest())->toBe($running->cuid);

    // A completed program with a new step is complete
    $completed = $run($this->community, 'link');
    progressMark($completed->stages()->sole()->steps()->sole());
    progressStep('page', stage: $completed->stages()->sole());
    expect($latest())->toBe($running->cuid);
});

test('the home of a person without a program costs one more query', function () {
    $member = User::findOrFail($this->c['member']->id);
    DB::enableQueryLog();
    expect(RunningPrograms::latest($member, $this->community))->toBeNull()
        ->and(DB::getQueryLog())->toHaveCount(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// The end of a membership, of a program, of an account
// ---------------------------------------------------------------------------------------------------------------------

test('a member who leaves the community takes the starts and the marks of this community only', function () {
    $other = communityWithMembers()['community'];
    $other->users()->attach($this->c['member'], ['role' => 'member']);
    $elsewhere = Program::factory()->published()->create(['community_id' => $other->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($elsewhere)->create())->create();
    progressStart($elsewhere);
    app(MarksProgramSteps::class)->mark($this->c['member'], $elsewhere, ProgramStep::query()->sole()->cuid);
    $page = progressStep('page');
    foreach (['member', 'admin'] as $role) {
        progressStart(role: $role);
        progressMark($page, $role);
    }

    $this->community->removeUser($this->c['member']);

    $places = fn (string $table): array => DB::table($table)->orderBy('id')->get(['user_id', 'community_id'])->map(fn (stdClass $row): array => (array) $row)->all();
    $left = [['user_id' => $this->c['member']->id, 'community_id' => $other->id], ['user_id' => $this->c['admin']->id, 'community_id' => $this->community->id]];
    expect($places('program_enrolments'))->toBe($left)->and($places('program_marks'))->toBe($left);

    // Nothing of a person who is not a member any more is written
    expect(fn () => app(FollowsPrograms::class)->start($this->c['member']->fresh(), $this->program->fresh()))->toThrow(Exception::class)
        ->and($places('program_enrolments'))->toBe($left);
});

test('a deleted program takes the starts, and the marks on a page that no program holds any more', function () {
    [$page, $shared, $link, $lesson] = [progressStep('page'), progressStep('page'), progressStep('link'), progressStep('lesson')];
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram(Program::factory()->published()->create(['community_id' => $this->community->id]))->create())->toPage($shared->page)->create();
    progressStart();
    array_map(progressMark(...), [$page, $shared, $link, $lesson]);

    app(DeletesPrograms::class)->delete($this->c['owner'], $this->program);

    expect(ProgramEnrolment::query()->count())->toBe(0)
        ->and(ProgramMark::query()->pluck('page_id')->all())->toBe([$shared->page_id])
        ->and(LessonProgress::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// The locks
// ---------------------------------------------------------------------------------------------------------------------

test('each change of a progress takes its locks in one order: community, person, programs, pages, then the item', function (string $change, array $expected, string $role) {
    $lesson = progressStep('lesson');
    $page = progressStep('page');
    $twin = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($twin)->create())->toPage($page->page)->create();
    progressStart($twin, $role);
    if ($change !== 'start') {
        progressStart(role: $role);
    }
    if (str_starts_with($change, 'un')) {
        progressMark($page, $role);
    }
    $member = User::findOrFail($this->c[$role]->id);
    $program = Program::query()->with('community')->findOrFail($this->program->id);

    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        $name = match (1) {
            preg_match('/from "communities" .* for key share$/', $query->sql) => 'community',
            preg_match('/from "community_members" .* for no key update$/', $query->sql) => 'membership',
            preg_match('/from "users" .* for no key update$/', $query->sql) => 'account',
            preg_match('/from "programs" .* for share$/', $query->sql) => 'programs',
            preg_match('/from "spaces" .* order by "id" asc for key share$/', $query->sql) => 'spaces',
            preg_match('/from "pages" .* order by "id" asc for key share$/', $query->sql) => 'pages',
            preg_match('/^(insert into|delete from) "(program_marks|lesson_progress)"/', $query->sql) => 'item',
            preg_match('/^(insert into|update|delete from) "program_enrolments"/', $query->sql) => 'enrolment',
            preg_match('/ for (update|no key update|share|key share)$/', $query->sql) => 'another lock',
            default => null,
        };
        if ($name !== null && ! in_array($name, $locks, true)) {
            $locks[] = $name;
        }
    });
    match ($change) {
        'start' => app(FollowsPrograms::class)->start($member, $program),
        'continue' => app(FollowsPrograms::class)->next($member, $program, true),
        'a visit' => app(FollowsPrograms::class)->visited($member, $program, $page->id),
        'leave' => app(FollowsPrograms::class)->leave($member, $program, true),
        'mark' => app(MarksProgramSteps::class)->mark($member, $program, $page->cuid),
        'mark a stage' => app(MarksProgramSteps::class)->markStage($member, $program, $this->stage->cuid),
        'unmark' => app(MarksProgramSteps::class)->unmark($member, $program, $page->cuid),
        'a page load' => ProgramCompletion::settleNow($member, $program),
        'the page of the lesson' => app(TracksLessonProgress::class)->complete($member, $lesson->page),
    };

    expect($locks)->toBe(['community', $role === 'owner' ? 'account' : 'membership', 'programs', ...$expected]);
})->with([
    ['start', ['enrolment']],
    ['continue', ['enrolment']],
    ['a visit', ['enrolment']],
    ['leave', ['enrolment', 'item']],
    ['mark', ['spaces', 'pages', 'item', 'enrolment']],
    ['mark a stage', ['spaces', 'pages', 'item', 'enrolment']],
    ['unmark', ['item', 'enrolment']],
    ['a page load', []],
    // The day is written only when the program is complete
    ['the page of the lesson', ['spaces', 'pages', 'item']],
])->with(['member', 'owner']);

test('the programs of a mark are locked in the order of the id', function () {
    $page = progressStep('page');
    $twin = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($twin)->create())->toPage($page->page)->create();
    progressStart();
    progressStart($twin);
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });
    progressMark($page);

    expect(preg_grep('/from "programs" .* in \\(.* order by "id" asc for share$/', $sql))->toHaveCount(1);
});

test('a mark reads the program again under its lock', function () {
    [$page, $gone] = [progressStep('page'), progressStep('page')];
    progressStart();
    $asRead = Program::query()->with('community')->findOrFail($this->program->id);
    $gone->delete();
    expect(fn () => app(MarksProgramSteps::class)->mark($this->c['member'], $asRead, $gone->cuid))->toThrow(ModelNotFoundException::class);
    $this->program->update(['state' => KnowiiProgramState::Draft]);
    expect(fn () => app(MarksProgramSteps::class)->mark($this->c['member'], $asRead, $page->cuid))->toThrow(ModelNotFoundException::class)
        ->and(ProgramMark::query()->count())->toBe(0);
});

test('a page that somebody deletes during the mark is not found, and the rest of a stage is marked', function (string $target, string $way) {
    [$gone, $stays] = [progressStep($target), progressStep('page')];
    progressStart();
    $isDeleted = false;
    // After the read of the path, before the locks of the pages
    DB::listen(function ($query) use (&$isDeleted, $gone) {
        if (! $isDeleted && preg_match('/from "programs" .*"program_enrolments".* for share$/', $query->sql) === 1) {
            $isDeleted = true;
            DB::table('pages')->where('id', $gone->page_id)->delete();
        }
    });

    if ($way === 'the stage') {
        progressCall('PUT', '/stages/'.$this->stage->cuid.'/marks')->assertOk()->assertJsonPath('metadata.marked', [$stays->cuid]);
    } else {
        $way === 'the step'
            ? progressCall('PUT', '/steps/'.$gone->cuid.'/mark')->assertNotFound()
            : expect(fn () => app(TracksLessonProgress::class)->complete($this->c['member'], $gone->page))->toThrow(ModelNotFoundException::class);
    }

    expect($isDeleted)->toBeTrue()->and(ProgramMark::query()->pluck('page_id')->all())->toBe($way === 'the stage' ? [$stays->page_id] : [])
        ->and(LessonProgress::query()->count())->toBe(0);
})->with([['page', 'the step'], ['lesson', 'the step'], ['page', 'the stage'], ['lesson', 'the stage'], ['lesson', 'the page of the lesson']]);

test('a change of a progress starts again after a deadlock', function (string $change, string $at) {
    withoutTestTransaction(function () use ($change, $at) {
        ['community' => $community, 'member' => $member] = communityWithMembers();
        $program = Program::factory()->published()->create(['community_id' => $community->id]);
        $step = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->create();
        [$follows, $marks] = [app(FollowsPrograms::class), app(MarksProgramSteps::class)];
        $change === 'start' || $follows->start($member, $program);
        $change === 'unmark' && $marks->mark($member, $program, $step->cuid);
        // Complete without a mark of this moment, so the page load writes the day
        $change === 'a page load' && DB::table('program_marks')->insert(['user_id' => $member->id, 'community_id' => $community->id, 'program_step_id' => $step->id, 'marked_at' => now()]);
        $ended = deadlockOnce($at);

        match ($change) {
            'start' => $follows->start($member, $program),
            'continue' => $follows->next($member, $program, true),
            'a visit' => $follows->visited($member, $program, $step->id),
            'leave' => $follows->leave($member, $program, true),
            'mark' => $marks->mark($member, $program, $step->cuid),
            'unmark' => $marks->unmark($member, $program, $step->cuid),
            'a page load' => ProgramCompletion::settleNow($member, $program),
        };

        $enrolment = ProgramEnrolment::query()->first();
        expect(count($ended))->toBe(1)
            ->and($enrolment === null)->toBe($change === 'leave')
            ->and($enrolment?->last_step_id)->toBe(in_array($change, ['continue', 'a visit'], true) ? $step->id : null)
            ->and(ProgramMark::query()->count())->toBe(in_array($change, ['mark', 'a page load'], true) ? 1 : 0);
    });
})->with([
    ['start', 'insert into "program_enrolments"'],
    ['continue', 'update "program_enrolments"'],
    ['a visit', 'update "program_enrolments"'],
    ['leave', 'delete from "program_marks"'],
    ['mark', 'insert into "program_marks"'],
    ['unmark', 'delete from "program_marks"'],
    ['a page load', 'update "program_enrolments"'],
]);

test('a start reads the state of the program again under its lock', function () {
    progressStep('page');
    $asRead = Program::query()->with('community')->findOrFail($this->program->id);
    $this->program->update(['state' => KnowiiProgramState::Draft]);

    expect(fn () => app(FollowsPrograms::class)->start($this->c['member'], $asRead))->toThrow(Exception::class)
        ->and(ProgramEnrolment::query()->count())->toBe(0);
});

test('only one class writes what is done, and only two the starts', function () {
    $writers = function (string $model, string $table): array {
        $found = [];
        foreach (applicationPhpFiles(dirname(__DIR__, 2).'/app') as $file) {
            $code = (string) file_get_contents($file);
            $changes = '->(insert\w*|update\w*|delete|create|firstOrCreate|upsert|save)\(';
            if (preg_match('/(\b'.$model.'::query\(\)|DB::table\(\''.$table.'\'\))[^;]*'.$changes.'/s', $code) === 1) {
                $found[] = basename($file, '.php');
            }
        }
        sort($found);

        return $found;
    };

    // Community::removeUser and DeleteProgram only delete
    expect($writers('ProgramMark', 'program_marks'))->toBe(['Community', 'DeleteProgram', 'DoneItems', 'FollowProgram'])
        ->and($writers('LessonProgress', 'lesson_progress'))->toBe(['Community', 'DoneItems'])
        ->and($writers('ProgramEnrolment', 'program_enrolments'))->toBe(['Community', 'FollowProgram', 'StartedProgram']);
});

// ---------------------------------------------------------------------------------------------------------------------
// "Start here"
// ---------------------------------------------------------------------------------------------------------------------

test('the managers mark three programs "Start here" at most, and a member reads for whom', function () {
    $programs = Program::factory()->count(4)->create(['community_id' => $this->community->id]);
    Program::factory()->create(['start_here_for' => 'Another community']);
    $mark = fn (Program $program, ?string $words): TestResponse => progressCall('PATCH', body: ['start_here_for' => $words], role: 'owner', program: $program);

    foreach ([0, 1, 2] as $index) {
        $mark($programs[$index], ' You are new to notes ')->assertOk()->assertJsonPath('data.start_here_for', 'You are new to notes')->assertJsonPath('data.version', 2);
    }
    $mark($programs[3], 'You read a lot')->assertUnprocessable()->assertJsonStructure(['errors' => ['start_here_for']]);
    $mark($programs[0], 'You start again')->assertOk();
    $mark($programs[1], null)->assertOk()->assertJsonPath('data.start_here_for', null);
    $mark($programs[3], 'You read a lot')->assertOk();
    $mark($programs[3], str_repeat('a', 161))->assertStatus(400);
    progressCall('PATCH', body: ['start_here_for' => 'Everybody'])->assertForbidden();

    $programs[3]->update(['state' => KnowiiProgramState::Published, 'outcome' => 'Ten notes', 'published_at' => now()]);
    expect(progressCall('GET', program: $programs[3])->json('data.start_here_for'))->toBe('You read a lot');
});

test('a new program can be marked "Start here", within the same limit', function () {
    $create = fn (?string $words): TestResponse => $this->actingAs(User::findOrFail($this->c['owner']->id), 'sanctum')
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), ['title' => 'Notes that work', 'start_here_for' => $words]);
    foreach (range(1, 3) as $_) {
        $create('You are new to notes')->assertCreated()->assertJsonPath('data.start_here_for', 'You are new to notes');
    }
    $create('You read a lot')->assertUnprocessable()->assertJsonStructure(['errors' => ['start_here_for']]);
    $create(null)->assertCreated()->assertJsonPath('data.start_here_for', null);
    expect(Program::query()->whereNotNull('start_here_for')->count())->toBe(3);
});

test('two managers cannot pass the limit of "Start here" together: the row of the community is locked first', function () {
    progressStep('page');
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });
    app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['start_here_for' => 'You are new']);

    $locks = array_values(preg_grep('/ for (update|key share)$/', $sql));
    expect($locks[0])->toMatch('/from "communities" .* for update$/')->and($locks[1])->toMatch('/from "programs" .* for update$/');
});

test('a manager who saves a path keeps what the members did', function () {
    [$one, $two] = [progressStep('page'), progressStep('link')];
    progressStart();
    app(FollowsPrograms::class)->next($this->c['member'], $this->program, true);
    progressMark($one);
    progressMark($two);
    expect(progressEnrolment()->completed_at)->not->toBeNull();

    app(SavesProgramPaths::class)->save($this->c['owner'], $this->program, ['stages' => [['cuid' => $this->stage->cuid, 'steps' => [['cuid' => $two->cuid, 'target' => ['type' => 'link', 'url' => 'https://example.com/corrected']], ['cuid' => $one->cuid]]]]]);
    expect(progressNow())->toMatchArray(['done' => 2])->and(progressEnrolment()->last_step_id)->toBe($one->id);
});
