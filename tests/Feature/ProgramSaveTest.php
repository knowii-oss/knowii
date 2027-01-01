<?php

use App\Actions\Programs\ProgramInputRules;
use App\Actions\Programs\ProgramPublication;
use App\ApiRoutes;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Programs\ProgramsChanged;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/*
 * The save of the editor (#1863, ADR 0085): the words and the path of a program in one request, and the way back to draft.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->pages = Page::factory()->inSpace($this->space)->count(3)->create();
    $this->program = Program::factory()->create(['community_id' => $this->community->id, 'title' => 'Notes that work', 'outcome' => 'Ten notes']);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->first = ProgramStep::factory()->inStage($this->stage)->toPage($this->pages[0])->create(['position' => 0, 'title' => null]);
    $this->second = ProgramStep::factory()->inStage($this->stage)->toPage($this->pages[1])->create(['position' => 1, 'title' => null]);
});

/**
 * @param  array<string, mixed>  $body
 */
function editorSave(array $body, ?Program $program = null, string $role = 'owner', string $method = 'PATCH'): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::findOrFail(test()->c[$role]->id), 'sanctum');
    $parameters = [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid];

    return test()->json($method, $method === 'POST'
        ? ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, $parameters)
        : ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [...$parameters, ApiRoutes::PARAM_PROGRAM => ($program ?? test()->program)->cuid]), $body);
}

/**
 * The only stage with these steps
 *
 * @param  list<array<string, mixed>>  $steps
 * @return list<array<string, mixed>>
 */
function editorStages(array $steps): array
{
    return [['cuid' => test()->stage->cuid, 'steps' => $steps]];
}

/**
 * Everything of the program that a save can change
 *
 * @return array<string, mixed>
 */
function storedProgram(): array
{
    $program = test()->program->refresh();

    return [...$program->only(['title', 'emoji', 'outcome', 'description', 'version']), 'state' => $program->state,
        'steps' => ProgramStep::query()->where('program_id', $program->id)->orderBy('position')->get()->map(fn (ProgramStep $step): array => $step->only(['cuid', 'page_id', 'title', 'minutes', 'required', 'only_if']))->all()];
}

test('the words and the path are saved in one request, and the version rises once', function () {
    $body = [
        'title' => 'Notes that stay', 'outcome' => 'Twenty notes', 'expected_version' => $this->program->version,
        'stages' => editorStages([['cuid' => $this->second->cuid, 'minutes' => 7], ['cuid' => $this->first->cuid], ['target' => ['type' => 'page', 'cuid' => $this->pages[2]->cuid]]]),
    ];

    editorSave($body)->assertOk()->assertJsonPath('data.version', $this->program->version + 1)->assertJsonPath('data.title', 'Notes that stay')->assertJsonPath('data.stages.0.steps.0.minutes', 7);
    expect(array_column(storedProgram()['steps'], 'page_id'))->toBe([$this->pages[1]->id, $this->pages[0]->id, $this->pages[2]->id])
        ->and(array_slice(array_column(storedProgram()['steps'], 'cuid'), 0, 2))->toBe([$this->second->cuid, $this->first->cuid]);
});

test('a refused step keeps the words out, and a refused word keeps the path out', function (array $body, int $status, string $place) {
    $before = storedProgram();

    $body = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $body);
    editorSave($body)->assertStatus($status)->assertJsonStructure(['errors' => [$place]]);
    expect(storedProgram())->toBe($before);
})->with([
    'an unknown page' => [['title' => 'Another title', 'stages' => fn () => editorStages([['target' => ['type' => 'page', 'cuid' => 'tz4a98xxat96iws9zmbrgj3a']]])], 422, 'stages.0.steps.0.target'],
    'a link without a title' => [['title' => 'Another title', 'stages' => fn () => editorStages([['target' => ['type' => 'link', 'url' => 'https://example.com']]])], 422, 'stages.0.steps.0.title'],
    'an address that is not of the web (rule 8)' => [['title' => 'Another title', 'stages' => fn () => editorStages([['title' => 'A link', 'target' => ['type' => 'link', 'url' => 'javascript:alert(1)']]])], 400, 'stages.0.steps.0.target.url'],
    'a short title' => [['title' => 'No', 'stages' => fn () => editorStages([])], 400, 'title'],
    'a path that is no list' => [['title' => 'Another title', 'stages' => 'x'], 400, 'stages'],
    'a path of nothing' => [['title' => 'Another title', 'stages' => null], 400, 'stages'],
]);

