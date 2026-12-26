<?php

use App\Actions\Programs\CreateProgram;
use App\Actions\Programs\ProgramInputRules;
use App\Actions\Programs\ProgramPublication;
use App\Actions\Programs\SaveProgramPath;
use App\Constants;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/*
 * The writes of a program (#1861, ADR 0085): its fields, its publication, and the save of its whole path.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->hidden = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Groups]);
    $this->program = Program::factory()->create(['community_id' => $this->community->id]);
});

/**
 * A new page of the open space, or of the given one
 *
 * @param  array<string, mixed>  $values
 */
function pathPage(?Space $space = null, array $values = []): Page
{
    return Page::factory()->inSpace($space ?? test()->space)->create($values);
}

/**
 * An entry of the body with a page as its target
 *
 * @param  array<string, mixed>  $words
 * @return array<string, mixed>
 */
function pathTo(Page|string $page, array $words = []): array
{
    return ['target' => ['type' => 'page', 'cuid' => $page instanceof Page ? $page->cuid : $page], ...$words];
}

/**
 * Saves these steps as the only stage of the program
 *
 * @param  list<array<string, mixed>>  $steps
 * @param  array<string, mixed>  $stage
 */
function savePath(array $steps, array $stage = [], ?User $user = null, ?int $version = null): Program
{
    $stored = test()->program->stages()->first();

    return app(SavesProgramPaths::class)->save(User::findOrFail(($user ?? test()->c['owner'])->id), test()->program->fresh(['community']), [
        'stages' => [[...($stored === null ? [] : ['cuid' => $stored->cuid]), ...$stage, 'steps' => $steps]],
        ...($version === null ? [] : ['expected_version' => $version]),
    ]);
}

/**
 * The stored steps, in their order
 *
 * @return list<ProgramStep>
 */
function storedPath(): array
{
    return ProgramStep::query()->where('program_id', test()->program->id)->orderBy('position')->orderBy('id')->get()->all();
}

/**
 * The errors of a rule that refuses the call, by place
 *
 * @return array<string, list<string>>
 */
function refusedWith(Closure $call): array
{
    try {
        $call();
    } catch (BusinessException $exception) {
        return $exception->getErrors();
    }

    return [];
}

test('the first save makes the stage and its steps, in the order of the body', function () {
    [$guide, $intro] = [pathPage(), pathPage()];

    $saved = savePath([
        // The first entry has fewer fields than the next ones: the order is still the one of the body
        pathTo($guide),
        ['target' => ['type' => 'link', 'url' => 'https://example.com/video'], 'title' => ' The  video ', 'minutes' => 12, 'required' => false, 'only_if' => 'Only if you use a tablet'],
        pathTo($intro, ['title' => 'Read the introduction', 'minutes' => '5', 'required' => true]),
    ], ['text' => "Why\nthis stage", 'result' => 'Ten notes']);

    expect($saved->version)->toBe(2);
    $stage = ProgramStage::query()->sole();
    expect($stage->only(['program_id', 'community_id', 'position', 'title', 'text', 'result']))->toBe(['program_id' => $this->program->id, 'community_id' => $this->community->id, 'position' => 0, 'title' => null, 'text' => "Why\nthis stage", 'result' => 'Ten notes']);
    $fields = ['community_id', 'program_stage_id', 'position', 'page_id', 'url', 'title', 'minutes', 'required', 'only_if'];
    expect(array_map(static fn (ProgramStep $step): array => array_values($step->only($fields)), storedPath()))->toBe([
        [$this->community->id, $stage->id, 0, $guide->id, null, null, null, true, null],
        [$this->community->id, $stage->id, 1, null, 'https://example.com/video', 'The video', 12, false, 'Only if you use a tablet'],
        [$this->community->id, $stage->id, 2, $intro->id, null, 'Read the introduction', 5, true, null],
    ]);
});

