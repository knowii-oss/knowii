<?php

use App\Contracts\Programs\FollowsPrograms;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The program beside the page of a step (#1866, ADR 0085, design 6.3): `?program=<slug>` on the address of a page or of a
 * lesson. The path of the tests: a lesson, a page, a closed lesson, a web address, a page.
 */

const BESIDE_SECRET = 'behind the door';

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility = KnowiiSpaceVisibility::Members): Space => Space::factory()->inGroup($this->group)->create(['type' => $type, 'visibility' => $visibility]);
    $this->course = ($this->space)(KnowiiSpaceType::Course);
    $this->guides = ($this->space)(KnowiiSpaceType::Pages);
    $this->closed = ($this->space)(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Groups);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Notes that work', 'slug' => 'notes-that-work']);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->lesson = besideStep($this->course);
    $this->page = besideStep($this->guides);
    $this->shut = besideStep($this->closed);
    $this->link = besideStep(null);
    $this->last = besideStep($this->guides);
    $this->travelTo(now()->startOfSecond());
    $this->withoutVite();
});

/**
 * A step at the end of the stage, to a new page of this space, or to a web address
 *
 * @param  array<string, bool|int|string|null>  $more
 */
function besideStep(?Space $space, array $more = [], ?ProgramStage $stage = null): ProgramStep
{
    $factory = ProgramStep::factory()->inStage($stage ?? test()->stage);
    if ($space !== null) {
        $factory = $factory->toPage(Page::factory()->inSpace($space)->create(['title' => $space->visibility === KnowiiSpaceVisibility::Groups ? 'A lesson '.BESIDE_SECRET : 'A page', 'position' => $space->pages()->count()]));
    }

    return $factory->create(['position' => ProgramStep::query()->count(), 'created_at' => now()->subDay(), ...$more]);
}

/**
 * @param  array<string, string|list<string>>  $query
 */
function besideUrl(Page $page, array $query = ['program' => 'notes-that-work']): string
{
    return route('pages.show', ['communitySlug' => $page->space->community->slug, 'spaceSlug' => $page->space->slug, 'pageSlug' => $page->slug, ...$query]);
}

/**
 * @param  array<string, string>  $headers
 */
function besideVisit(string $url, string $role = 'member', array $headers = [], string $method = 'GET'): TestResponse
{
    app('auth')->forgetGuards();
    if ($role !== 'visitor') {
        test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web');
    }
    // As a link of the application asks for the page: the answer holds the props. A browser sends the HEAD
    $headers = $method === 'GET' ? ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), ...$headers] : $headers;

    return test()->call($method, $url, server: array_combine(
        array_map(static fn (string $name): string => 'HTTP_'.strtoupper(str_replace('-', '_', $name)), array_keys($headers)), array_values($headers),
    ));
}

/**
 * The reload of these props, as the open page asks for it
 *
 * @return array<string, string>
 */
function besideOnly(string $props): array
{
    return ['X-Inertia-Partial-Component' => 'SpacePages/Show', 'X-Inertia-Partial-Data' => $props];
}

function besideStart(?Program $program = null, string $role = 'member'): void
{
    app(FollowsPrograms::class)->start(test()->c[$role], $program ?? test()->program);
}

function besideEnrolment(?Program $program = null, string $role = 'member'): ProgramEnrolment
{
    return ProgramEnrolment::query()->where('user_id', test()->c[$role]->id)->where('program_id', ($program ?? test()->program)->id)->firstOrFail();
}

function besideQueries(Closure $visit): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $visit();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

/**
 * Another published program with this page as its second step
 */
function besideOther(string $slug, Page $page): Program
{
    $program = Program::factory()->published()->create(['community_id' => test()->community->id, 'slug' => $slug, 'title' => $slug]);
    $stage = ProgramStage::factory()->ofProgram($program)->create();
    besideStep(null, stage: $stage);
    ProgramStep::factory()->inStage($stage)->toPage($page)->create(['position' => ProgramStep::query()->count()]);

    return $program;
}

// ---------------------------------------------------------------------------------------------------------------------
// The program beside the page
// ---------------------------------------------------------------------------------------------------------------------

