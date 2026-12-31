<?php

use App\Constants;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\ModerationCases;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The pages of the programs (#1862, ADR 0085): the catalog and the page of one program. Each person gets the answer of its row
 * in the table of the design (section 5.3).
 */

const PROGRAM_PAGE_SECRET = 'QUOKKA';

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Notes that work', 'position' => 1]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->draft = Program::factory()->create(['community_id' => $this->community->id, 'title' => 'Still a draft', 'position' => 0]);
});

function programPagesModeratorsManage(): void
{
    test()->community->update(['moderator_permissions' => [...test()->community->moderatorPermissions(), 'manage_spaces' => true]]);
}

function programCatalogUrl(?Community $community = null): string
{
    return route('programs.index', ['communitySlug' => ($community ?? test()->community)->slug]);
}

function programPageUrl(Program|string|null $program = null, ?Community $community = null): string
{
    $program ??= test()->program;

    return route('programs.show', ['communitySlug' => ($community ?? test()->community)->slug, 'programSlug' => is_string($program) ? $program : $program->slug]);
}

/**
 * A visit of the page by this person. With `only`, the reload of these props, as the open page asks for it
 *
 * @param  list<string>  $only
 */
function programVisit(string $role, string $url, array $only = []): TestResponse
{
    app('auth')->forgetGuards();
    if ($role !== 'visitor') {
        test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web');
    }

    return test()->get($url, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        ...($only === [] ? [] : [
            'X-Inertia-Partial-Component' => match (true) {
                $url === programCatalogUrl() => 'Programs/Index',
                str_ends_with($url, '/edit') => 'Programs/Edit',
                default => 'Programs/Show',
            },
            'X-Inertia-Partial-Data' => implode(',', $only),
        ]),
    ]);
}

/**
 * A step of the program to a page of a new space
 *
 * @param  array<string, mixed>  $space
 * @param  array<string, mixed>  $step
 */
function programPageStep(array $space = [], array $step = []): ProgramStep
{
    $made = Space::factory()->inGroup(test()->group)->create(['type' => KnowiiSpaceType::Pages, 'visibility' => KnowiiSpaceVisibility::Members, ...$space]);

    return ProgramStep::factory()->inStage(test()->stage)->toPage(Page::factory()->inSpace($made)->create(['title' => 'The guide '.PROGRAM_PAGE_SECRET]))
        ->create(['position' => ProgramStep::query()->count(), ...$step]);
}

function programPageQueries(Closure $visit): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $visit();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

/**
 * The keys of the community, with the large fields, for this person: a request of its own, whatever ran before
 *
 * @return array<string, mixed>
 */
function programPagesCommunityFor(User $reader, Community $community): array
{
    $request = Request::create('/');
    $request->setUserResolver(static fn (): User => $reader);

    return $community->toResource()->withLargeFields()->resolve($request);
}

test('the catalog gives a member the published programs, without their steps', function (string $role) {
    programPageStep(step: ['minutes' => 10]);
    Program::factory()->archived()->create(['community_id' => $this->community->id]);
    Program::factory()->published()->create();

    $page = programVisit($role, programCatalogUrl())->assertOk()->assertJsonPath('component', 'Programs/Index')->json('props');

    expect(array_column($page['programs'], 'cuid'))->toBe([$this->program->cuid])
        ->and($page['canManage'])->toBeFalse()
        ->and($page['community']['shows_programs'])->toBeTrue()
        ->and($page['programs'][0]['counts'])->toBe(['stages' => 1, 'steps' => 1, 'minutes' => 10])
        ->and($page['programs'][0])->not->toHaveKeys(['stages'])
        ->and($page['programs'][0])->not->toHaveKeys(['state'])
        ->and(json_encode($page['programs']))->not->toContain(PROGRAM_PAGE_SECRET);
})->with(['member', 'moderator']);

