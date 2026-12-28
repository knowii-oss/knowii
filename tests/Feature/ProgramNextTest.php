<?php

use App\Actions\Programs\ProgramNext;
use App\ApiRoutes;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Programs\ProgramsChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramLink;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * What comes next (#1868, ADR 0085, design 6.4): the programs that the managers name after a program, each with the words that
 * say for whom it is. Who writes the list, and what each reader gets of it.
 */

const NEXT_SECRET = 'QUOKKA';

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
    // With a step, or a published program takes no save
    $this->make = fn (string $title, string $state = 'published'): Program => tap(($state === 'draft' ? Program::factory() : Program::factory()->{$state}())
        ->create(['community_id' => $this->community->id, 'title' => $title]), fn (Program $program) => ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->create());
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'One good page']);
    $this->step = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->program)->create())->toPage(Page::factory()->inSpace($this->space)->create())->create();
    $this->letters = ($this->make)('Letters that people answer');
    $this->withoutVite();
});

/**
 * @param  array<string, mixed>  $body
 */
function nextCall(string $method, array $body = [], string $role = 'owner', ?Program $program = null, string $rest = ''): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => ($program ?? test()->program)->cuid]).$rest, $body);
}

/**
 * Puts these programs after the program, past the actions
 */
function nextLinks(Program $program, Program ...$next): void
{
    foreach (array_values($next) as $position => $one) {
        ProgramLink::query()->create(['community_id' => $program->community_id, 'program_id' => $program->id, 'next_program_id' => $one->id, 'position' => $position, 'for_whom' => 'For '.$one->title]);
    }
}

/**
 * The stored list: the title of each program and its words, in their order
 *
 * @return array<string, string>
 */
function storedNext(?Program $program = null): array
{
    return ProgramLink::query()->where('program_id', ($program ?? test()->program)->id)->with('nextProgram')->orderBy('position')->get()
        ->mapWithKeys(fn (ProgramLink $link): array => [$link->nextProgram->title => $link->for_whom])->all();
}

/**
 * The props of a page for this person. With `only`, the reload of these props of the page of a program
 *
 * @param  list<string>  $only
 * @return array<string, mixed>
 */
function nextPage(string $url, string $role = 'member', array $only = []): array
{
    app('auth')->forgetGuards();

    return test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web')
        ->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            ...($only === [] ? [] : ['X-Inertia-Partial-Component' => 'Programs/Show', 'X-Inertia-Partial-Data' => implode(',', $only)])])->assertOk()->json('props');
}

function nextUrl(string $route = 'programs.show', ?Program $program = null): string
{
    return route($route, ['communitySlug' => test()->community->slug, 'programSlug' => ($program ?? test()->program)->slug]);
}

function nextQueries(Closure $visit): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $visit();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

// ---------------------------------------------------------------------------------------------------------------------
// The save
// ---------------------------------------------------------------------------------------------------------------------

test('the people who write the programs name the ones that come next: the whole list, in its order', function (string $role) {
    $draft = ($this->make)('Give good feedback', 'draft');
    $entry = fn (Program $program, string $words): array => ['program' => $program->cuid, 'for_whom' => $words];
    $save = fn (array $body): TestResponse => nextCall('PATCH', $body, $role)->assertOk();

    $save(['next_programs' => [$entry($this->letters, ' If you want an answer '), $entry($draft, 'If you read for a friend')]])
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.next_programs.*.title', ['Letters that people answer', 'Give good feedback'])
        ->assertJsonPath('data.next_programs.*.for_whom', ['If you want an answer', 'If you read for a friend'])
        ->assertJsonPath('data.next_programs.*.state', ['published', 'draft']);
    // The same list, and a save of another field
    $save(['next_programs' => [$entry($this->letters, 'If you want an answer'), $entry($draft, 'If you read for a friend')]])->assertJsonPath('data.version', 2);
    $save(['title' => 'Two good pages'])->assertJsonPath('data.version', 3)->assertJsonCount(2, 'data.next_programs');
    // Another order, other words, and a program less
    $save(['next_programs' => [$entry($draft, 'If you read for a friend'), $entry($this->letters, 'If you want an answer')]])->assertJsonPath('data.version', 4)
        ->assertJsonPath('data.next_programs.*.title', ['Give good feedback', 'Letters that people answer']);
    $save(['next_programs' => [$entry($draft, 'If you help a friend'), $entry($this->letters, 'If you want an answer')]])->assertJsonPath('data.version', 5);
    $save(['next_programs' => [$entry($this->letters, 'If you want an answer')]])->assertJsonPath('data.version', 6);
    expect(storedNext())->toBe(['Letters that people answer' => 'If you want an answer']);
    $save(['next_programs' => []])->assertJsonPath('data.version', 7)->assertJsonPath('data.next_programs', []);
    expect(storedNext())->toBe([]);
})->with(['owner', 'admin', 'moderator']);