test('a step of a started program shows the program, with the path of this reader', function (string $target, string $role) {
    besideStart(role: $role);
    $answer = besideVisit(besideUrl($this->{$target}->page), $role)->assertOk();

    expect($answer->json('props.program.slug'))->toBe('notes-that-work')
        ->and($answer->json('props.program.stages.0.steps.*.cuid'))->toBe(array_map(static fn (ProgramStep $step): string => $step->cuid, [$this->lesson, $this->page, $this->shut, $this->link, $this->last]))
        ->and($answer->json('props.program.progress.started_at'))->not->toBeNull()
        // The program has the progress: the one of the course is not read
        ->and($answer->json('props.progress'))->toBeNull()
        ->and($answer->json('props.inProgram'))->toBeNull()
        // A person who writes the programs follows this one as a member does
        ->and($answer->json('props.program'))->not->toHaveKey('state');
})->with([['lesson', 'member'], ['page', 'member'], ['page', 'owner'], ['page', 'admin']]);

test('a closed step beside the page gives nothing of its target', function (?string $title) {
    $this->shut->update(['title' => $title]);
    besideStart();
    $answer = besideVisit(besideUrl($this->lesson->page))->assertOk();
    $shut = $answer->json('props.program.stages.0.steps.2');

    expect($shut)->toMatchArray(['title' => $title, 'type' => 'lesson', 'can_open' => false])->not->toHaveKey('target')
        ->and($answer->getContent())->not->toContain(BESIDE_SECRET)->not->toContain($this->shut->page->cuid)->not->toContain($this->closed->cuid);
})->with([null, 'Writing for readers']);

test('the program in the address opens nothing', function () {
    besideStart();
    $without = besideVisit(besideUrl($this->shut->page, []));
    $with = besideVisit(besideUrl($this->shut->page));

    expect($with->status())->toBe($without->status())->not->toBe(200)
        ->and($with->getContent())->not->toContain(BESIDE_SECRET)
        ->and(besideEnrolment()->last_step_id)->toBeNull();
});

test('without a program that this person started and that holds the page, the page is the page of today', function (string $case) {
    $role = $case === 'a draft, for the people who write it' ? 'owner' : 'member';
    $case === 'not started' || besideStart(role: $role);
    $page = $this->lesson->page;
    $query = ['program' => 'notes-that-work'];
    match ($case) {
        'no parameter' => $query = [],
        'an unknown program' => $query = ['program' => 'nothing-here'],
        'an empty one' => $query = ['program' => ''],
        'a list' => $query = ['program' => ['notes-that-work']],
        // An address can hold any byte, also one that is not a letter in UTF-8
        'a byte that is not text' => $query = ['program' => "\xff"],
        'half a letter' => $query = ['program' => "\xED\xA0\x80"],
        'not started' => null,
        'a draft', 'a draft, for the people who write it' => $this->program->update(['state' => KnowiiProgramState::Draft]),
        'a page that is not a step' => $page = Page::factory()->inSpace($this->course)->create(['position' => 9]),
        'a step that left the program' => $this->lesson->delete(),
    };
    $answer = besideVisit(besideUrl($page, $query), $role)->assertOk();

    expect($answer->json('props.program'))->toBeNull()
        ->and($answer->json('props.progress.done'))->toBeFalse()
        // The line is there when a program that they see holds the page
        ->and($answer->json('props.inProgram.slug'))->toBe(in_array($case, ['no parameter', 'an unknown program', 'an empty one', 'a list', 'a byte that is not text', 'half a letter'], true) ? 'notes-that-work' : null)
        ->and(besideEnrolmentStep($role))->toBeNull();
})->with(['no parameter', 'an unknown program', 'an empty one', 'a list', 'a byte that is not text', 'half a letter', 'not started', 'a draft', 'a draft, for the people who write it', 'a page that is not a step', 'a step that left the program']);

function besideEnrolmentStep(string $role): ?int
{
    return ProgramEnrolment::query()->where('user_id', test()->c[$role]->id)->first()?->last_step_id;
}

test('a program of another community, and one that another person started, change nothing', function () {
    $other = communityWithMembers();
    $foreign = Program::factory()->published()->create(['community_id' => $other['community']->id, 'slug' => 'elsewhere']);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($foreign)->create())->create();
    besideStart(role: 'admin');

    foreach (['elsewhere', 'notes-that-work'] as $slug) {
        $answer = besideVisit(besideUrl($this->page->page, ['program' => $slug]))->assertOk();
        expect($answer->json('props.program'))->toBeNull()->and($answer->json('props.inProgram'))->toBeNull();
    }
});