test('an entry with its cuid keeps its row: it moves, a missing field keeps its value and null clears it', function () {
    savePath([
        pathTo(pathPage(), ['title' => 'First', 'minutes' => 5]),
        pathTo(pathPage(), ['title' => 'Second', 'minutes' => 10, 'required' => false, 'only_if' => 'Only if you use a tablet']),
        pathTo(pathPage(), ['title' => 'Third']),
    ], ['text' => 'Why', 'result' => 'Ten notes']);
    [$first, $second, $third] = storedPath();
    $stage = ProgramStage::query()->sole();

    $added = pathPage();
    savePath([['cuid' => $second->cuid], pathTo($added), ['cuid' => $first->cuid, 'title' => null, 'minutes' => 7]], ['text' => null]);

    $now = storedPath();
    expect(array_map(static fn (ProgramStep $step): int => $step->id, [$now[0], $now[2]]))->toBe([$second->id, $first->id])
        ->and($now[0]->only(['title', 'minutes', 'required', 'only_if', 'page_id', 'position']))->toBe(['title' => 'Second', 'minutes' => 10, 'required' => false, 'only_if' => 'Only if you use a tablet', 'page_id' => $second->page_id, 'position' => 0])
        ->and($now[1]->page_id)->toBe($added->id)
        ->and($now[2]->only(['title', 'minutes', 'page_id']))->toBe(['title' => null, 'minutes' => 7, 'page_id' => $first->page_id])
        // The third one is not in the body: the row goes, and its page stays
        ->and(ProgramStep::query()->whereKey($third->id)->exists())->toBeFalse()
        ->and(Page::query()->whereKey($third->page_id)->exists())->toBeTrue()
        ->and($stage->refresh()->only(['text', 'result']))->toBe(['text' => null, 'result' => 'Ten notes']);
});

test('a new target is a new row with the words of the request only, and a new address of a link keeps the row', function () {
    $page = pathPage();
    savePath([pathTo($page, ['title' => 'Read the guide', 'minutes' => 5]), ['target' => ['type' => 'link', 'url' => 'https://example.com/a'], 'title' => 'The video', 'minutes' => 9]]);
    [$old, $link] = storedPath();

    $other = pathPage();
    savePath([['cuid' => $old->cuid, ...pathTo($other)], ['cuid' => $link->cuid, 'target' => ['type' => 'link', 'url' => 'https://example.com/b']]]);
    [$new, $sameLink] = storedPath();
    expect($new->cuid)->not->toBe($old->cuid)
        ->and($new->only(['page_id', 'title', 'minutes', 'position']))->toBe(['page_id' => $other->id, 'title' => null, 'minutes' => null, 'position' => 0])
        ->and($sameLink->only(['id', 'url', 'title', 'minutes']))->toBe(['id' => $link->id, 'url' => 'https://example.com/b', 'title' => 'The video', 'minutes' => 9]);

    // The page that the step holds already is no new target
    savePath([['cuid' => $new->cuid, ...pathTo($other, ['minutes' => 3])], ['cuid' => $link->cuid]]);
    expect(storedPath()[0]->only(['id', 'minutes']))->toBe(['id' => $new->id, 'minutes' => 3]);

    // A page in place of a link, and a link in place of a page
    savePath([['cuid' => $new->cuid, 'target' => ['type' => 'link', 'url' => 'https://example.com/c'], 'title' => 'The text'], ['cuid' => $link->cuid, ...pathTo($page)]]);
    [$a, $b] = storedPath();
    expect([$a->kind->value, $a->page_id, $a->url, $b->kind->value, $b->page_id, $b->url, $b->title])->toBe(['link', null, 'https://example.com/c', 'page', $page->id, null, null])
        ->and(array_intersect([$a->id, $b->id], [$new->id, $link->id]))->toBe([]);
});

test('null clears the minutes and the "only if" line of a step that stays', function () {
    savePath([pathTo(pathPage(), ['title' => 'Read the guide', 'minutes' => 5, 'required' => false, 'only_if' => 'Only if you use a tablet'])]);
    $step = storedPath()[0];

    savePath([['cuid' => $step->cuid, 'minutes' => null, 'only_if' => null]]);

    expect($step->refresh()->only(['title', 'minutes', 'required', 'only_if']))->toBe(['title' => 'Read the guide', 'minutes' => null, 'required' => false, 'only_if' => null]);
});