test('the catalog tells the reader which programs they started and completed, and nothing of another person (#1864)', function () {
    $this->freezeTime();
    $program = Program::query()->where('community_id', $this->community->id)->where('state', KnowiiProgramState::Published)->firstOrFail();
    ProgramEnrolment::query()->create(['user_id' => $this->c['member']->id, 'community_id' => $this->community->id, 'program_id' => $program->id, 'started_at' => now(), 'last_activity_at' => now(), 'completed_at' => now()]);
    $progress = fn (string $role): array => collect(programVisit($role, programCatalogUrl())->assertOk()->json('props.programs'))->firstWhere('cuid', $program->cuid)['progress'];

    $date = $program->fresh()->enrolments()->sole()->started_at->toJSON();
    expect($progress('member'))->toBe(['started_at' => $date, 'completed_at' => $date])
        ->and($progress('admin'))->toBe(['started_at' => null, 'completed_at' => null]);
});

test('the catalog gives the drafts and the archived programs too, with their state, to the people who write the programs', function (string $role) {
    programPagesModeratorsManage();
    $archived = Program::factory()->archived()->create(['community_id' => $this->community->id, 'position' => 2]);

    $page = programVisit($role, programCatalogUrl())->assertOk()->json('props');

    expect(array_column($page['programs'], 'state', 'cuid'))->toBe([$this->draft->cuid => 'draft', $this->program->cuid => 'published', $archived->cuid => 'archived'])
        ->and($page['canManage'])->toBeTrue();
})->with(['owner', 'admin', 'moderator']);

test('a person who is not a member gets the answer of the member directory, for the catalog, for a program and for the editor', function () {
    $new = route('programs.create', ['communitySlug' => $this->community->slug]);
    foreach ([programCatalogUrl(), programPageUrl(), programPageUrl($this->draft), programPageUrl('no-such-program'), $new, programEditorUrl(), programEditorUrl('no-such-program')] as $url) {
        $directory = route('members.index', ['communitySlug' => $this->community->slug]);
        $answers = array_map(static fn (string $address): array => programVisit('outsider', $address)->assertForbidden()->json(), [$url, $directory]);
        // The address itself is in the props of every page
        unset($answers[0]['props']['ziggy']['location'], $answers[1]['props']['ziggy']['location']);
        expect($answers[0]['component'])->toBe('Communities/NoAccess')
            ->and($answers[0]['props'])->toEqual($answers[1]['props'])
            ->and(json_encode($answers[0]['props']))->not->toContain('Notes that work');
        app('auth')->forgetGuards();
        $this->get($url)->assertRedirect(route('login'));
    }
});

test('a draft, an address of nothing and a program of another community give a member the same missing page', function (string $role, string $page) {
    // The page of an error, as a person sees it
    configuredInstance();
    app()->detectEnvironment(fn () => 'production');
    $other = Program::factory()->published()->create(['title' => 'A program of others']);
    $answers = [];
    foreach ([$this->draft, 'no-such-program', $other->slug] as $program) {
        $props = programVisit($role, programPageUrl($program).$page)->assertNotFound()->assertJsonPath('component', 'Error')->json('props');
        unset($props['ziggy']['location']);
        $answers[] = $props;
    }

    expect($answers[0])->toEqual($answers[1])->and($answers[2])->toEqual($answers[1]);
})->with(['member', 'moderator'])->with(['the page' => '', 'the editor' => '/edit']);

test('each address that a member cannot use takes the same number of queries', function (string $role, string $page) {
    $other = Program::factory()->published()->create(['title' => 'A program of others']);
    programVisit($role, programPageUrl('no-such-program').$page);
    $queries = [];
    foreach (['draft' => $this->draft, 'unknown' => 'no-such-program', 'elsewhere' => $other->slug] as $what => $program) {
        $queries[$what] = programPageQueries(fn () => programVisit($role, programPageUrl($program).$page)->assertNotFound());
    }

    expect($queries['draft'])->toBe($queries['unknown'])->and($queries['elsewhere'])->toBe($queries['unknown']);
})->with(['member', 'moderator'])->with(['the page' => '', 'the editor' => '/edit']);