test('a visitor of a public space reads the page of today', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Public]);
    $this->guides->update(['visibility' => KnowiiSpaceVisibility::Public]);
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });
    $answer = besideVisit(besideUrl($this->page->page), 'visitor')->assertOk();

    expect($answer->json('props.program'))->toBeNull()->and($answer->json('props.inProgram'))->toBeNull()
        ->and(preg_grep('/program/', $sql))->toBe([]);
});

test('the page asks the policy of the program: a start that stayed gives nothing to a person who is not a member', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Public]);
    $this->guides->update(['visibility' => KnowiiSpaceVisibility::Public]);
    $this->c['outside'] = User::factory()->create();
    ProgramEnrolment::query()->forceCreate([...collect(besideEnrolmentOf('member'))->except(['id', 'user_id'])->all(), 'user_id' => $this->c['outside']->id]);

    foreach ([[], ['program' => 'notes-that-work']] as $query) {
        $answer = besideVisit(besideUrl($this->page->page, $query), 'outside')->assertOk();
        expect($answer->json('props.program'))->toBeNull()->and($answer->json('props.inProgram'))->toBeNull();
    }
});

/**
 * @return array<string, mixed>
 */
function besideEnrolmentOf(string $role): array
{
    besideStart(role: $role);

    return besideEnrolment(role: $role)->getAttributes();
}

test('the program of the address wins over one with a later activity', function () {
    besideStart();
    $this->travel(1)->hours();
    besideStart(besideOther('second', $this->page->page));

    expect(besideVisit(besideUrl($this->page->page))->json('props.program.slug'))->toBe('notes-that-work');
});

test('a personal community has no program, and its pages ask nothing', function () {
    besideStart();
    $this->community->visibility = KnowiiCommunityVisibility::Personal;
    $beside = null;
    $page = $this->page->page;

    expect(besideQueries(function () use (&$beside, $page) {
        $beside = ProgramContext::of($this->c['member'], $this->community, $page, 'notes-that-work');
    }))->toBe(0)->and($beside->program)->toBeNull()->and($beside->line)->toBeNull();
});

test('an archived program and a completed one stay beside the page for the person who started them', function () {
    besideStart();
    $this->program->update(['state' => KnowiiProgramState::Archived]);
    besideEnrolment()->update(['completed_at' => now()]);

    expect(besideVisit(besideUrl($this->page->page))->json('props.program.slug'))->toBe('notes-that-work');
});

// ---------------------------------------------------------------------------------------------------------------------
// What stays on the page
// ---------------------------------------------------------------------------------------------------------------------

test('a live reload reads the program of the address again, with what the person did meanwhile', function () {
    besideStart();
    besideVisit(besideUrl($this->lesson->page))->assertOk();
    $this->program->update(['title' => 'Notes that work better']);
    $answer = besideVisit(besideUrl($this->lesson->page), headers: besideOnly('program'))->assertOk();
    expect($answer->json('props.program.title'))->toBe('Notes that work better')->and($answer->json('props'))->not->toHaveKey('page');

    // The program is a draft again while the page is open: the page gets the one of today
    $this->program->update(['state' => KnowiiProgramState::Draft]);
    $answer = besideVisit(besideUrl($this->lesson->page), headers: besideOnly('program,progress,inProgram'))->assertOk();
    expect($answer->json('props.program'))->toBeNull()->and($answer->json('props.progress.course.total'))->toBe(1);
});