test('a save changes the stages and the steps of its own program only', function () {
    $other = ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => $this->community->id]))->create();
    $step = ProgramStep::factory()->inStage($other)->create();
    savePath([pathTo(pathPage()), pathTo(pathPage())]);

    savePath([]);
    app(SavesProgramPaths::class)->save($this->c['owner'], $this->program, ['stages' => []]);

    expect($this->program->stages()->count() + count(storedPath()))->toBe(0)
        ->and(ProgramStage::query()->pluck('id')->all())->toBe([$other->id])
        ->and(ProgramStep::query()->pluck('id')->all())->toBe([$step->id]);
});

test('two steps can exchange their pages', function () {
    [$one, $two] = [pathPage(), pathPage()];
    savePath([pathTo($one), pathTo($two)]);
    [$first, $second] = storedPath();

    savePath([['cuid' => $first->cuid, ...pathTo($two)], ['cuid' => $second->cuid, ...pathTo($one)]]);

    expect(array_map(static fn (ProgramStep $step): ?int => $step->page_id, storedPath()))->toBe([$two->id, $one->id]);
});

test('a page of a step that goes is free for another step of the same save', function () {
    $page = pathPage();
    savePath([pathTo($page, ['title' => 'Old'])]);

    savePath([pathTo($page, ['title' => 'New'])]);

    expect(array_map(static fn (ProgramStep $step): ?string => $step->title, storedPath()))->toBe(['New']);
});

test('a step that the person cannot open keeps its target, moves and goes', function () {
    $closed = pathPage($this->hidden);
    savePath([pathTo(pathPage()), pathTo($closed, ['title' => 'For the team', 'minutes' => 5])]);
    [$open, $step] = storedPath();

    savePath([['cuid' => $step->cuid, 'minutes' => 6], ['cuid' => $open->cuid]], user: $this->c['moderator']);
    expect(storedPath()[0]->only(['id', 'page_id', 'title', 'minutes']))->toBe(['id' => $step->id, 'page_id' => $closed->id, 'title' => 'For the team', 'minutes' => 6]);

    savePath([['cuid' => $open->cuid]], user: $this->c['moderator']);
    expect(array_map(static fn (ProgramStep $step): int => $step->id, storedPath()))->toBe([$open->id]);
});

test('a target that the person cannot read answers as one that does not exist, also when the step holds it', function () {
    $closed = pathPage($this->hidden);
    $foreign = Page::factory()->create();
    savePath([pathTo($closed)]);
    $held = storedPath()[0];
    $moderator = $this->c['moderator'];

    $expected = ['stages.0.steps.0.target' => [SaveProgramPath::NO_SUCH_PAGE]];
    foreach (['a cuid of nothing' => 'abcdefghijklmnopqrstuvwx', 'another community' => $foreign->cuid, 'a closed page' => $closed->cuid] as $case => $cuid) {
        expect(refusedWith(fn () => savePath([pathTo($cuid)], user: $moderator)))->toBe($expected, $case)
            ->and(refusedWith(fn () => savePath([['cuid' => $held->cuid, ...pathTo($cuid)]], user: $moderator)))->toBe($expected, $case.', on the step that holds the closed page')
            // The page is asked for before the rule of two steps with one page
            ->and(refusedWith(fn () => savePath([pathTo($cuid), ['cuid' => $held->cuid]], user: $moderator)))->toBe($expected, $case.', beside the step');
    }
    // A section heading of a closed space is a closed page too
    $section = pathPage($this->hidden, ['kind' => 'section']);
    expect(refusedWith(fn () => savePath([pathTo($section)], user: $moderator)))->toBe($expected)
        ->and(storedPath()[0]->id)->toBe($held->id)
        ->and($this->program->fresh()->version)->toBe(2);
});