test('a published program keeps its outcome and a required step, whatever comes in one save', function (array $body, array $errors) {
    $this->program->update(['state' => KnowiiProgramState::Published, 'published_at' => now()]);
    $before = storedProgram();

    $body = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $body);
    editorSave($body)->assertUnprocessable()->assertJsonPath('errors', $errors);
    expect(storedProgram())->toBe($before);
})->with([
    'no outcome and no step' => [['outcome' => null, 'stages' => fn () => editorStages([])], ['outcome' => [ProgramPublication::NO_OUTCOME], 'stages' => [ProgramPublication::NO_STEP]]],
    'only an optional step' => [['stages' => fn () => editorStages([['cuid' => test()->first->cuid, 'required' => false]])], ['stages' => [ProgramPublication::NO_REQUIRED_STEP]]],
]);

test('of two saves of one version, one is saved and the other one gets the program of now (rule 12)', function () {
    $version = $this->program->version;
    editorSave(['title' => 'The first save', 'expected_version' => $version, 'stages' => editorStages([['cuid' => $this->first->cuid]])], role: 'admin')->assertOk();
    $before = storedProgram();

    editorSave(['title' => 'The second save', 'expected_version' => $version, 'stages' => editorStages([['cuid' => $this->second->cuid]])])
        ->assertConflict()
        ->assertJsonPath('message', ProgramInputRules::CHANGED_MEANWHILE)
        ->assertJsonPath('data.title', 'The first save')
        ->assertJsonPath('data.version', $version + 1)
        ->assertJsonCount(1, 'data.stages.0.steps');
    expect(storedProgram())->toBe($before);
});

test('the program of a conflict is the one that this person sees: a step that they cannot open stays closed (rule 2)', function () {
    $hidden = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'name' => 'QUOKKA space', 'visibility' => KnowiiSpaceVisibility::Groups]);
    $page = Page::factory()->inSpace($hidden)->create(['title' => 'QUOKKA page']);
    editorSave(['stages' => editorStages([['target' => ['type' => 'page', 'cuid' => $page->cuid]]])])->assertOk();

    $answer = editorSave(['title' => 'Mine', 'expected_version' => $this->program->version], role: 'moderator')->assertConflict();
    expect($answer->getContent())->not->toContain('QUOKKA')->not->toContain($page->cuid)->not->toContain($hidden->cuid)
        ->and($answer->json('data.stages.0.steps.0'))->toMatchArray(['title' => null, 'own_title' => null, 'can_open' => false, 'gone' => false])->not->toHaveKey('target');
});

test('a save that changes nothing keeps the version', function () {
    $steps = [['cuid' => $this->first->cuid], ['cuid' => $this->second->cuid]];

    editorSave(['title' => 'Notes that work', 'stages' => editorStages($steps)])->assertOk()->assertJsonPath('data.version', $this->program->version);
    editorSave(['stages' => editorStages(array_reverse($steps))])->assertOk()->assertJsonPath('data.version', $this->program->version + 1);
});

test('a new program comes with its path, and a refused path makes no program', function () {
    $steps = [['target' => ['type' => 'page', 'cuid' => $this->pages[0]->cuid], 'minutes' => 5], ['title' => 'The video', 'target' => ['type' => 'link', 'url' => 'https://example.com']]];

    editorSave(['title' => 'A first program', 'stages' => [['steps' => $steps]]], method: 'POST')->assertCreated()
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.state', 'draft')->assertJsonCount(2, 'data.stages.0.steps')->assertJsonPath('data.stages.0.steps.1.title', 'The video');

    $programs = Program::query()->count();
    editorSave(['title' => 'A second program', 'stages' => [['steps' => [['target' => ['type' => 'page', 'cuid' => 'tz4a98xxat96iws9zmbrgj3a']]]]]], method: 'POST')->assertUnprocessable();
    expect(Program::query()->count())->toBe($programs);
});

