<?php

use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramPaths;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/*
 * What a reader gets of each step of a program (#1861, ADR 0085, point 2): an open step gives its target, a closed one
 * gives nothing of it. A program opens nothing, for the people who write it too.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create(['result' => 'Ten notes']);
});

/**
 * The words that no answer about a closed step holds: they are in the row of the page and in the row of its space
 */
const PROGRAM_SECRET = 'zebra-crossing';

/**
 * A step of the program to a page of a new space. Each value of the page and of the space holds the secret word
 *
 * @param  array<string, mixed>  $space
 * @param  array<string, mixed>  $step
 */
function programStepTo(KnowiiSpaceType $type, array $space = [], array $step = []): ProgramStep
{
    $made = Space::factory()->inGroup(test()->group)->create([
        'type' => $type, 'visibility' => KnowiiSpaceVisibility::Members, 'name' => 'Space '.PROGRAM_SECRET, 'description' => 'About the '.PROGRAM_SECRET, ...$space,
    ]);
    $page = Page::factory()->inSpace($made)->create(['title' => 'Page '.PROGRAM_SECRET, 'body' => 'Text '.PROGRAM_SECRET]);

    return ProgramStep::factory()->inStage(test()->stage)->toPage($page)->create(['position' => ProgramStep::query()->count(), ...$step]);
}

/**
 * The program as an answer gives it to this person
 *
 * @return array<string, mixed>
 */
function programAsReadBy(User $user, bool $manages = false): array
{
    $reader = User::findOrFail($user->id);
    $program = Program::query()->whereKey(test()->program->id)->get();
    ProgramPaths::load($reader, $program, $manages);
    $request = Request::create('/');
    $request->setUserResolver(static fn () => $reader);

    return json_decode($program->sole()->toResource()->toResponse($request)->getContent(), true)['data'];
}

test('an open step gives its type, its title and the address of its target', function (KnowiiSpaceType $type, string $word) {
    $step = programStepTo($type, step: ['minutes' => 10]);
    $page = $step->page;

    expect(programAsReadBy($this->c['member'])['stages'])->toBe([[
        'cuid' => $this->stage->cuid, 'title' => null, 'text' => null, 'result' => 'Ten notes',
        'counts' => ['steps' => 1, 'minutes' => 10, 'done' => 0], 'has_result' => false,
        'steps' => [[
            'cuid' => $step->cuid, 'type' => $word, 'title' => 'Page '.PROGRAM_SECRET, 'minutes' => 10, 'required' => true, 'only_if' => null, 'can_open' => true,
            'target' => ['type' => 'page', 'cuid' => $page->cuid, 'slug' => $page->slug, 'space' => ['cuid' => $page->space->cuid, 'slug' => $page->space->slug]], 'free_preview' => false, 'done' => false, 'is_new' => false,
        ]],
    ]]);
})->with([[KnowiiSpaceType::Course, 'lesson'], [KnowiiSpaceType::Pages, 'page']]);

test('a web address is open for each person who sees the program', function () {
    ProgramStep::factory()->inStage($this->stage)->create(['cuid' => 'abcdefghijklmnopqrstuvwx', 'url' => 'https://example.com/video', 'title' => 'The video', 'required' => false, 'only_if' => 'Only if you use a tablet']);

    expect(programAsReadBy($this->c['member'])['stages'][0]['steps'])->toBe([[
        'cuid' => 'abcdefghijklmnopqrstuvwx', 'type' => 'link', 'title' => 'The video', 'minutes' => null, 'required' => false, 'only_if' => 'Only if you use a tablet',
        'can_open' => true, 'target' => ['type' => 'link', 'url' => 'https://example.com/video'], 'done' => false, 'is_new' => false,
    ]]);
});

test('a closed step gives nothing of its target, to a member and to a moderator who writes the program', function (KnowiiSpaceType $type, string $word, string $role) {
    $manages = $role === 'moderator';
    $silent = programStepTo($type, ['visibility' => KnowiiSpaceVisibility::Groups]);
    $named = programStepTo($type, ['visibility' => KnowiiSpaceVisibility::Groups], ['title' => 'Read the guide', 'minutes' => 5]);

    $answer = programAsReadBy($this->c[$role], $manages);

    $line = ['type' => $word, 'required' => true, 'only_if' => null, 'can_open' => false, 'done' => false, 'is_new' => false];
    expect($answer['stages'][0]['steps'])->toEqual([
        ['cuid' => $silent->cuid, 'title' => null, 'minutes' => null, ...$line, ...($manages ? ['own_title' => null, 'target_title' => null, 'gone' => false] : [])],
        ['cuid' => $named->cuid, 'title' => 'Read the guide', 'minutes' => 5, ...$line, ...($manages ? ['own_title' => 'Read the guide', 'target_title' => null, 'gone' => false] : [])],
    ]);

    // The whole answer: no word, no cuid and no slug of the pages and of the spaces
    $text = json_encode($answer);
    expect($text)->not->toContain(PROGRAM_SECRET);
    foreach ([$silent, $named] as $step) {
        expect($text)->not->toContain($step->page->cuid)->not->toContain($step->page->slug)->not->toContain($step->page->space->cuid)->not->toContain($step->page->space->slug);
    }
})->with([[KnowiiSpaceType::Course, 'lesson'], [KnowiiSpaceType::Pages, 'page']])->with(['member', 'moderator']);

