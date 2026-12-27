<?php

use App\Actions\Programs\ProgramInputRules;
use App\Actions\Programs\ProgramPathInputRules;
use App\Actions\Programs\ProgramPublication;
use App\Actions\Programs\SaveProgramPath;
use App\ApiRoutes;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The routes of the programs (#1861, ADR 0085): who gets which answer, and the shape of each answer.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->draft = Program::factory()->create(['community_id' => $this->community->id, 'position' => 0]);
    $this->published = Program::factory()->published()->create(['community_id' => $this->community->id, 'position' => 1]);
    $this->archived = Program::factory()->archived()->create(['community_id' => $this->community->id, 'position' => 2]);
});

/**
 * The address of a route of the programs, for a program or the list
 */
function programUrl(Program|string|null $program = null, string $rest = '', ?Community $community = null): string
{
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]);

    return $program === null ? $list : $list.'/'.($program instanceof Program ? $program->cuid : $program).$rest;
}

/**
 * The request as this person makes it, with every ability. A fresh person: nothing is known of the requests before
 */
function programCall(string $role, string $method, string $url, array $body = []): TestResponse
{
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);

    return test()->json($method, $url, $body);
}

/**
 * Gives the moderators the right to manage the spaces
 */
function programModeratorsManage(): void
{
    test()->community->update(['moderator_permissions' => [...test()->community->moderatorPermissions(), 'manage_spaces' => true]]);
}

test('the list: the published programs for a member, all of them with their state for the people who write them', function () {
    $list = fn (string $role): TestResponse => programCall($role, 'GET', programUrl())->assertOk();

    foreach (['member', 'moderator'] as $role) {
        $list($role)->assertJsonPath('data.*.cuid', [$this->published->cuid])
            ->assertJsonMissingPath('data.0.state')->assertJsonMissingPath('data.0.version')->assertJsonMissingPath('data.0.stages');
    }
    programModeratorsManage();
    foreach (['owner', 'admin', 'moderator'] as $role) {
        $list($role)->assertJsonPath('data.*.cuid', [$this->draft->cuid, $this->published->cuid, $this->archived->cuid])
            ->assertJsonPath('data.*.state', ['draft', 'published', 'archived'])->assertJsonPath('data.0.version', 1)->assertJsonMissingPath('data.0.stages');
    }
});

test('the list comes in pages, by the position', function () {
    $last = Program::factory()->published()->create(['community_id' => $this->community->id, 'position' => 3]);

    programCall('member', 'GET', programUrl().'?limit=1&offset=1')->assertOk()
        ->assertJsonPath('data.*.cuid', [$last->cuid])
        ->assertJsonPath('metadata.pagination.totalCount', 2)
        ->assertJsonPath('metadata.pagination.nextOffset', null);
});

test('a program that the person does not see answers as one that does not exist, on every route', function (string $method, string $rest, array $body) {
    $foreign = Program::factory()->published()->create();
    // The same person owns the other community too
    $own = Program::factory()->published()->create(['community_id' => Community::factory()->create(['owner_id' => $this->c['owner']->id])->id]);
    programCall('owner', 'GET', programUrl($own, community: $own->community))->assertOk();
    $unknown = programCall('owner', $method, programUrl('abcdefghijklmnopqrstuvwx', $rest), $body)->assertNotFound()->getContent();

    $answers = [
        'a draft, for a member' => programCall('member', $method, programUrl($this->draft, $rest), $body),
        'a draft, for a moderator without the right' => programCall('moderator', $method, programUrl($this->draft, $rest), $body),
        'a published program, for a person who is not a member' => programCall('outsider', $method, programUrl($this->published, $rest), $body),
        'a program of another community' => programCall('owner', $method, programUrl($foreign, $rest), $body),
        'a program of another community of the person' => programCall('owner', $method, programUrl($own, $rest), $body),
    ];
    foreach ($answers as $case => $answer) {
        expect($answer->status())->toBe(404, $case)->and($answer->getContent())->toBe($unknown, $case);
    }
    expect(Program::query()->count())->toBe(5)
        ->and($own->fresh()->only(['title', 'state', 'version']))->toBe($own->only(['title', 'state', 'version']));
})->with([
    'read' => ['GET', '', []],
    'change' => ['PATCH', '', ['title' => 'Another title']],
    'save the path' => ['PUT', '/path', ['stages' => []]],
    'publish' => ['POST', '/publish', []],
    'check' => ['GET', '/check', []],
    'delete' => ['DELETE', '', []],
]);