test('a refused target takes the same number of queries', function () {
    $targets = ['a closed page' => pathPage($this->hidden)->cuid, 'a cuid of nothing' => 'abcdefghijklmnopqrstuvwx', 'another community' => Page::factory()->create()->cuid];

    $counts = [];
    foreach ($targets as $case => $cuid) {
        // New instances: the ones of the test keep the relations that an earlier save loaded
        $moderator = User::findOrFail($this->c['moderator']->id);
        $program = Program::findOrFail($this->program->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $errors = refusedWith(fn () => app(SavesProgramPaths::class)->save($moderator, $program, ['stages' => [['steps' => [pathTo($cuid)]]]]));
        DB::disableQueryLog();
        expect($errors)->toBe(['stages.0.steps.0.target' => [SaveProgramPath::NO_SUCH_PAGE]], $case);
        $counts[$case] = count(DB::getQueryLog());
    }

    expect(array_unique(array_values($counts)))->toHaveCount(1, (string) json_encode($counts))
        ->and($counts['a closed page'])->toBeGreaterThan(3);
});

test('a rule refuses the save with the place of the entry, and nothing is saved', function (Closure $steps, array $errors) {
    savePath([pathTo(pathPage(), ['title' => 'Read the guide']), ['target' => ['type' => 'link', 'url' => 'https://example.com'], 'title' => 'The video']], ['text' => 'Why']);
    $before = storedPath();

    expect(refusedWith(fn () => savePath($steps->call($this, ...$before), ['text' => 'Changed'])))->toBe($errors);

    expect(array_map(static fn (ProgramStep $step): array => $step->getAttributes(), storedPath()))->toBe(array_map(static fn (ProgramStep $step): array => $step->getAttributes(), $before))
        ->and($this->program->stages()->sole()->text)->toBe('Why')
        ->and($this->program->fresh()->version)->toBe(2);
})->with([
    'a section heading' => [fn ($page) => [['cuid' => $page->cuid], pathTo(pathPage(values: ['kind' => 'section']))], ['stages.0.steps.1.target' => [SaveProgramPath::SECTION_HEADING]]],
    'one page twice' => [fn ($page) => [['cuid' => $page->cuid], pathTo(Page::findOrFail($page->page_id))], ['stages.0.steps.1.target' => [SaveProgramPath::TWICE_IN_THE_PROGRAM]]],
    'one new page twice' => [function () {
        $page = pathPage();

        return [pathTo($page), pathTo($page)];
    }, ['stages.0.steps.1.target' => [SaveProgramPath::TWICE_IN_THE_PROGRAM]]],
    'a step of another program' => [fn () => [['cuid' => ProgramStep::factory()->create()->cuid]], ['stages.0.steps.0.cuid' => [SaveProgramPath::NO_SUCH_STEP]]],
    'one step twice' => [fn ($page) => [['cuid' => $page->cuid], ['cuid' => $page->cuid]], ['stages.0.steps.1.cuid' => [SaveProgramPath::ENTRY_TWICE]]],
    'a new link without a title' => [fn () => [['target' => ['type' => 'link', 'url' => 'https://example.com']]], ['stages.0.steps.0.title' => [SaveProgramPath::LINK_WITHOUT_TITLE]]],
    'a link that loses its title' => [fn ($page, $link) => [['cuid' => $link->cuid, 'title' => ' ']], ['stages.0.steps.0.title' => [SaveProgramPath::LINK_WITHOUT_TITLE]]],
    'an "only if" line on a required step' => [fn ($page) => [['cuid' => $page->cuid, 'only_if' => 'Only if you use a tablet']], ['stages.0.steps.0.only_if' => [SaveProgramPath::ONLY_IF_OF_REQUIRED_STEP]]],
    'too many steps' => [fn () => array_fill(0, Constants::MAX_STEPS_PER_PROGRAM + 1, []), ['stages' => ['A program can have at most 100 steps']]],
]);

test('a rule about a stage refuses the save', function () {
    $other = ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => $this->community->id]))->create();

    expect(refusedWith(fn () => savePath([], ['title' => 'The start'])))->toBe(['stages.0.title' => [SaveProgramPath::TITLE_OF_ONE_STAGE]])
        ->and(refusedWith(fn () => savePath([], ['cuid' => $other->cuid])))->toBe(['stages.0.cuid' => [SaveProgramPath::NO_SUCH_STAGE]])
        ->and(refusedWith(fn () => app(SavesProgramPaths::class)->save($this->c['owner'], $this->program, ['stages' => [['steps' => []], ['steps' => []]]])))->toBe(['stages' => ['A program can have at most 1 stage']])
        ->and(ProgramStage::query()->where('program_id', $this->program->id)->count())->toBe(0);
});