test('two programs can come after each other, and a new program gets its list with its title', function () {
    nextLinks($this->program, $this->letters);
    nextCall('PATCH', ['next_programs' => [['program' => $this->program->cuid, 'for_whom' => 'If you want a longer text']]], program: $this->letters)->assertOk();
    expect(storedNext($this->letters))->toBe(['One good page' => 'If you want a longer text']);

    $create = fn (array $next): TestResponse => $this->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), ['title' => 'Notes that work', 'next_programs' => $next]);
    $create([['program' => 'tz4a98xxat96iws9zmbrgj3a', 'for_whom' => 'For you']])->assertUnprocessable();
    expect(Program::query()->where('title', 'Notes that work')->exists())->toBeFalse();
    $create([['program' => $this->program->cuid, 'for_whom' => 'If you have ten notes']])->assertCreated()->assertJsonPath('data.next_programs.0.title', 'One good page');
});

test('a refused list saves nothing', function (Closure $next, int $status, string $place, ?string $message = null) {
    nextLinks($this->program, $this->letters);
    $before = storedNext();

    $answer = nextCall('PATCH', ['title' => 'Another title', 'next_programs' => $next->call($this)])->assertStatus($status)->assertJsonStructure(['errors' => [$place]]);
    if ($message !== null) {
        expect($answer->json('errors'))->toBe([$place => [$message]]);
    }
    expect(storedNext())->toBe($before)->and($this->program->fresh()->only(['title', 'version']))->toBe(['title' => 'One good page', 'version' => 1]);
})->with([
    'no list' => [fn () => 'letters', 400, 'next_programs'],
    'null' => [fn () => null, 400, 'next_programs'],
    'an entry that is no object' => [fn () => ['letters'], 400, 'next_programs.0'],
    'an entry with another field' => [fn () => [['program' => $this->letters->cuid, 'for_whom' => 'For you', 'title' => 'Letters']], 400, 'next_programs.0'],
    'no program' => [fn () => [['for_whom' => 'For you']], 400, 'next_programs.0.program'],
    'no words' => [fn () => [['program' => $this->letters->cuid, 'for_whom' => '  ']], 400, 'next_programs.0.for_whom'],
    'words that are too long' => [fn () => [['program' => $this->letters->cuid, 'for_whom' => str_repeat('a', 161)]], 400, 'next_programs.0.for_whom'],
    'more than three' => [fn () => array_map(fn (int $n) => ['program' => ($this->make)('Program '.$n)->cuid, 'for_whom' => 'For you'], range(1, 4)), 400, 'next_programs'],
    'the program itself' => [fn () => [['program' => $this->letters->cuid, 'for_whom' => 'For you'], ['program' => $this->program->cuid, 'for_whom' => 'For you']], 422, 'next_programs.1.program', ProgramNext::ITSELF],
    'one program twice' => [fn () => [['program' => $this->letters->cuid, 'for_whom' => 'For you'], ['program' => $this->letters->cuid, 'for_whom' => 'For me']], 422, 'next_programs.1.program', ProgramNext::TWICE],
    'a program that does not exist' => [fn () => [['program' => 'tz4a98xxat96iws9zmbrgj3a', 'for_whom' => 'For you']], 422, 'next_programs.0.program', ProgramNext::NO_SUCH_PROGRAM],
    'a program of another community' => [fn () => [['program' => Program::factory()->published()->create()->cuid, 'for_whom' => 'For you']], 422, 'next_programs.0.program', ProgramNext::NO_SUCH_PROGRAM],
    'an archived program' => [fn () => [['program' => ($this->make)('Ten days', 'archived')->cuid, 'for_whom' => 'For you']], 422, 'next_programs.0.program', ProgramNext::ARCHIVED],
]);