test('a person who is not a member, and a personal community, get the same answer for the list', function () {
    $unknown = programCall('owner', 'GET', str_replace($this->community->cuid, 'abcdefghijklmnopqrstuvwx', programUrl()))->assertNotFound()->getContent();
    expect(programCall('outsider', 'GET', programUrl())->assertNotFound()->getContent())->toBe($unknown)
        ->and(programCall('outsider', 'POST', programUrl(), ['title' => 'Notes that work'])->assertNotFound()->getContent())->toBe($unknown);

    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => 'personal']);
    $program = Program::factory()->published()->create(['community_id' => $personal->id]);
    expect(programCall('owner', 'GET', programUrl(community: $personal))->assertNotFound()->getContent())->toBe($unknown)
        ->and(programCall('owner', 'GET', programUrl($program, community: $personal))->assertNotFound()->getContent())->toBe($unknown);
    programCall('owner', 'POST', programUrl(community: $personal), ['title' => 'Notes that work'])->assertUnprocessable();
});

test('a visitor signs in first', function () {
    $this->getJson(programUrl())->assertUnauthorized();
    $this->getJson(programUrl($this->published))->assertUnauthorized();
    $this->postJson(programUrl(), ['title' => 'Notes that work'])->assertUnauthorized();
});

test('a member who sees a program does not write it, and an archived one still answers', function (string $role) {
    foreach ([$this->published, $this->archived] as $program) {
        programCall($role, 'GET', programUrl($program))->assertOk()->assertJsonPath('data.stages', [])->assertJsonMissingPath('data.state');
        programCall($role, 'PATCH', programUrl($program), ['title' => 'Another title'])->assertForbidden();
        programCall($role, 'PUT', programUrl($program, '/path'), ['stages' => []])->assertForbidden();
        programCall($role, 'POST', programUrl($program, '/publish'))->assertForbidden();
        programCall($role, 'DELETE', programUrl($program))->assertForbidden();
    }
    programCall($role, 'POST', programUrl(), ['title' => 'Notes that work'])->assertForbidden();
    expect(Program::query()->count())->toBe(3);
})->with(['member', 'moderator']);

test('from the first title to the members: create, save the path, publish, read, delete', function (string $role) {
    programModeratorsManage();
    $page = Page::factory()->inSpace($this->space)->create(['title' => 'The guide']);

    $created = programCall($role, 'POST', programUrl(), ['title' => 'Notes that work'])->assertCreated();
    $cuid = $created->json('data.cuid');
    expect($created->json('data'))->toEqual([
        'cuid' => $cuid, 'title' => 'Notes that work', 'slug' => 'notes-that-work', 'emoji' => '', 'outcome' => null, 'description' => null, 'published_at' => null,
        'created_at' => $created->json('data.created_at'), 'updated_at' => $created->json('data.updated_at'), 'counts' => ['stages' => 0, 'steps' => 0, 'minutes' => null, 'closed' => 0], 'stages' => [], 'state' => 'draft', 'version' => 1,
        'start_here_for' => null, 'door' => 'members', 'access_groups' => [], 'way_in_name' => null, 'way_in_url' => null, 'can_start' => false, 'way_in' => null, 'progress' => ['started_at' => null, 'completed_at' => null, 'done' => 0, 'next_step' => null, 'new_steps' => 0],
        'next_programs' => [], 'archived' => false,
    ]);

    programCall($role, 'POST', programUrl($cuid, '/publish'))->assertUnprocessable()
        ->assertJsonPath('errors', ['outcome' => [ProgramPublication::NO_OUTCOME], 'stages' => [ProgramPublication::NO_STEP]]);
    programCall($role, 'PATCH', programUrl($cuid), ['outcome' => 'Ten notes', 'expected_version' => 1])->assertOk()->assertJsonPath('data.version', 2);
    $saved = programCall($role, 'PUT', programUrl($cuid, '/path'), ['expected_version' => 2, 'stages' => [['result' => 'Ten notes', 'steps' => [['target' => ['type' => 'page', 'cuid' => $page->cuid], 'minutes' => 10]]]]])->assertOk()
        ->assertJsonPath('data.version', 3)->assertJsonPath('data.stages.0.result', 'Ten notes')->assertJsonPath('data.stages.0.steps.0.title', 'The guide')->assertJsonPath('data.stages.0.steps.0.own_title', null);
    programCall($role, 'POST', programUrl($cuid, '/publish'))->assertOk()->assertJsonPath('data.state', 'published');

    $read = programCall('member', 'GET', programUrl($cuid))->assertOk()->json('data');
    expect($read)->not->toHaveKey('state')->not->toHaveKey('version')
        ->and($read['published_at'])->not->toBeNull()
        ->and($read['stages'][0]['steps'])->toBe([[
            'cuid' => $saved->json('data.stages.0.steps.0.cuid'), 'type' => 'page', 'title' => 'The guide', 'minutes' => 10, 'required' => true, 'only_if' => null, 'can_open' => true,
            'target' => ['type' => 'page', 'cuid' => $page->cuid, 'slug' => $page->slug, 'space' => ['cuid' => $this->space->cuid, 'slug' => $this->space->slug]], 'free_preview' => false, 'done' => false, 'is_new' => false,
        ]]);

    programCall($role, 'DELETE', programUrl($cuid))->assertNoContent();
    programCall($role, 'GET', programUrl($cuid))->assertNotFound();
})->with(['owner', 'admin', 'moderator']);