test('two communities can use one address for a program: each page shows its own', function () {
    $other = Community::factory()->create();
    $other->users()->attach($this->c['member'], ['role' => 'member']);
    $twin = Program::factory()->published()->create(['community_id' => $other->id, 'title' => 'Notes that work']);

    expect($twin->slug)->toBe($this->program->slug);
    programVisit('member', programPageUrl())->assertJsonPath('props.program.cuid', $this->program->cuid);
    programVisit('member', programPageUrl($twin, $other))->assertJsonPath('props.program.cuid', $twin->cuid);
});

test('a personal community has no page of programs, for its owner too', function () {
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Personal);
    $personal = $this->c['community'];

    programVisit('owner', programCatalogUrl($personal))->assertNotFound();
    programVisit('owner', programPageUrl('notes-that-work', $personal))->assertNotFound();
    programVisit('owner', route('communities.show', ['communitySlug' => $personal->slug]))->assertOk()->assertJsonPath('props.community.shows_programs', false);
});

test('the page gives an open step its address, and nothing of the target of a closed one', function (string $role) {
    $open = programPageStep(['name' => 'Open space'], ['title' => 'Read the guide', 'minutes' => 10]);
    $hidden = programPageStep(['visibility' => KnowiiSpaceVisibility::Groups, 'name' => 'Space '.PROGRAM_PAGE_SECRET]);
    $locked = programPageStep(['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true, 'name' => 'Advanced course', 'description' => 'About '.PROGRAM_PAGE_SECRET]);

    $props = programVisit($role, programPageUrl())->assertOk()->assertJsonPath('component', 'Programs/Show')->json('props');
    $steps = $props['program']['stages'][0]['steps'];

    expect(array_column($steps, 'can_open', 'cuid'))->toBe([$open->cuid => true, $hidden->cuid => false, $locked->cuid => false])
        ->and($steps[0]['target']['space']['slug'])->toBe($open->page->space->slug)
        ->and(array_keys($steps[1]))->toBe(['cuid', 'type', 'title', 'minutes', 'required', 'only_if', 'can_open', 'done', 'is_new'])
        ->and($steps[1]['title'])->toBeNull()
        ->and($steps[2]['locked_space']['slug'])->toBe($locked->page->space->slug)
        ->and($steps[2])->not->toHaveKeys(['target'])
        ->and($props['program']['counts'])->toBe(['stages' => 1, 'steps' => 3, 'minutes' => null, 'closed' => 2])
        // The whole answer, the navigation too
        ->and(json_encode($props))->not->toContain(PROGRAM_PAGE_SECRET);
})->with(['member', 'moderator']);

test('a step that lost its target is on the page of the managers only', function () {
    programPageStep();
    programPageStep(step: ['title' => 'An older guide'])->page->delete();

    $member = programVisit('member', programPageUrl())->json('props.program');
    $owner = programVisit('owner', programPageUrl())->json('props.program');

    expect($member['stages'][0]['steps'])->toHaveCount(1)
        ->and(array_column($owner['stages'][0]['steps'], 'gone'))->toBe([false, true])
        ->and($owner['state'])->toBe('published')
        ->and($member)->not->toHaveKeys(['state'])
        ->and($owner['counts'])->toBe($member['counts']);
});

test('an archived program opens for every member, with its state for the people who write it', function (string $role, ?string $state) {
    $archived = Program::factory()->archived()->create(['community_id' => $this->community->id]);

    expect(programVisit($role, programPageUrl($archived))->assertOk()->json('props.program.state'))->toBe($state);
})->with([['member', null], ['moderator', null], ['admin', 'archived'], ['owner', 'archived']]);

test('the people who write the programs open a draft', function (string $role) {
    programPagesModeratorsManage();

    programVisit($role, programPageUrl($this->draft))->assertOk()->assertJsonPath('props.program.state', 'draft')->assertJsonPath('props.program.stages', []);
})->with(['owner', 'admin', 'moderator']);

test('the navigation has the entry when the member can see a program, and always for the people who write them', function () {
    $shows = fn (string $role): mixed => programVisit($role, route('communities.show', ['communitySlug' => $this->community->slug]))->json('props.community.shows_programs');

    expect($shows('member'))->toBeTrue()->and($shows('moderator'))->toBeTrue()->and($shows('owner'))->toBeTrue();

    $this->program->delete();
    Program::factory()->published()->create();
    expect($shows('member'))->toBeFalse()->and($shows('moderator'))->toBeFalse()->and($shows('admin'))->toBeTrue();
    programPagesModeratorsManage();
    expect($shows('moderator'))->toBeTrue();

    // The public shape of the community says nothing of its programs
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Public]);
    Space::factory()->inGroup($this->group)->create(['visibility' => KnowiiSpaceVisibility::Public, 'type' => KnowiiSpaceType::Discussion]);
    $public = programVisit('outsider', route('communities.show', ['communitySlug' => $this->community->slug]))->json('props.community');
    expect($public['is_member'])->toBeFalse()->and(array_key_exists('shows_programs', $public))->toBeFalse();
});