test('a body with another shape is refused with the place of the field', function (array $input, string $place) {
    try {
        app(SavesProgramPaths::class)->save($this->c['owner'], $this->program, $input);
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect(array_keys($errors))->toBe([$place])
        ->and($this->program->fresh()->version)->toBe(1);
})->with(function () {
    $page = ['type' => 'page', 'cuid' => 'abcdefghijklmnopqrstuvwx'];
    $link = ['type' => 'link', 'url' => 'https://example.com'];
    $step = fn (array $step): array => ['stages' => [['steps' => [$step]]]];

    return [
        'no stages' => [[], 'stages'],
        'stages with keys' => [['stages' => ['a' => ['steps' => []]]], 'stages'],
        'a stage without steps' => [['stages' => [['text' => 'Why']]], 'stages.0.steps'],
        'an unknown field of a stage' => [['stages' => [['steps' => [], 'position' => 1]]], 'stages.0'],
        'an unknown field of a step' => [$step(['target' => $page, 'position' => 1]), 'stages.0.steps.0'],
        'a step without a cuid and without a target' => [$step(['title' => 'Read']), 'stages.0.steps.0.target'],
        'a target of an unknown type' => [$step(['target' => ['type' => 'member']]), 'stages.0.steps.0.target.type'],
        'a page without a cuid' => [$step(['target' => ['type' => 'page']]), 'stages.0.steps.0.target.cuid'],
        'a page with an address' => [$step(['target' => [...$page, 'url' => 'https://example.com']]), 'stages.0.steps.0.target.url'],
        'a link with a cuid' => [$step(['target' => [...$link, 'cuid' => 'abcdefghijklmnopqrstuvwx'], 'title' => 'x']), 'stages.0.steps.0.target.cuid'],
        'another scheme' => [$step(['target' => ['type' => 'link', 'url' => 'javascript:alert(1)'], 'title' => 'x']), 'stages.0.steps.0.target.url'],
        'an address without a scheme' => [$step(['target' => ['type' => 'link', 'url' => '//example.com'], 'title' => 'x']), 'stages.0.steps.0.target.url'],
        'a long address' => [$step(['target' => ['type' => 'link', 'url' => 'https://example.com/'.str_repeat('a', 2048)], 'title' => 'x']), 'stages.0.steps.0.target.url'],
        'a long title' => [$step(['target' => $page, 'title' => str_repeat('a', 121)]), 'stages.0.steps.0.title'],
        'a long "only if" line' => [$step(['target' => $page, 'required' => false, 'only_if' => str_repeat('a', 161)]), 'stages.0.steps.0.only_if'],
        'no minute' => [$step(['target' => $page, 'minutes' => 0]), 'stages.0.steps.0.minutes'],
        'more than a day' => [$step(['target' => $page, 'minutes' => 1441]), 'stages.0.steps.0.minutes'],
        'minutes that are true' => [$step(['target' => $page, 'minutes' => true]), 'stages.0.steps.0.minutes'],
        'required as a text' => [$step(['target' => $page, 'required' => 'yes']), 'stages.0.steps.0.required'],
        'a long result' => [['stages' => [['steps' => [], 'result' => str_repeat('a', 201)]]], 'stages.0.result'],
        'a long text' => [['stages' => [['steps' => [], 'text' => str_repeat('a', 501)]]], 'stages.0.text'],
        'a version that is no number' => [['stages' => [], 'expected_version' => 'two'], 'expected_version'],
    ];
});

test('a step that becomes required loses its "only if" line', function () {
    savePath([pathTo(pathPage(), ['required' => false, 'only_if' => 'Only if you use a tablet'])]);
    $step = storedPath()[0];

    savePath([['cuid' => $step->cuid, 'required' => true]]);

    expect($step->refresh()->only(['required', 'only_if']))->toBe(['required' => true, 'only_if' => null]);
});

test('a step that lost its page stays through a save, and takes another page', function () {
    $page = pathPage();
    savePath([pathTo($page, ['title' => 'Read the guide']), pathTo(pathPage())]);
    [$gone, $other] = storedPath();
    $page->delete();

    savePath([['cuid' => $other->cuid], ['cuid' => $gone->cuid]]);
    expect($gone->refresh()->only(['page_id', 'title', 'position']))->toBe(['page_id' => null, 'title' => 'Read the guide', 'position' => 1]);

    $new = pathPage();
    savePath([['cuid' => $other->cuid], ['cuid' => $gone->cuid, ...pathTo($new)]]);
    expect(storedPath()[1]->page_id)->toBe($new->id);
});

test('of two saves of one version, the second one changes nothing', function () {
    $first = savePath([pathTo(pathPage(), ['title' => 'First'])], version: 1);
    expect($first->version)->toBe(2)
        ->and(fn () => savePath([pathTo(pathPage(), ['title' => 'Second'])], version: 1))->toThrow(ConflictException::class, ProgramInputRules::CHANGED_MEANWHILE)
        ->and(fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['title' => 'Another title', 'expected_version' => 1]))->toThrow(ConflictException::class)
        ->and(array_map(static fn (ProgramStep $step): ?string => $step->title, storedPath()))->toBe(['First'])
        ->and($this->program->fresh()->only(['title', 'version']))->toBe(['title' => $this->program->title, 'version' => 2]);

    // The version of now, and no version at all
    expect(savePath([], version: 2)->version)->toBe(3)
        ->and(savePath([pathTo(pathPage())])->version)->toBe(4);
});