test('a path that the client read can go back as the client got it: the titles of the targets stay titles of the targets', function () {
    $page = Page::factory()->inSpace($this->space)->create(['title' => 'The guide']);
    programCall('owner', 'PUT', programUrl($this->draft, '/path'), ['stages' => [['steps' => [['target' => ['type' => 'page', 'cuid' => $page->cuid]]]]]])->assertOk();
    $read = programCall('owner', 'GET', programUrl($this->draft))->json('data.stages.0');

    $steps = array_map(static fn (array $step): array => ['cuid' => $step['cuid'], 'title' => $step['own_title'], 'minutes' => $step['minutes'], 'required' => $step['required'], 'only_if' => $step['only_if']], $read['steps']);
    programCall('owner', 'PUT', programUrl($this->draft, '/path'), ['stages' => [['cuid' => $read['cuid'], 'steps' => $steps]]])->assertOk();
    $page->update(['title' => 'The new guide']);

    programCall('owner', 'GET', programUrl($this->draft))->assertJsonPath('data.stages.0.steps.0.title', 'The new guide');
});

test('a save of an older version gets a 409 with the program of now', function () {
    $page = Page::factory()->inSpace($this->space)->create();
    $body = fn (string $title): array => ['expected_version' => 1, 'stages' => [['steps' => [['target' => ['type' => 'page', 'cuid' => $page->cuid], 'title' => $title]]]]];
    programCall('owner', 'PUT', programUrl($this->draft, '/path'), $body('First'))->assertOk();

    foreach ([['PUT', '/path', $body('Second')], ['PATCH', '', ['title' => 'Another title', 'expected_version' => 1]]] as [$method, $rest, $input]) {
        programCall('admin', $method, programUrl($this->draft, $rest), $input)->assertConflict()
            ->assertJsonPath('message', ProgramInputRules::CHANGED_MEANWHILE)
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.title', $this->draft->title)->assertJsonPath('data.stages.0.steps.0.title', 'First');
    }
});

test('a publication names the version that the person read: another one is not published', function () {
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->draft)->create())->toPage(Page::factory()->inSpace($this->space)->create())->create();
    $this->draft->update(['outcome' => 'Ten notes', 'version' => 4]);
    $publish = fn (array $body): TestResponse => programCall('owner', 'POST', programUrl($this->draft, '/publish'), $body);

    $publish(['expected_version' => 3])->assertConflict()->assertJsonPath('message', ProgramInputRules::CHANGED_MEANWHILE)
        ->assertJsonPath('data.version', 4)->assertJsonPath('data.state', 'draft');
    $publish(['expected_version' => 'four'])->assertBadRequest()->assertJsonStructure(['errors' => ['expected_version']]);
    expect($this->draft->fresh()->isDraft())->toBeTrue();
    $publish(['expected_version' => 4])->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.version', 5);
});