test('a program that was archived after it came in the list does not stop a save', function () {
    $old = ($this->make)('Ten days', 'archived');
    nextLinks($this->program, $old);

    nextCall('PATCH', ['next_programs' => [['program' => $old->cuid, 'for_whom' => 'If you like short texts'], ['program' => $this->letters->cuid, 'for_whom' => 'For you']]])->assertOk()
        ->assertJsonPath('data.next_programs.*.state', ['archived', 'published']);
});

test('a member does not write the list, and the list is a part of the version', function () {
    $body = ['next_programs' => [['program' => $this->letters->cuid, 'for_whom' => 'For you']]];
    nextCall('PATCH', $body, 'member')->assertForbidden();
    nextCall('PATCH', [...$body, 'expected_version' => 1])->assertOk();
    nextCall('PATCH', ['next_programs' => [], 'expected_version' => 1])->assertConflict()->assertJsonPath('data.next_programs.0.title', 'Letters that people answer');
    expect(storedNext())->toBe(['Letters that people answer' => 'For you']);
});

test('a program that is deleted leaves each list, and its own list goes with it', function () {
    nextLinks($this->program, $this->letters);
    nextLinks($this->letters, $this->program);

    nextCall('DELETE', program: $this->letters)->assertNoContent();
    expect(ProgramLink::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// The readers
// ---------------------------------------------------------------------------------------------------------------------

test('a member never gets a program of the list that is a draft or archived, on no page and in no answer', function (string $state) {
    $hidden = ($this->make)(NEXT_SECRET, $state);
    nextLinks($this->program, $hidden, $this->letters);
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    app(MarksProgramSteps::class)->mark($this->c['member'], $this->program, $this->step->cuid);

    $page = route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->space->slug, 'pageSlug' => $this->step->page->slug, 'program' => $this->program->slug]);
    $answers = [
        'the page of the program' => nextPage(nextUrl()),
        'the page of its last step' => nextPage($page),
        'the home' => nextPage(route('communities.show', ['communitySlug' => $this->community->slug])),
        'the program in the API' => nextCall('GET', role: 'member')->assertOk()->json(),
    ];
    expect(array_column($answers['the page of the program']['program']['next_programs'], 'title'))->toBe(['Letters that people answer'])
        ->and(array_column($answers['the page of its last step']['program']['next_programs'], 'title'))->toBe(['Letters that people answer'])
        ->and(array_column($answers['the program in the API']['data']['next_programs'], 'title'))->toBe(['Letters that people answer']);
    foreach ($answers as $where => $answer) {
        $json = (string) json_encode($answer);
        expect(str_contains($json, NEXT_SECRET))->toBeFalse($where)
            ->and(str_contains($json, $hidden->cuid))->toBeFalse($where);
    }

    // The people who write the programs get the whole list, and what each one is
    foreach ([nextPage(nextUrl(), 'owner'), nextPage(nextUrl('programs.edit'), 'owner'), ['program' => nextCall('GET', role: 'moderator')->json('data')]] as $answer) {
        expect(array_column($answer['program']['next_programs'], 'state', 'title'))->toBe([NEXT_SECRET => $state, 'Letters that people answer' => 'published']);
    }
})->with(['draft', 'archived']);

test('the list for a member names no state, and says whether they can start each program and what they did in it', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => NEXT_SECRET]);
    $forGroup = Program::factory()->published()->forGroups($group)->create(['community_id' => $this->community->id, 'title' => 'Publish each month']);
    $this->letters->update(['emoji' => '✉️']);
    nextLinks($this->program, $this->letters, $forGroup);
    app(FollowsPrograms::class)->start($this->c['member'], $this->letters);

    $next = nextPage(nextUrl())['program']['next_programs'];
    expect($next[0])->toMatchArray(['cuid' => $this->letters->cuid, 'title' => 'Letters that people answer', 'slug' => $this->letters->slug, 'emoji' => '✉️', 'for_whom' => 'For Letters that people answer', 'can_start' => true])
        ->and(array_keys($next[0]))->toBe(['cuid', 'title', 'slug', 'emoji', 'for_whom', 'can_start', 'progress'])
        ->and($next[0]['progress']['started_at'])->not->toBeNull()
        ->and($next[1])->toMatchArray(['title' => 'Publish each month', 'can_start' => false, 'progress' => ['started_at' => null, 'completed_at' => null]])
        ->and(json_encode($next))->not->toContain(NEXT_SECRET);

    $group->members()->attach($this->c['member']);
    expect(nextPage(nextUrl())['program']['next_programs'][1]['can_start'])->toBeTrue();
});