test('a save that changes nothing keeps the version, and each kind of change raises it', function () {
    $page = pathPage();
    savePath([pathTo($page, ['title' => 'First', 'minutes' => 5]), pathTo(pathPage())], ['text' => 'Why'], version: 1);
    [$first, $second] = array_map(static fn (ProgramStep $step): string => $step->cuid, storedPath());
    $version = fn (): int => $this->program->fresh()->version;

    // The entries alone, and with every value that is stored already
    expect(savePath([['cuid' => $first], ['cuid' => $second]], version: 2)->version)->toBe(2)
        ->and(savePath([['cuid' => $first, ...pathTo($page, ['title' => 'First', 'minutes' => 5, 'required' => true, 'only_if' => null])], ['cuid' => $second]], ['text' => 'Why'], version: 2)->version)->toBe(2)
        ->and($version())->toBe(2);

    savePath([['cuid' => $second], ['cuid' => $first]]);
    expect($version())->toBe(3);
    savePath([['cuid' => $second], ['cuid' => $first]], ['text' => 'Why now']);
    expect($version())->toBe(4);
    savePath([['cuid' => $second], ['cuid' => $first], pathTo(pathPage())]);
    expect($version())->toBe(5);
    savePath([['cuid' => $second], ['cuid' => $first]]);
    expect($version())->toBe(6);
    savePath([]);
    app(SavesProgramPaths::class)->save($this->c['owner'], $this->program, ['stages' => []]);
    expect($version())->toBe(8);

    foreach ([[], ['title' => $this->program->title, 'outcome' => null, 'expected_version' => 8]] as $input) {
        expect(app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, $input)->version)->toBe(8);
    }
    expect(app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['outcome' => 'Ten notes'])->version)->toBe(9);
});

test('the locks come in one order: the community, the program, the pages by their id, then the steps', function () {
    [$one, $two] = [pathPage(), pathPage()];
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = strtolower($query->sql);
    });
    savePath([pathTo($two), pathTo($one)]);

    $first = static fn (string $pattern): int => array_key_first(preg_grep($pattern, $statements)) ?? -1;
    $order = [
        $first('/from "communities".* for key share$/'),
        $first('/from "programs".* for update$/'),
        $first('/from "pages".*order by "id" asc for key share$/'),
        $first('/^delete from "program_steps"/'),
        $first('/^insert into "program_steps"/'),
        $first('/^delete from "program_stages"/'),
    ];
    $sorted = $order;
    sort($sorted);
    expect($order)->not->toContain(-1)->toBe($sorted);
});