test('a closed step in a space that shows locked gives the locked shape of the space, and nothing more', function (string $role) {
    $step = programStepTo(KnowiiSpaceType::Course, ['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true, 'name' => 'Advanced course', 'description' => 'About the '.PROGRAM_SECRET]);
    $space = $step->page->space;

    $answer = programAsReadBy($this->c[$role]);

    expect($answer['stages'][0]['steps'][0])->not->toHaveKey('target')
        ->and($answer['stages'][0]['steps'][0]['title'])->toBeNull()
        ->and($answer['stages'][0]['steps'][0]['locked_space'])->toBe([
            'cuid' => $space->cuid, 'name' => 'Advanced course', 'slug' => $space->slug, 'emoji' => $space->emoji ?? '', 'type' => 'course', 'space_group_cuid' => $this->group->cuid, 'locked' => true,
        ])
        ->and(json_encode($answer))->not->toContain(PROGRAM_SECRET)->not->toContain($step->page->cuid)->not->toContain($step->page->slug);
})->with(['member', 'moderator']);

test('a step that lost its target is for the people who write the program only', function () {
    $first = programStepTo(KnowiiSpaceType::Pages);
    $gone = programStepTo(KnowiiSpaceType::Pages, step: ['title' => 'Read the guide']);
    $last = programStepTo(KnowiiSpaceType::Pages);
    $gone->page->delete();

    // The steps of a member are a plain list: nothing says that one more is there
    $steps = programAsReadBy($this->c['member'])['stages'][0]['steps'];
    expect(array_is_list($steps))->toBeTrue()
        ->and(array_column($steps, 'cuid'))->toBe([$first->cuid, $last->cuid]);

    $managed = programAsReadBy($this->c['admin'], true)['stages'][0]['steps'];
    expect(array_column($managed, 'gone', 'cuid'))->toBe([$first->cuid => false, $gone->cuid => true, $last->cuid => false])
        ->and($managed[1])->toBe(['cuid' => $gone->cuid, 'type' => 'page', 'title' => 'Read the guide', 'minutes' => null, 'required' => true, 'only_if' => null, 'can_open' => false, 'done' => false, 'is_new' => false, 'own_title' => 'Read the guide', 'target_title' => null, 'gone' => true]);
});

test('the title that shows and the title that the managers wrote are two fields, the second one for them only', function () {
    programStepTo(KnowiiSpaceType::Pages);
    programStepTo(KnowiiSpaceType::Pages, step: ['title' => 'Read the guide']);

    $managed = programAsReadBy($this->c['owner'], true);
    expect(array_column($managed['stages'][0]['steps'], 'title'))->toBe(['Page '.PROGRAM_SECRET, 'Read the guide'])
        ->and(array_column($managed['stages'][0]['steps'], 'own_title'))->toBe([null, 'Read the guide'])
        // The editor says which title shows when the managers write none
        ->and(array_column($managed['stages'][0]['steps'], 'target_title'))->toBe(['Page '.PROGRAM_SECRET, 'Page '.PROGRAM_SECRET])
        ->and($managed)->toHaveKeys(['state', 'version']);

    $member = programAsReadBy($this->c['member']);
    expect(array_column($member['stages'][0]['steps'], 'title'))->toBe(['Page '.PROGRAM_SECRET, 'Read the guide'])
        ->and($member['stages'][0]['steps'][0])->not->toHaveKeys(['own_title'])
        ->and($member['stages'][0]['steps'][0])->not->toHaveKeys(['target_title'])
        ->and($member['stages'][0]['steps'][0])->not->toHaveKeys(['gone'])
        ->and($member)->not->toHaveKeys(['state'])
        ->and($member)->not->toHaveKeys(['version']);
});

test('the model of a closed step does not hold its page, and a step without a reader is closed', function () {
    $closed = programStepTo(KnowiiSpaceType::Pages, ['visibility' => KnowiiSpaceVisibility::Groups]);
    $programs = Program::query()->whereKey($this->program->id)->get();
    ProgramPaths::load($this->c['member'], $programs, false);
    $step = $programs->sole()->stages->sole()->steps->sole();
    expect($step->page_id)->toBe($closed->page_id)
        ->and($step->getRelation('page'))->toBeNull();

    // No reader was asked for: the page is open for every member, and the answer is closed all the same
    $open = programStepTo(KnowiiSpaceType::Pages)->load('page.space');
    $link = ProgramStep::factory()->inStage($this->stage)->create(['title' => 'The video']);
    foreach ([[$open, 'page', null], [$link, 'link', 'The video']] as [$step, $word, $title]) {
        expect($step->toResource()->resolve(Request::create('/')))->toBe([
            'cuid' => $step->cuid, 'type' => $word, 'title' => $title, 'minutes' => null, 'required' => true, 'only_if' => null, 'can_open' => false, 'target' => null,
        ]);
    }
});

test('the number of queries does not grow with the steps', function (string $role, bool $manages) {
    $count = function () use ($role, $manages): int {
        $reader = User::findOrFail($this->c[$role]->id);
        $program = Program::query()->whereKey($this->program->id)->with('community')->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ProgramPaths::load($reader, $program, $manages);
        $steps = $program->sole()->toResource()->resolve(Request::create('/'))['stages']->resolve(Request::create('/'))[0]['steps'];
        $steps = $steps->resolve(Request::create('/'));
        DB::disableQueryLog();
        expect(count($steps))->toBe(ProgramStep::query()->count())
            ->and(array_unique(array_column($steps, 'can_open')))->toHaveCount($role === 'member' ? 2 : 1);

        return count(DB::getQueryLog());
    };
    // Each step in a space of its own: open, closed, and closed in a space that shows locked
    $add = function (): void {
        programStepTo(KnowiiSpaceType::Course);
        programStepTo(KnowiiSpaceType::Pages, ['visibility' => KnowiiSpaceVisibility::Groups]);
        programStepTo(KnowiiSpaceType::Pages, ['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    };

    $add();
    $three = $count();
    for ($i = 0; $i < 19; $i++) {
        $add();
    }

    expect(ProgramStep::query()->count())->toBe(60)
        ->and($count())->toBe($three)
        ->and($three)->toBeLessThanOrEqual(12);
})->with([['member', false], ['owner', true]]);

test('several programs of several communities load in the same number of queries', function () {
    programStepTo(KnowiiSpaceType::Pages);
    $reader = User::findOrFail($this->c['member']->id);
    $queries = function () use ($reader): int {
        $programs = Program::query()->with('community')->get();
        $reader->unsetRelation('communities');
        DB::flushQueryLog();
        DB::enableQueryLog();
        ProgramPaths::load($reader, $programs, false);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $one = $queries();

    foreach (range(1, 3) as $ignored) {
        $community = Community::factory()->create();
        $community->users()->attach($reader, ['role' => 'member']);
        $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
        $stage = ProgramStage::factory()->ofProgram(Program::factory()->published()->create(['community_id' => $community->id]))->create();
        ProgramStep::factory()->inStage($stage)->toPage(Page::factory()->inSpace($space)->create())->create();
    }

    expect($queries())->toBe($one);
});

test('a step to a free lesson is open for a member without access to its space, and its neighbour without the mark stays closed (#1881, ADR 0086)', function (KnowiiSpaceType $type, string $role) {
    $free = programStepTo($type, ['visibility' => KnowiiSpaceVisibility::Groups]);
    $closed = ProgramStep::factory()->inStage($this->stage)->toPage(Page::factory()->inSpace($free->page->space)->create(['title' => 'The other lesson']))->create(['position' => 1]);
    $whole = ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Space, $free->page->space)->create(['position' => 2]);
    Page::query()->toBase()->where('id', $free->page_id)->update(['free_preview' => true]);

    $answer = programAsReadBy($this->c[$role]);
    $steps = $answer['stages'][0]['steps'];

    expect(array_column($steps, 'can_open', 'cuid'))->toBe([$free->cuid => true, $closed->cuid => false, $whole->cuid => false])
        ->and($steps[0]['title'])->toBe('Page '.PROGRAM_SECRET)
        // A hidden space: what the address of the lesson needs, without the identifier of the space
        ->and($steps[0]['target'])->toBe(['type' => 'page', 'cuid' => $free->page->cuid, 'slug' => $free->page->slug, 'space' => ['slug' => $free->page->space->slug]])
        ->and(json_encode($answer))->not->toContain($free->page->space->cuid)
        ->and($steps[1])->not->toHaveKey('target')
        ->and($steps[2])->not->toHaveKey('target')
        ->and(json_encode($answer))->not->toContain('The other lesson')->not->toContain($closed->page->cuid);
})->with([KnowiiSpaceType::Course, KnowiiSpaceType::Pages])->with(['member', 'moderator']);

test('a step to a free lesson names the space by its identifier for a person who sees it, open or locked (#1881, ADR 0086)', function (string $role, bool $isLocked, bool $hasCuid) {
    $step = programStepTo(KnowiiSpaceType::Course, ['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => $isLocked]);
    Page::query()->toBase()->where('id', $step->page_id)->update(['free_preview' => true]);
    $space = $step->page->space;

    expect(programAsReadBy($this->c[$role])['stages'][0]['steps'][0]['target']['space'])->toBe([...($hasCuid ? ['cuid' => $space->cuid] : []), 'slug' => $space->slug]);
})->with([['owner', false, true], ['member', true, true], ['member', false, false]]);