test('a published program goes back to draft: the members no longer see it, and they hear it', function (string $role) {
    Event::fake([ProgramsChanged::class]);
    $published = now()->subDay()->startOfSecond();
    $this->program->update(['state' => KnowiiProgramState::Published, 'published_at' => $published]);
    $url = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $this->program->cuid]);
    $as = function (string $who): static {
        app('auth')->forgetGuards();

        return $this->actingAs(User::findOrFail($this->c[$who]->id), 'sanctum');
    };

    $as('member')->getJson($url)->assertOk();
    // The second one changes nothing and tells nobody
    foreach (range(1, 2) as $ignored) {
        $as($role)->postJson($url.'/unpublish')->assertOk()->assertJsonPath('data.state', 'draft')->assertJsonPath('data.version', $this->program->version + 1);
    }
    $as('member')->getJson($url)->assertNotFound();

    Event::assertDispatchedTimes(ProgramsChanged::class, 1);
    expect($this->program->refresh()->published_at?->equalTo($published))->toBeTrue();
})->with(['owner', 'admin', 'moderator']);

test('a save from the draft is refused after a publication, and a save from the published program after the way back to draft', function () {
    foreach (['publish' => 'published', 'unpublish' => 'draft'] as $action => $state) {
        $read = $this->program->refresh()->version;
        app('auth')->forgetGuards();
        $this->actingAs(User::findOrFail($this->c['admin']->id), 'sanctum')
            ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $this->program->cuid]).'/'.$action)
            ->assertOk()->assertJsonPath('data.version', $read + 1);

        editorSave(['title' => 'Half a title', 'expected_version' => $read])->assertConflict()->assertJsonPath('data.state', $state)->assertJsonPath('data.title', 'Notes that work');
        expect($this->program->refresh()->title)->toBe('Notes that work');
    }
});

test('a save of the words and the path runs again after a deadlock', function () {
    withoutTestTransaction(function () {
        $community = communityWithMembers()['community'];
        $owner = User::findOrFail($community->owner_id);
        $program = Program::factory()->create(['community_id' => $community->id, 'title' => 'Notes that work']);
        $ended = deadlockOnce('update "programs"');

        $saved = app(UpdatesPrograms::class)->update($owner, $program, ['title' => 'Notes that stay', 'stages' => [['steps' => [['title' => 'A link', 'target' => ['type' => 'link', 'url' => 'https://example.com']]]]]]);

        expect(count($ended))->toBe(1)
            ->and($saved->version)->toBe($program->version + 1)
            ->and($program->refresh()->title)->toBe('Notes that stay')
            ->and(ProgramStep::query()->where('program_id', $program->id)->count())->toBe(1);
    });
});

test('only the people who write the programs take one back, and an archived one stays', function () {
    $this->program->update(['state' => KnowiiProgramState::Published, 'published_at' => now()]);
    expect(fn () => app(UnpublishesPrograms::class)->unpublish($this->c['member'], $this->program))->toThrow(AuthorizationException::class)
        ->and($this->program->refresh()->state)->toBe(KnowiiProgramState::Published);

    $archived = Program::factory()->archived()->create(['community_id' => $this->community->id]);
    expect(app(UnpublishesPrograms::class)->unpublish($this->c['owner'], $archived)->state)->toBe(KnowiiProgramState::Archived);
});

test('the locks of a save of the words and the path come in one order: the community, the program, the pages', function () {
    DB::enableQueryLog();
    editorSave(['title' => 'Another title', 'stages' => editorStages([['target' => ['type' => 'page', 'cuid' => $this->pages[2]->cuid]]])])->assertOk();
    $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => preg_match('/for (share|key share|update)/i', $query) === 1));
    DB::disableQueryLog();

    expect(array_map(fn (string $query): string => (string) preg_replace('/.*? from "(\w+)".*/s', '$1', $query), $locks))->toBe(['communities', 'programs', 'pages']);
});