test('a reload of the open page reads only what it asks for', function () {
    programPageStep();

    expect(array_keys(programVisit('member', programPageUrl(), ['program'])->assertOk()->json('props')))->toContain('program')->not->toContain('community')
        ->and(array_keys(programVisit('member', programCatalogUrl(), ['programs'])->assertOk()->json('props')))->toContain('programs')->not->toContain('spaceGroups');
});

test('the empty catalog and the new editor name a course that the person can make a program from, for the people who write the programs only', function () {
    programPagesModeratorsManage();
    $course = fn (string $role, ?string $url = null): ?array => programVisit($role, $url ?? programCatalogUrl())->assertOk()->json('props.course');
    $new = route('programs.create', ['communitySlug' => $this->community->slug]);
    $make = function (string $name, int $lessons, array $space = []): Space {
        $made = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members, 'name' => $name, ...$space]);
        Page::factory()->inSpace($made)->count($lessons)->create();

        return $made;
    };
    // A course without a lesson, one that does not fit, a space of guides and a course that the moderator does not read
    $empty = $make('A course to come', 0);
    Page::factory()->inSpace($empty)->create(['kind' => KnowiiPageKind::Section]);
    $make('Too long', Constants::MAX_STEPS_PER_PROGRAM + 1);
    $make('Guides', 1, ['type' => KnowiiSpaceType::Pages]);
    expect($course('moderator', $new))->toBeNull();
    $make('A closed course '.PROGRAM_PAGE_SECRET, 1, ['visibility' => KnowiiSpaceVisibility::Groups]);
    expect($course('moderator', $new))->toBeNull();

    $guitar = $make('Guitar basics', 1);
    expect($course('moderator', $new))->toBe(['count' => 1, 'name' => 'Guitar basics', 'slug' => $guitar->slug])
        // A program is there: the catalog does not need it
        ->and($course('moderator'))->toBeNull();
    Program::query()->where('id', '!=', $this->draft->id)->delete();
    // A member does not know about the draft, and does not make a program
    expect($course('member'))->toBeNull();
    $this->draft->delete();
    $drums = $make('Drums', 1);
    expect($course('member'))->toBeNull()
        ->and($course('moderator'))->toBe(['count' => 2, 'name' => 'Drums', 'slug' => $drums->slug]);
});