test('a person whose session ended comes back to the page with its program after the sign-in', function () {
    $user = $this->c['member'];
    besideStart();
    $url = besideUrl($this->lesson->page);
    $this->get($url)->assertRedirect(route('login'));
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect($url);
    expect(session('url.intended'))->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// The step that was open last
// ---------------------------------------------------------------------------------------------------------------------

test('a full visit of the page of a step makes it the step that was open last, and "Continue" follows', function () {
    besideStart();
    $this->travel(2)->hours();
    besideVisit(besideUrl($this->page->page))->assertOk();

    expect(besideEnrolment())->last_step_id->toBe($this->page->id)->last_activity_at->equalTo(now())->toBeTrue();
    // The lesson before it is not done, and the person goes on where they were
    expect(app(FollowsPrograms::class)->next($this->c['member'], $this->program, false)?->id)->toBe($this->page->id);
});

test('"Continue" leads to the page of the step with its program', function () {
    besideStart();
    app('auth')->forgetGuards();
    $address = $this->actingAs(User::findOrFail($this->c['member']->id), 'web')
        ->get(route('programs.continue', ['communitySlug' => $this->community->slug, 'programSlug' => 'notes-that-work']))->assertStatus(303)->headers->get('Location');

    expect($address)->toBe(besideUrl($this->lesson->page))
        ->and(besideVisit((string) $address)->assertOk()->json('props.program.slug'))->toBe('notes-that-work');
});

test('no other request writes the step that was open last', function (string $case, int $status) {
    besideStart();
    $before = besideEnrolment()->getAttributes();
    $this->travel(2)->hours();
    $url = besideUrl($this->page->page);
    $answer = match ($case) {
        'a reload of some props' => besideVisit($url, headers: besideOnly('program')),
        'a read in advance' => besideVisit($url, headers: ['Purpose' => 'prefetch']),
        'a HEAD' => besideVisit($url, method: 'HEAD'),
        'an old version of the application' => besideVisit($url, headers: ['X-Inertia-Version' => 'old']),
        'a page without the program' => besideVisit(besideUrl($this->page->page, [])),
        'a page that does not open' => besideVisit(besideUrl($this->shut->page)),
        'a visit of another person' => besideVisit($url, 'admin'),
    };

    $answer->assertStatus($status);
    expect(besideEnrolment()->getAttributes())->toBe($before);
})->with([
    ['a reload of some props', 200],
    ['a read in advance', 200],
    ['a HEAD', 200],
    ['an old version of the application', 409],
    ['a page without the program', 200],
    ['a page that does not open', 403],
    ['a visit of another person', 200],
]);

test('a visit writes nothing when the program or the person changed after the answer', function (string $change) {
    besideStart();
    $member = $this->c['member'];
    match ($change) {
        'the step left the program' => $this->page->delete(),
        'the program is a draft again' => $this->program->update(['state' => KnowiiProgramState::Draft]),
        'the program is gone' => Program::query()->whereKey($this->program->id)->delete(),
        'the person left the program' => app(FollowsPrograms::class)->leave($member, $this->program, false),
        'the person left the community' => $this->community->removeUser($member),
        'a step of another program' => null,
    };
    $step = $change === 'a step of another program' ? besideOther('second', $this->lesson->page)->stages->first()->steps->first() : $this->page;
    app(FollowsPrograms::class)->visited($member, $this->program, $step->id);

    expect(ProgramEnrolment::query()->whereNotNull('last_step_id')->count())->toBe(0);
})->with(['the step left the program', 'the program is a draft again', 'the program is gone', 'the person left the program', 'the person left the community', 'a step of another program']);

test('the write after the answer changes nothing for the person when it fails, and its log line names nobody', function (string $table) {
    besideStart();
    $file = storage_path('logs/beside-error-'.getmypid().'.log');
    config()->set(['logging.channels.beside_error' => ['driver' => 'single', 'path' => $file], 'logging.default' => 'beside_error']);
    $page = $this->page->page;
    // An error of the database with the values of the row, as a real one has them
    DB::listen(function ($query) use ($table) {
        if ($query->connection->transactionLevel() > 1 && preg_match('/^(update|select).*"'.$table.'".*/', $query->sql) === 1) {
            $cause = new PDOException('SQLSTATE[23514]: Check violation: 7 ERROR: new row for relation "'.$table.'" violates check constraint "a_name_check" DETAIL: Failing row contains ('.implode(', ', $query->bindings).', Notes that work).');
            $cause->errorInfo = ['23514', 7, 'x'];
            throw new QueryException('pgsql', $query->sql, $query->bindings, $cause);
        }
    });
    $answer = besideVisit(besideUrl($page));
    $log = (string) file_get_contents($file);
    unlink($file);

    $answer->assertOk();
    expect($answer->json('props.page.cuid'))->toBe($page->cuid)->and($answer->json('props.program.slug'))->toBe('notes-that-work')
        ->and(besideEnrolment()->last_step_id)->toBeNull()
        ->and(substr_count($log, 'a query on the progress of a person'))->toBeGreaterThan(0)
        ->and($log)->toContain('a_name_check')->not->toContain('userId')->not->toContain('Notes that work')->not->toContain('Failing row')->not->toContain($page->cuid)->not->toContain($page->title)
        ->not->toMatch('/(update|select) .*"'.$table.'"/');
})->with(['program_enrolments', 'community_members', 'programs']);

// ---------------------------------------------------------------------------------------------------------------------
// The line of a page without the program
// ---------------------------------------------------------------------------------------------------------------------

test('the line has the number of the step in the path: the required steps before it count, closed or not', function () {
    besideStart();
    $second = ProgramStage::factory()->ofProgram($this->program)->create(['position' => 1]);
    // The place of a stage comes before the place of its steps
    $later = besideStep($this->guides, ['position' => 0], $second);
    $optional = besideStep($this->guides, ['required' => false]);
    $gone = besideStep($this->guides);
    $gone->page->delete();
    $lineOf = static fn (ProgramStep $step): ?array => besideVisit(besideUrl($step->page, []))->json('props.inProgram');

    expect($lineOf($this->lesson))->toBe(['title' => 'Notes that work', 'slug' => 'notes-that-work', 'step' => 1])
        ->and($lineOf($this->page)['step'])->toBe(2)
        ->and($lineOf($this->last)['step'])->toBe(5)
        ->and($lineOf($optional)['step'])->toBeNull()
        ->and($lineOf($later)['step'])->toBe(6);
});

test('the line is about the program with the last activity, and never about a draft or a completed one', function () {
    $page = $this->page->page;
    $second = besideOther('second', $page);
    besideStart();
    $this->travel(1)->hours();
    besideStart($second);
    $slug = static fn (array $query = []): ?string => besideVisit(besideUrl($page, $query))->json('props.inProgram.slug');

    expect($slug())->toBe('second');
    $this->travel(1)->hours();
    besideEnrolment()->update(['last_activity_at' => now()]);
    expect($slug())->toBe('notes-that-work')->and($slug(['program' => 'unknown']))->toBe('notes-that-work');
    besideEnrolment()->update(['completed_at' => now()]);
    expect($slug())->toBe('second');
    $second->update(['state' => KnowiiProgramState::Draft]);
    expect($slug())->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// The queries
// ---------------------------------------------------------------------------------------------------------------------

test('the program costs one query to a page without it, whatever the person started, and a fixed number to a page with it', function (string $role) {
    $asked = 0;
    DB::listen(function ($query) use (&$asked) {
        $asked += (int) preg_match('/program_enrolments.*program_steps|program_steps.*program_enrolments/s', $query->sql);
    });
    foreach (['lesson', 'page'] as $target) {
        $page = $this->{$target}->page;
        $visit = static fn (array $query) => besideVisit(besideUrl($page, $query), $role)->assertOk();
        // The first visit of the day writes its date
        $visit([]);
        $asked = 0;
        $before = besideQueries(static fn () => $visit([]));
        expect($asked)->toBe(1);
        // The path of a program that this person did not start is not read
        expect(besideQueries(static fn () => $visit(['program' => 'notes-that-work'])))->toBe($before);

        besideStart(role: $role);
        foreach (['b', 'c', 'd'] as $slug) {
            besideStart(besideOther($slug.$target, $page), $role);
        }
        expect(besideQueries(static fn () => $visit([])))->toBe($before)
            ->and(besideQueries(static fn () => $visit(['program' => 'unknown'])))->toBe($before);

        $totals = [];
        foreach ([1, 2] as $_) {
            // The path, and the write of the step that was open last
            $totals[] = besideQueries(static fn () => $visit(['program' => 'notes-that-work'])) - $before;
            for ($more = 0; $more < 18; $more++) {
                besideStep($this->guides);
                besideStep($this->closed);
                besideStep($this->course);
            }
        }
        expect($totals[1])->toBe($totals[0])->and($totals[0])->toBeLessThanOrEqual(18);
        ProgramStep::query()->where('program_id', $this->program->id)->where('position', '>', $this->last->position)->delete();
        app(FollowsPrograms::class)->leave($this->c[$role], $this->program, false);
    }
})->with(['owner', 'member']);

// ---------------------------------------------------------------------------------------------------------------------
// The program beside a free lesson (#1881, ADR 0086, design 5.3)
// ---------------------------------------------------------------------------------------------------------------------

test('a program is beside a free lesson when the lesson is the step, for a person who started it', function () {
    Page::query()->toBase()->where('id', $this->shut->page_id)->update(['free_preview' => true]);
    $page = $this->shut->page;

    // Not started: the parameter gives nothing
    $before = besideVisit(besideUrl($page))->assertOk();
    expect([$before->json('component'), $before->json('props.program'), $before->json('props.inProgram')])->toBe(['SpacePages/Preview', null, null]);

    besideStart();
    expect(besideVisit(besideUrl($page, []))->assertOk()->json('props.inProgram.slug'))->toBe('notes-that-work')
        ->and(besideEnrolment()->last_step_id)->toBeNull();
    $with = besideVisit(besideUrl($page))->assertOk();
    expect($with->json('component'))->toBe('SpacePages/Preview')
        ->and($with->json('props.program.slug'))->toBe('notes-that-work')
        ->and($with->json('props.program.stages.0.steps.2.can_open'))->toBeTrue()
        ->and(besideEnrolment()->last_step_id)->toBe($this->shut->id);
});

test('a program with the whole closed course as a step is not beside a free lesson of it', function (bool $hasParameter) {
    $lesson = Page::factory()->inSpace($this->closed)->create(['title' => 'The free one', 'position' => 5]);
    Page::query()->toBase()->where('id', $lesson->id)->update(['free_preview' => true]);
    $program = Program::factory()->published()->create(['community_id' => $this->community->id, 'slug' => 'whole-course', 'title' => 'The whole course']);
    $stage = ProgramStage::factory()->ofProgram($program)->create();
    ProgramStep::factory()->inStage($stage)->to(KnowiiProgramStepKind::Space, $this->closed)->create();
    besideStart($program);

    $answer = besideVisit(besideUrl($lesson, $hasParameter ? ['program' => 'whole-course'] : []))->assertOk();

    expect($answer->json('component'))->toBe('SpacePages/Preview')
        ->and([$answer->json('props.program'), $answer->json('props.inProgram')])->toBe([null, null])
        ->and([besideEnrolment($program)->last_step_id, besideEnrolment($program)->last_page_id])->toBe([null, null])
        ->and($answer->getContent())->not->toContain(BESIDE_SECRET)->not->toContain('The whole course');

    // The control: with the access, the program is beside the lesson
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Staff']);
    $this->closed->accessGroups()->attach($group);
    $group->members()->attach($this->c['member']);
    $open = besideVisit(besideUrl($lesson, ['program' => 'whole-course']))->assertOk();
    expect($open->json('component'))->toBe('SpacePages/Show')->and($open->json('props.program.slug'))->toBe('whole-course');
})->with([true, false]);

// ---------------------------------------------------------------------------------------------------------------------
// The program beside the page, for a person who tries it (#1881, design free-preview.md, 5.3 and rules 14 to 16)
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The door of the program lets the people of a new group in, and the lesson of the closed course is free
 */
function besideDoor(?Program $program = null): AccessGroup
{
    $program ??= test()->program;
    $gold = AccessGroup::query()->create(['community_id' => $program->community_id, 'name' => 'Gold '.$program->id]);
    $program->update(['door' => 'groups']);
    $program->accessGroups()->sync([$gold->id => ['community_id' => $program->community_id]]);
    Page::query()->toBase()->where('id', test()->shut->page_id)->update(['free_preview' => true]);

    return $gold;
}

test('a person who tries has the program beside a free lesson and beside an open page, and nothing is written', function (string $target, string $component) {
    besideDoor();
    $answer = besideVisit(besideUrl($this->{$target}->page))->assertOk();

    expect($answer->json('component'))->toBe($component)
        ->and($answer->json('props.program.slug'))->toBe('notes-that-work')
        ->and($answer->json('props.program.way_in'))->toBe(['type' => 'team'])
        ->and($answer->json('props.program.stages.0.steps.*.can_open'))->toBe([true, true, true, true, true])
        ->and($answer->json('props.program.stages.0.steps.*.free_preview'))->toBe([false, false, true, null, false])
        ->and($answer->json('props.inProgram'))->toBeNull()
        ->and(ProgramEnrolment::query()->count())->toBe(0);
})->with([['shut', 'SpacePages/Preview'], ['page', 'SpacePages/Show'], ['lesson', 'SpacePages/Show']]);

test('without the parameter, the page says nothing of a program that the person tries', function (string $target) {
    besideDoor();
    $answer = besideVisit(besideUrl($this->{$target}->page, []))->assertOk();

    expect([$answer->json('props.program'), $answer->json('props.inProgram')])->toBe([null, null]);
})->with(['shut', 'page']);

test('the program of the address is beside the page for nobody else without a start', function (string $case) {
    $gold = besideDoor();
    $role = in_array($case, ['the owner', 'an admin'], true) ? ['the owner' => 'owner', 'an admin' => 'admin'][$case] : 'member';
    match ($case) {
        'a person in the group' => $gold->members()->attach($this->c['member']),
        'a program for every member' => $this->program->update(['door' => 'members']),
        'an archived program' => $this->program->update(['state' => KnowiiProgramState::Archived]),
        'a draft' => $this->program->update(['state' => KnowiiProgramState::Draft]),
        'a page that is not a step any more' => $this->page->delete(),
        'the owner', 'an admin' => null,
    };
    $answer = besideVisit(besideUrl($this->page->page), $role)->assertOk();

    expect([$answer->json('props.program'), $answer->json('props.inProgram')])->toBe([null, null]);
})->with(['a person in the group', 'a program for every member', 'an archived program', 'a draft', 'a page that is not a step any more', 'the owner', 'an admin']);

test('a program that a person tries is beside a lesson only when the lesson is the step', function (string $course) {
    $lesson = Page::factory()->inSpace($this->{$course})->create(['title' => 'The free one', 'position' => 5]);
    $program = Program::factory()->published()->create(['community_id' => $this->community->id, 'slug' => 'whole-course', 'title' => 'The whole course']);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->to(KnowiiProgramStepKind::Space, $this->{$course})->create();
    besideDoor($program);
    Page::query()->toBase()->where('id', $lesson->id)->update(['free_preview' => true]);
    $answer = besideVisit(besideUrl($lesson, ['program' => 'whole-course']))->assertOk();

    expect([$answer->json('props.program'), $answer->json('props.inProgram')])->toBe([null, null])
        ->and($answer->getContent())->not->toContain('The whole course');
})->with(['course', 'closed']);

test('a person who started follows the program also after they left the group: the visit is written', function () {
    $gold = besideDoor();
    $gold->members()->attach($this->c['member']);
    besideStart();
    $gold->members()->detach($this->c['member']);
    $answer = besideVisit(besideUrl($this->shut->page))->assertOk();

    expect($answer->json('props.program.slug'))->toBe('notes-that-work')
        ->and($answer->json('props.program.way_in'))->toBeNull()
        ->and(besideEnrolment()->last_step_id)->toBe($this->shut->id);
});

test('beside a space, an event and a resource there is no program that the person tries', function () {
    besideDoor();
    ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Space, $this->guides)->create(['position' => 9]);

    expect(ProgramContext::of($this->c['member'], $this->community, $this->guides, 'notes-that-work')->program)->toBeNull();
    besideStart(role: 'owner');
    expect(ProgramContext::of($this->c['owner'], $this->community, $this->guides, 'notes-that-work')->program?->slug)->toBe('notes-that-work');
});

test('the program of the address wins over a started one, which has its line when the person can start the first', function () {
    besideStart(besideOther('second', $this->page->page));
    $gold = besideDoor();
    $answer = besideVisit(besideUrl($this->page->page))->assertOk();
    expect([$answer->json('props.program.slug'), $answer->json('props.inProgram')])->toBe(['notes-that-work', null]);

    $gold->members()->attach($this->c['member']);
    $answer = besideVisit(besideUrl($this->page->page))->assertOk();
    expect([$answer->json('props.program'), $answer->json('props.inProgram.slug')])->toBe([null, 'second']);
});

test('a program that a person tries costs a fixed number of queries, whatever its steps and their starts', function () {
    besideDoor();
    $visit = fn (array $query = ['program' => 'notes-that-work']) => besideVisit(besideUrl($this->page->page, $query))->assertOk();
    $visit();
    $without = besideQueries(static fn () => $visit(['program' => 'unknown']));
    expect(besideQueries(static fn () => $visit([])))->toBe($without);
    $one = besideQueries(static fn () => $visit());
    for ($more = 0; $more < 18; $more++) {
        besideStep($this->guides);
        besideStep($this->closed);
    }
    besideStart(besideOther('second', $this->page->page));

    expect(besideQueries(static fn () => $visit()))->toBe($one)->and($one - $without)->toBeLessThanOrEqual(18);
});