test('a target that the caller cannot read, one of another community and one that does not exist get one answer', function () {
    programModeratorsManage();
    $hidden = Space::factory()->inGroup($this->group)->create(['type' => 'course', 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    $lesson = Page::factory()->inSpace($hidden)->create();
    $save = fn (string $role, string $cuid): TestResponse => programCall($role, 'PUT', programUrl($this->draft, '/path'), ['stages' => [['steps' => [['target' => ['type' => 'page', 'cuid' => $cuid]]]]]]);

    $unknown = $save('moderator', 'abcdefghijklmnopqrstuvwx')->assertUnprocessable()->assertJsonPath('errors', ['stages.0.steps.0.target' => [SaveProgramPath::NO_SUCH_TARGET]])->getContent();
    expect($save('moderator', $lesson->cuid)->assertUnprocessable()->getContent())->toBe($unknown)
        ->and($save('moderator', Page::factory()->create()->cuid)->assertUnprocessable()->getContent())->toBe($unknown);
    $save('owner', $lesson->cuid)->assertOk()->assertJsonPath('data.stages.0.steps.0.type', 'lesson');
    expect($save('moderator', $lesson->cuid)->assertUnprocessable()->getContent())->toBe($unknown);
});

test('a refusal of the shape names the field, with a 400', function () {
    programCall('owner', 'POST', programUrl(), ['title' => 'ab'])->assertStatus(400)->assertJsonStructure(['errors' => ['title']]);
    programCall('owner', 'PUT', programUrl($this->draft, '/path'), ['stages' => [['steps' => [['target' => ['type' => 'link', 'url' => 'javascript:alert(1)'], 'title' => 'x']]]]])->assertStatus(400)
        ->assertJsonPath('errors', ['stages.0.steps.0.target.url' => [__('validation.url', ['attribute' => 'address'])]]);
});

test('a target without a type is refused, for a step to a page and for a link', function (string $kind, array $words, ?array $target) {
    $stage = ProgramStage::factory()->ofProgram($this->draft)->create();
    $step = $kind === 'page'
        ? ProgramStep::factory()->inStage($stage)->toPage(Page::factory()->inSpace($this->space)->create())->create()
        : ProgramStep::factory()->inStage($stage)->create();

    $before = $step->fresh()->getAttributes();
    $place = 'stages.0.steps.0.target';
    $answer = programCall('owner', 'PUT', programUrl($this->draft, '/path'), ['stages' => [['cuid' => $stage->cuid, 'steps' => [['cuid' => $step->cuid, 'target' => $target, ...$words]]]]])->assertStatus(400);

    expect($answer->json('errors'))->toBe([$place => [ProgramPathInputRules::FIELDS_OF_A_TARGET]])
        ->and($step->fresh()->getAttributes())->toBe($before)
        ->and($this->draft->fresh()->version)->toBe(1);
})->with(['page', 'link'])->with(['with a title' => [['title' => 'Words']], 'without a title' => [[]]])->with(['an empty target' => [[]], 'null' => [null]]);

test('an entry with a field that is not known gets the list of the fields', function (array $stage, string $place, string $words) {
    $errors = programCall('owner', 'PUT', programUrl($this->draft, '/path'), ['stages' => [$stage]])->assertStatus(400)->json('errors');

    expect(array_keys($errors))->toBe([$place])
        ->and($errors[$place])->toBe([$words]);
})->with([
    'a stage' => [['steps' => [], 'position' => 1], 'stages.0', 'A stage takes these fields only: cuid, title, text, result, steps'],
    'a step' => [['steps' => [['cuid' => 'abcdefghijklmnopqrstuvwx', 'type' => 'page']]], 'stages.0.steps.0', 'A step takes these fields only: cuid, target, title, minutes, required, only_if'],
    'a target' => [['steps' => [['target' => ['type' => 'page', 'cuid' => 'abcdefghijklmnopqrstuvwx', 'slug' => 'the-guide']]]], 'stages.0.steps.0.target', ProgramPathInputRules::FIELDS_OF_A_TARGET],
]);

test('a program gives no access: a page answers the same before, with and after a program that holds it', function (string $role) {
    $hidden = Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Groups]);
    $page = Page::factory()->inSpace($hidden)->create();
    $url = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_PAGE, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_SPACE => $hidden->cuid, 'page' => $page->cuid]);
    $before = programCall($role, 'GET', $url);
    expect($before->status())->toBe($role === 'outsider' ? 404 : 403);

    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->published)->create())->toPage($page)->create();

    foreach ([$url, $url.'?program='.$this->published->cuid] as $address) {
        $with = programCall($role, 'GET', $address);
        expect($with->status())->toBe($before->status())->and($with->getContent())->toBe($before->getContent());
    }
})->with(['member', 'moderator', 'outsider']);

test('a read of a program takes the same number of queries for 3 steps and for 60', function (string $role) {
    $stage = ProgramStage::factory()->ofProgram($this->published)->create();
    $queries = [];
    foreach ([3, 60] as $total) {
        for ($i = ProgramStep::query()->count(); $i < $total; $i++) {
            // Each page in a space of its own: open for the members, closed, or closed and shown locked
            $space = Space::factory()->inGroup($this->group)->create(['type' => $i % 2 ? 'pages' : 'course', 'visibility' => $i % 3 === 0 ? 'members' : 'groups', 'show_locked' => $i % 3 === 1]);
            ProgramStep::factory()->inStage($stage)->toPage(Page::factory()->inSpace($space)->create())->create(['position' => $i]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        programCall($role, 'GET', programUrl($this->published))->assertOk()->assertJsonCount($total, 'data.stages.0.steps');
        $queries[] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect($queries[1])->toBe($queries[0])
        ->and($queries[0])->toBeLessThanOrEqual(18);
})->with(['owner', 'moderator', 'member']);

test('the list takes the same number of queries for each number of programs', function (string $role) {
    $queries = [];
    foreach ([1, 20] as $more) {
        Program::factory()->count($more)->published()->create(['community_id' => $this->community->id]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        programCall($role, 'GET', programUrl())->assertOk();
        $queries[] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect($queries[1])->toBe($queries[0]);
})->with(['owner', 'member']);