test('the queries of the page do not grow with the steps', function (string $role) {
    $totals = [];
    // The first visit of the day writes its date
    programVisit($role, programPageUrl());
    foreach ([3, 60] as $steps) {
        while (ProgramStep::query()->count() < $steps) {
            programPageStep();
            programPageStep(['visibility' => KnowiiSpaceVisibility::Groups]);
            programPageStep(['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
        }
        $totals[] = programPageQueries(fn () => programVisit($role, programPageUrl(), ['program'])->assertOk());
    }

    // With the account, the community of the address and the program itself
    expect($totals[1])->toBe($totals[0])->and($totals[0])->toBeLessThanOrEqual(18);
})->with(['owner', 'member']);

test('free steps cost no query more than closed ones (#1881, ADR 0086)', function (string $role) {
    foreach (range(1, 10) as $ignored) {
        programPageStep(['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => $ignored % 2 === 0]);
    }
    programVisit($role, programPageUrl());
    $visit = fn (): int => programPageQueries(fn () => programVisit($role, programPageUrl(), ['program'])->assertOk());
    $closed = $visit();
    Page::query()->toBase()->update(['free_preview' => true]);

    expect($visit())->toBeLessThanOrEqual($closed)
        ->and(array_unique(array_column(programVisit($role, programPageUrl(), ['program'])->json('props.program.stages.0.steps'), 'can_open')))->toBe([true]);
})->with(['owner', 'member']);

test('the queries of the catalog do not grow with the programs', function (string $role) {
    $totals = [];
    // The first visit of the day writes its date
    programVisit($role, programCatalogUrl());
    foreach ([2, 20] as $programs) {
        while (Program::query()->count() < $programs) {
            ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram(Program::factory()->published()->create(['community_id' => $this->community->id]))->create())->create();
        }
        $without = programPageQueries(fn () => programVisit($role, programCatalogUrl(), ['none'])->assertOk());
        $totals[] = programPageQueries(fn () => programVisit($role, programCatalogUrl(), ['programs', 'canManage'])->assertOk()) - $without;
    }

    expect($totals[1])->toBe($totals[0])->and($totals[0])->toBeLessThanOrEqual(5);
})->with(['owner', 'member']);

test('the course of the empty catalog costs 6 queries more at most, whatever the courses, and nothing beside a program (design 6.8)', function (string $role) {
    programPagesModeratorsManage();
    $cost = function (string ...$props) use ($role): int {
        return programPageQueries(fn () => programVisit($role, programCatalogUrl(), $props)->assertOk());
    };
    $course = fn (): int => $cost('programs', 'canManage', 'course') - $cost('programs', 'canManage');
    $make = fn () => Page::factory()->inSpace(Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]))->create();
    $cost('none');
    $make();
    expect($course())->toBe(0);
    Program::query()->delete();
    $one = $course();
    foreach (range(1, 5) as $ignored) {
        $make();
    }

    expect($course())->toBe($one)->and($one)->toBeGreaterThan(0)->toBeLessThanOrEqual(6);
})->with(['owner', 'moderator']);

test('the entry of the navigation is for a token that reads the programs, and in no list of communities', function () {
    $address = '/api/v1/communities/'.$this->community->cuid;
    $keys = function (array $abilities, string $url): array {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::findOrFail($this->c['member']->id), $abilities);
        $data = $this->getJson($url)->assertOk()->json('data');

        return array_is_list($data) ? array_keys(array_merge(...$data)) : array_keys($data);
    };

    expect($keys(['communities:read'], $address))->toContain('is_member')->not->toContain('shows_programs')
        ->and($keys(['communities:read', 'programs:read'], $address))->toContain('shows_programs')
        ->and($keys(['communities:read', 'programs:read'], '/api/v1/communities'))->toContain('is_member')->not->toContain('shows_programs');
});

test('the rights of a member in the answer of a community take one read of the role', function (string $role, int $programs, bool $isPublished) {
    programPagesModeratorsManage();
    if (! $isPublished) {
        $this->program->delete();
    }
    $reader = User::findOrFail($this->c[$role]->id);
    $community = Community::findOrFail($this->community->id);
    $reader->load('communities');
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = $query->sql;
    });
    $reads = function (string $table) use (&$statements): int {
        return count(preg_grep('/^select [^()]* from "'.$table.'"/', $statements));
    };

    // The number of the open reports, for the people who decide on them, reads the ranks on its own
    if ($role !== 'member') {
        ModerationCases::openCount($reader, $community);
    }
    $ofTheCount = $reads('community_members');
    $statements = [];
    $data = programPagesCommunityFor($reader, $community);

    expect($data['shows_programs'])->toBe($role !== 'member' || $isPublished)
        ->and(array_key_exists('open_moderation_cases', $data))->toBe($role !== 'member')
        ->and($reads('community_members') - $ofTheCount)->toBe($role === 'owner' ? 0 : 1)
        ->and(count(preg_grep('/from "programs"/', $statements)))->toBe($programs);
})->with([['owner', 0], ['admin', 0], ['moderator', 0], ['member', 1]])->with([true, false]);