test('the answer of each change of the own progress holds what comes next: the page puts it in the place of its program', function () {
    nextLinks($this->program, ($this->make)(NEXT_SECRET, 'draft'), $this->letters);
    $mark = '/steps/'.$this->step->cuid.'/mark';
    $stage = '/stages/'.$this->step->stage->cuid.'/marks';

    foreach ([['PUT', '/enrolment', []], ['PUT', $mark, []], ['DELETE', $mark, []], ['PUT', $stage, []], ['DELETE', $stage, ['steps' => [$this->step->cuid]]]] as [$method, $rest, $body]) {
        $answer = nextCall($method, $body, 'member', rest: $rest)->assertOk()->assertJsonPath('data.next_programs.*.title', ['Letters that people answer']);
        expect($answer->getContent())->not->toContain(NEXT_SECRET);
    }
});

test('the list says what the reader did in a program, and nothing of another person', function () {
    nextLinks($this->program, $this->letters);
    app(FollowsPrograms::class)->start($this->c['admin'], $this->letters);
    app(FollowsPrograms::class)->start($this->c['moderator'], $this->letters);

    nextCall('GET', role: 'member')->assertOk()->assertJsonCount(1, 'data.next_programs')->assertJsonPath('data.next_programs.0.progress', ['started_at' => null, 'completed_at' => null]);
});

test('a page of a step has the list only when nothing is left to do, and a list of programs has none', function () {
    nextLinks($this->program, $this->letters);
    $second = ProgramStep::factory()->inStage($this->step->stage)->toPage(Page::factory()->inSpace($this->space)->create())->create(['position' => 1]);
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    $visit = fn (): array => nextPage(route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->space->slug, 'pageSlug' => $this->step->page->slug, 'program' => $this->program->slug]))['program'];

    app(MarksProgramSteps::class)->mark($this->c['member'], $this->program, $this->step->cuid);
    expect($visit())->not->toHaveKey('next_programs');
    app(MarksProgramSteps::class)->mark($this->c['member'], $this->program, $second->cuid);
    expect(array_column($visit()['next_programs'], 'title'))->toBe(['Letters that people answer'])
        ->and(nextPage(route('programs.index', ['communitySlug' => $this->community->slug]))['programs'][0])->not->toHaveKey('next_programs');
});

test('the other programs of a person who writes them are the ones that they can start, also behind the door of a group', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    Program::factory()->published()->forGroups($group)->create(['community_id' => $this->community->id, 'title' => 'For Gold']);
    $count = function (string $role): ?int {
        app(FollowsPrograms::class)->start($this->c[$role], $this->program);
        app(MarksProgramSteps::class)->mark($this->c[$role], $this->program, $this->step->cuid);

        return nextPage(nextUrl(), $role)['program']['other_programs']['count'] ?? null;
    };

    expect($count('member'))->toBe(1)->and($count('admin'))->toBe(2);
    // The start of another person takes nothing away
    app(FollowsPrograms::class)->start($this->c['admin'], $this->letters);
    expect($count('member'))->toBe(1)->and($count('admin'))->toBe(1);
});