test('a published program keeps an outcome, a step and a required step', function () {
    savePath([pathTo(pathPage())]);
    app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['outcome' => 'Ten notes']);
    app(PublishesPrograms::class)->publish($this->c['owner'], $this->program);
    $step = storedPath()[0];

    expect(refusedWith(fn () => savePath([])))->toBe(['stages' => [ProgramPublication::NO_STEP]])
        ->and(refusedWith(fn () => savePath([['cuid' => $step->cuid, 'required' => false]])))->toBe(['stages' => [ProgramPublication::NO_REQUIRED_STEP]])
        ->and(refusedWith(fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['outcome' => null])))->toBe(['outcome' => [ProgramPublication::NO_OUTCOME]])
        ->and(storedPath())->toHaveCount(1)
        ->and($this->program->fresh()->only(['outcome', 'version']))->toBe(['outcome' => 'Ten notes', 'version' => 4]);

    // A lost target never stops a save: the managers repair the program
    Page::query()->whereKey($step->page_id)->sole()->delete();
    expect(savePath([['cuid' => $step->cuid, 'minutes' => 5]])->version)->toBe(5);
});

test('a publication says each thing that stops it, then dates the first one only', function () {
    $publish = fn (): Program => app(PublishesPrograms::class)->publish($this->c['owner'], $this->program);
    expect(refusedWith($publish))->toBe(['outcome' => [ProgramPublication::NO_OUTCOME], 'stages' => [ProgramPublication::NO_STEP]]);

    app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['outcome' => 'Ten notes']);
    [$one, $two] = [pathPage(), pathPage()];
    savePath([pathTo($one, ['required' => false]), pathTo($two, ['required' => false])]);
    $one->delete();
    expect(refusedWith($publish))->toBe(['stages' => [ProgramPublication::NO_REQUIRED_STEP, '1 step lost its page.']]);
    $two->delete();
    expect(refusedWith($publish))->toBe(['stages' => [ProgramPublication::NO_REQUIRED_STEP, '2 steps lost their page.']])
        ->and($this->program->fresh()->only(['state', 'published_at']))->toBe(['state' => KnowiiProgramState::Draft, 'published_at' => null]);

    savePath([pathTo(pathPage())]);
    $this->travelTo(now()->startOfSecond());
    $date = now();
    $published = $publish();
    expect($published->state)->toBe(KnowiiProgramState::Published)
        ->and($published->published_at->equalTo($date))->toBeTrue()
        // The version rises with the state, once
        ->and($published->version)->toBe(5);
    $this->travel(5)->minutes();
    expect($publish()->published_at->equalTo($date))->toBeTrue()
        ->and($this->program->fresh()->version)->toBe(5)
        ->and($this->program->fresh()->published_at->equalTo($date))->toBeTrue();
});

test('a second publication changes nothing, also when a step lost its page since the first one', function () {
    $page = pathPage();
    savePath([pathTo($page)]);
    app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, ['outcome' => 'Ten notes']);
    $first = app(PublishesPrograms::class)->publish($this->c['owner'], $this->program);
    $page->delete();
    $this->travel(5)->minutes();

    expect(app(PublishesPrograms::class)->publish($this->c['owner'], $this->program)->getAttributes())->toBe($first->fresh()->getAttributes());
});

test('a program that was published before keeps the date of the first publication', function (string $state) {
    $date = now()->startOfSecond()->subWeek();
    $this->program->update(['outcome' => 'Ten notes', 'state' => $state, 'published_at' => $date]);
    savePath([pathTo(pathPage())]);

    $published = app(PublishesPrograms::class)->publish($this->c['owner'], $this->program);

    expect($published->state)->toBe(KnowiiProgramState::Published)
        ->and($published->published_at->equalTo($date))->toBeTrue()
        ->and($this->program->fresh()->published_at->equalTo($date))->toBeTrue();
})->with(['draft', 'archived']);

test('a create locks the community before it counts the programs and reads the last place', function () {
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = strtolower($query->sql);
    });
    app(CreatesPrograms::class)->create($this->c['owner'], $this->community, ['title' => 'Notes that work']);

    $first = static fn (string $pattern): int => array_key_first(preg_grep($pattern, $statements)) ?? -1;
    $order = [$first('/from "communities".* for update$/'), $first('/^select count\(\*\).* from "programs"/'), $first('/^select max\("position"\).* from "programs"/'), $first('/^insert into "programs"/')];
    $sorted = $order;
    sort($sorted);
    expect($order)->not->toContain(-1)->toBe($sorted);
});