test('the role that an answer kept is not in the next one', function () {
    $moderator = $this->c['moderator'];
    programPagesModeratorsManage();
    $this->program->delete();
    $shows = fn (): bool => programPagesCommunityFor(User::findOrFail($moderator->id), Community::findOrFail($this->community->id))['shows_programs'];

    expect($shows())->toBeTrue();
    app(UpdatesCommunityMemberRoles::class)->update($this->c['owner'], $this->community, $moderator->cuid, ['role' => 'member']);
    expect($shows())->toBeFalse();

    // Also after a callback that stops with an exception
    $failing = fn () => CommunityRoles::withKnownReader($moderator, $this->community, fn () => throw new RuntimeException('stop'));
    expect($failing)->toThrow(RuntimeException::class);
    app(UpdatesCommunityMemberRoles::class)->update($this->c['owner'], $this->community, $moderator->cuid, ['role' => 'moderator']);
    expect($shows())->toBeTrue();
});

/*
 * The editor (#1863)
 */

function programEditorUrl(Program|string|null $program = null): string
{
    return programPageUrl($program).'/edit';
}

test('the editor is for the people who write the programs: 403 for a member who reads the program', function () {
    $new = route('programs.create', ['communitySlug' => $this->community->slug]);
    // Without the right, a moderator is a member
    foreach (['member', 'moderator'] as $role) {
        programVisit($role, $new)->assertForbidden();
        programVisit($role, programEditorUrl())->assertForbidden();
    }

    programPagesModeratorsManage();
    foreach (['owner', 'admin', 'moderator'] as $role) {
        programVisit($role, $new)->assertOk()->assertJsonPath('component', 'Programs/Edit')->assertJsonPath('props.program', null);
        programVisit($role, programEditorUrl($this->draft))->assertOk()->assertJsonPath('component', 'Programs/Edit')->assertJsonPath('props.program.cuid', $this->draft->cuid)
            ->assertJsonPath('props.program.version', $this->draft->version);
    }
});

test('a personal community has no editor, for its owner too', function () {
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);

    programVisit('owner', route('programs.create', ['communitySlug' => $personal->slug]))->assertNotFound();
});

test('the editor gives nothing of the target of a step that this manager cannot open', function () {
    programPagesModeratorsManage();
    programPageStep(['name' => 'Space '.PROGRAM_PAGE_SECRET, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => false]);

    $answer = programVisit('moderator', programEditorUrl())->assertOk();
    expect($answer->getContent())->not->toContain(PROGRAM_PAGE_SECRET)
        ->and($answer->json('props.program.stages.0.steps.0'))->toMatchArray(['title' => null, 'own_title' => null, 'can_open' => false])->not->toHaveKeys(['target', 'locked_space']);
    expect(programVisit('owner', programEditorUrl())->getContent())->toContain(PROGRAM_PAGE_SECRET);
});

test('the queries of the editor do not grow with the steps', function (string $role) {
    programPagesModeratorsManage();
    $totals = [];
    programVisit($role, programEditorUrl());
    foreach ([3, 60] as $steps) {
        while (ProgramStep::query()->count() < $steps) {
            programPageStep();
            programPageStep(['visibility' => KnowiiSpaceVisibility::Groups]);
            programPageStep(['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
        }
        $totals[] = programPageQueries(fn () => programVisit($role, programEditorUrl(), ['program'])->assertOk());
    }

    expect($totals[1])->toBe($totals[0])->and($totals[0])->toBeLessThanOrEqual(20);
})->with(['owner', 'moderator']);