test('at the end, a program without a next one to start says which others the person can start, in the page and in the answer of the last mark', function () {
    $others = ['count' => 1, 'program' => ['title' => 'Letters that people answer', 'slug' => $this->letters->slug]];
    $mark = '/steps/'.$this->step->cuid.'/mark';
    $page = route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->space->slug, 'pageSlug' => $this->step->page->slug, 'program' => $this->program->slug]);
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    // Before the end, the page has no place for it
    expect(nextPage(nextUrl())['program'])->not->toHaveKey('other_programs');

    nextCall('PUT', role: 'member', rest: $mark)->assertOk()->assertJsonPath('data.other_programs', $others);
    expect(nextPage(nextUrl())['program']['other_programs'])->toBe($others)
        ->and(nextPage($page)['program']['other_programs'])->toBe($others);
    nextCall('GET', role: 'member')->assertJsonPath('data.other_programs', $others);

    // The choice of the team is enough
    nextLinks($this->program, $this->letters);
    expect(nextPage(nextUrl())['program'])->not->toHaveKey('other_programs');
});

test('a change of the list of a draft tells the members nothing, and a change of a published program names the community only', function () {
    Event::fake([ProgramsChanged::class]);
    $draft = ($this->make)(NEXT_SECRET, 'draft');
    $next = fn (Program $program): array => ['next_programs' => [['program' => $program->cuid, 'for_whom' => 'For you']]];

    app(UpdatesPrograms::class)->update($this->c['owner'], $draft, $next($this->letters));
    Event::assertNotDispatched(ProgramsChanged::class);
    app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, $next($draft));
    Event::assertDispatchedTimes(ProgramsChanged::class, 1);
    expect(Event::dispatched(ProgramsChanged::class)->sole()[0]->broadcastWith())->toBe(['community_cuid' => $this->community->cuid]);
});

test('the list costs at most 3 queries, whatever its programs, and the page keeps to 18 on top of its shell (design 6.8)', function (string $role) {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    $visit = fn (string $prop = 'program'): int => nextQueries(fn () => nextPage(nextUrl(), $role, [$prop]));
    $program = fn (int $n): Program => Program::factory()->published()->forGroups($group)->create(['community_id' => $this->community->id, 'title' => 'Program '.$n]);
    $visit();
    $without = $visit();
    nextLinks($this->program, $program(1));
    $one = $visit();
    ProgramLink::query()->delete();
    nextLinks($this->program, $program(2), $program(3), $this->letters);

    // The query of the list is there without a program too
    expect($visit())->toBe($one)->and($one - $without)->toBeLessThanOrEqual(2)->and($one - $visit('none'))->toBeLessThanOrEqual(18);

    // At the end, with programs that the person cannot start: one query more for the others
    app(FollowsPrograms::class)->start($this->c[$role], $this->program);
    app(MarksProgramSteps::class)->mark($this->c[$role], $this->program, $this->step->cuid);
    ProgramLink::query()->where('next_program_id', $this->letters->id)->delete();
    expect($visit() - $visit('none'))->toBeLessThanOrEqual(18);
})->with(['owner', 'moderator', 'member']);

test('only this class reads the list for a person: a draft and an archived program are for the people who write the programs', function () {
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/\bProgramLink\b|\bnextLinks\(|[\'"]nextLinks|\bprogram_links\b/', (string) file_get_contents($file->getPathname())) === 1) {
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        }
    }
    sort($files);

    expect($files)->toBe([
        // For the owner: each program by its cuid
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Programs/ProgramNext.php',
        'app/Models/Program.php',
        'app/Models/ProgramLink.php',
        'app/Support/NextPrograms.php',
    ]);
});