test('a new program is a draft at the end of the list, and its address stays', function () {
    $last = app(CreatesPrograms::class)->create($this->c['owner'], $this->community, ['title' => '  Notes that   work ', 'emoji' => '🌱', 'outcome' => 'Ten notes', 'description' => "One\r\ntwo"]);
    expect($last->only(['title', 'slug', 'emoji', 'outcome', 'description', 'state', 'position', 'version', 'published_at']))->toBe([
        'title' => 'Notes that work', 'slug' => 'notes-that-work', 'emoji' => '🌱', 'outcome' => 'Ten notes', 'description' => "One\ntwo", 'state' => KnowiiProgramState::Draft, 'position' => 1, 'version' => 1, 'published_at' => null,
    ]);

    $updated = app(UpdatesPrograms::class)->update($this->c['owner'], $last, ['title' => 'Notes that stay', 'emoji' => null]);
    expect($updated->only(['title', 'slug', 'emoji', 'outcome', 'version']))->toBe(['title' => 'Notes that stay', 'slug' => 'notes-that-work', 'emoji' => null, 'outcome' => 'Ten notes', 'version' => 2]);
});

test('the fields of a program are refused in another shape', function (array $input, string $field) {
    foreach ([fn () => app(CreatesPrograms::class)->create($this->c['owner'], $this->community, ['title' => 'Notes that work', ...$input]), fn () => app(UpdatesPrograms::class)->update($this->c['owner'], $this->program, $input)] as $write) {
        try {
            $write();
            $errors = [];
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
        }
        expect(array_keys($errors))->toBe([$field]);
    }
})->with([
    'no title' => [['title' => ' '], 'title'],
    'a title of nothing' => [['title' => null], 'title'],
    'a short title' => [['title' => 'ab'], 'title'],
    'a long title' => [['title' => str_repeat('a', 101)], 'title'],
    'a word in place of an emoji' => [['emoji' => 'abc'], 'emoji'],
    'a long outcome' => [['outcome' => str_repeat('a', 201)], 'outcome'],
    'a long description' => [['description' => str_repeat('a', 1001)], 'description'],
]);

test('a community has 50 programs at most, and a personal one has none', function () {
    Program::factory()->count(Constants::MAX_PROGRAMS_PER_COMMUNITY - 1)->create(['community_id' => $this->community->id]);
    expect(fn () => app(CreatesPrograms::class)->create($this->c['owner'], $this->community, ['title' => 'One more']))->toThrow(BusinessException::class, 'A community can have at most 50 programs');

    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => 'personal']);
    expect(fn () => app(CreatesPrograms::class)->create($this->c['owner']->fresh(), $personal, ['title' => 'One more']))->toThrow(BusinessException::class, CreateProgram::PERSONAL_COMMUNITY);
});

test('the right comes before anything else, the log too', function (string $role) {
    Log::spy();
    $user = User::findOrFail($this->c[$role]->id);
    $refusal = $role === 'member' ? AuthorizationException::class : ModelNotFoundException::class;
    expect(fn () => app(CreatesPrograms::class)->create($user, $this->community, []))->toThrow($refusal)
        ->and(fn () => app(UpdatesPrograms::class)->update($user, $this->program, ['title' => null]))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SavesProgramPaths::class)->save($user, $this->program, []))->toThrow(AuthorizationException::class)
        ->and(fn () => app(PublishesPrograms::class)->publish($user, $this->program))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeletesPrograms::class)->delete($user, $this->program))->toThrow(AuthorizationException::class);
    Log::shouldNotHaveReceived('info');
    expect(Program::query()->count())->toBe(1);
})->with(['member', 'outsider']);

test('a deleted program takes its path, and what the steps point at stays', function () {
    $page = pathPage();
    savePath([pathTo($page)]);

    app(DeletesPrograms::class)->delete($this->c['moderator'], $this->program);

    expect(Program::query()->count() + ProgramStage::query()->count() + ProgramStep::query()->count())->toBe(0)
        ->and(Page::query()->whereKey($page->id)->exists())->toBeTrue();
});
