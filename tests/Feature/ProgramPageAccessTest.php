<?php

use App\ApiRoutes;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * `page_access` (#1881, design free-preview.md, 9.1 and 10): what a member in no access group gets of a step or of a target, for
 * the people who write the programs. "Without access" in the editor draws the page of that member from it, so it must say what
 * this member gets.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->gold = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    // A space group that an access group opens as a whole
    $this->goldGroup = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->goldGroup->accessGroups()->attach($this->gold);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'door' => KnowiiProgramDoor::Groups]);
    $this->program->accessGroups()->attach($this->gold, ['community_id' => $this->community->id]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
});

/**
 * The spaces that a community can have, by who reads them
 */
const ACCESS_SPACES = ['members', 'public', 'hidden', 'locked', 'hidden, of a group', 'locked, of a group', 'hidden, in a space group of a group', 'locked, in a space group of a group'];

function accessSpace(KnowiiSpaceType $type, string $case): Space
{
    $space = Space::factory()->inGroup(str_contains($case, 'space group') ? test()->goldGroup : test()->group)->create([
        'type' => $type, 'name' => ucfirst($type->value).', '.$case, 'show_locked' => str_starts_with($case, 'locked'),
        'visibility' => KnowiiSpaceVisibility::tryFrom($case) ?? KnowiiSpaceVisibility::Groups,
    ]);
    if (str_ends_with($case, ', of a group')) {
        $space->accessGroups()->attach(test()->gold);
    }

    return $space;
}

function accessStep(KnowiiProgramStepKind $kind, Page|Space|Event|CommunityResource $target, string $title): ProgramStep
{
    return ProgramStep::factory()->inStage(test()->stage)->to($kind, $target)->create(['position' => ProgramStep::query()->count(), 'title' => $title, 'minutes' => 5]);
}

/**
 * A step of every kind to every kind of space, with and without a mark, and an event in every state
 */
function accessEveryStep(): void
{
    foreach (ACCESS_SPACES as $case) {
        foreach ([KnowiiSpaceType::Pages, KnowiiSpaceType::Course] as $type) {
            $space = accessSpace($type, $case);
            foreach ([false, true] as $isFree) {
                // A space that every member reads has no mark (UpdateSpace)
                if ($isFree && $space->visibility !== KnowiiSpaceVisibility::Groups) {
                    continue;
                }
                accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace($space)->create(['free_preview' => $isFree]), $type->value.', '.$case.($isFree ? ', free' : ''));
            }
            accessStep(KnowiiProgramStepKind::Space, $space, 'whole '.$type->value.', '.$case);
        }
        accessStep(KnowiiProgramStepKind::Space, accessSpace(KnowiiSpaceType::Discussion, $case), 'whole discussion, '.$case);
        accessStep(KnowiiProgramStepKind::Resource, CommunityResource::factory()->create(['space_id' => accessSpace(KnowiiSpaceType::Resources, $case)->id]), 'resource, '.$case);
        $events = accessSpace(KnowiiSpaceType::Events, $case);
        foreach (KnowiiEventState::cases() as $state) {
            accessStep(KnowiiProgramStepKind::Event, Event::factory()->inSpace($events)->hostedBy(test()->c['owner'])->create(['state' => $state]), 'event '.$state->value.', '.$case);
        }
    }
    ProgramStep::factory()->inStage(test()->stage)->create(['position' => ProgramStep::query()->count(), 'title' => 'web address', 'url' => 'https://example.com']);
}

/**
 * @param  list<string>  $abilities
 */
function accessAsk(User $user, array $abilities = ['*']): TestResponse
{
    newBrowser();
    Sanctum::actingAs(User::query()->findOrFail($user->id), $abilities);

    return test()->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]));
}

/**
 * The steps that a person gets, by their title
 *
 * @param  list<string>  $abilities
 * @return array<string, array<string, mixed>>
 */
function accessSteps(User $user, array $abilities = ['*']): array
{
    return array_column(accessAsk($user, $abilities)->assertOk()->json('data.stages.0.steps'), null, 'title');
}

test('page_access says open on exactly the steps that a real member in no group can open', function (KnowiiProgramDoor $door) {
    $this->program->update(['door' => $door]);
    accessEveryStep();
    $manager = accessSteps($this->c['owner']);
    $member = accessSteps($this->c['member']);
    expect($manager)->toHaveCount(8 * (2 * 2 + 1 + 1 + 3) + 6 * 2 + 1);

    $said = array_map(static fn (array $step): bool => in_array($step['page_access']['access'], ['members', 'free'], true), $manager);
    // A step that is not on the page of the member is not open for them
    $real = array_map(static fn (string $title): bool => ($member[$title]['can_open'] ?? false) === true, array_combine(array_keys($manager), array_keys($manager)));
    expect($said)->toBe($real)
        ->and(array_count_values(array_map(intval(...), $real))[1])->toBeGreaterThan(20)
        ->and(array_count_values(array_map(intval(...), $real))[0])->toBeGreaterThan(20);

    foreach ($manager as $title => $step) {
        $access = $step['page_access'];
        // The mark alone opens it
        expect($access['access'] === 'free')->toBe(($member[$title]['free_preview'] ?? false) === true, $title)
            // Closed, and the member sees the name of its space
            ->and($access['access'] === 'locked')->toBe(isset($member[$title]['locked_space']), $title);
        if ($access['access'] === 'locked') {
            expect($access['space_name'])->toBe($member[$title]['locked_space']['name'])
                ->and($step['target']['space']['cuid'] ?? $step['target']['cuid'])->toBe($member[$title]['locked_space']['cuid']);
        }
    }
})->with([KnowiiProgramDoor::Groups, KnowiiProgramDoor::Members]);

test('the fields of page_access follow the kind of the step', function () {
    $course = accessSpace(KnowiiSpaceType::Course, 'locked');
    accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace($course)->create(), 'lesson');
    accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace(accessSpace(KnowiiSpaceType::Pages, 'members'))->create(), 'page');
    accessStep(KnowiiProgramStepKind::Space, $course, 'course');
    ProgramStep::factory()->inStage($this->stage)->create(['position' => 3, 'title' => 'web address', 'url' => 'https://example.com']);

    expect(array_map(static fn (array $step): array => $step['page_access'], accessSteps($this->c['owner'])))->toBe([
        'lesson' => ['access' => 'locked', 'space_name' => 'Course, locked', 'can_set_free_preview' => true],
        'page' => ['access' => 'members', 'space_name' => 'Pages, members', 'can_set_free_preview' => false],
        'course' => ['access' => 'locked', 'space_name' => 'Course, locked'],
        'web address' => ['access' => 'members'],
    ]);
});

test('can_set_free_preview says what the mark answers, for each person who writes the programs', function (string $role) {
    foreach (['members', 'hidden', 'locked'] as $case) {
        $space = accessSpace(KnowiiSpaceType::Course, $case);
        foreach ($case === 'members' ? [false] : [false, true] as $isFree) {
            accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace($space)->create(['free_preview' => $isFree]), $case.($isFree ? ', free' : ''));
        }
    }
    // The moderator opens one of the two closed spaces
    $this->gold->members()->attach($this->c['moderator']);
    Space::query()->where('name', 'Course, hidden')->sole()->accessGroups()->attach($this->gold);

    $user = User::query()->findOrFail($this->c[$role]->id);
    $steps = array_filter(accessSteps($user), static fn (array $step): bool => $step['can_open']);
    expect($steps)->toHaveCount($role === 'moderator' ? 4 : 5);
    foreach ($steps as $title => $step) {
        $page = Page::query()->where('cuid', $step['target']['cuid'])->sole();
        $isAllowed = Gate::forUser($user)->allows('manageFreePreview', $page) && $page->space->visibility === KnowiiSpaceVisibility::Groups;
        expect($step['page_access']['can_set_free_preview'])->toBe($isAllowed, $title);
    }
})->with(['owner', 'admin', 'moderator']);

test('a step that the manager cannot open has no page_access, and says nothing of its space', function () {
    accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace(accessSpace(KnowiiSpaceType::Course, 'hidden'))->create(), 'closed');

    $answer = accessAsk($this->c['moderator'])->assertOk();
    expect($answer->json('data.stages.0.steps.0'))->toHaveKey('own_title')->not->toHaveKey('page_access')
        ->and($answer->content())->not->toContain('Course, hidden');
});

test('a step without its target has no page_access', function () {
    $page = Page::factory()->inSpace(accessSpace(KnowiiSpaceType::Course, 'members'))->create();
    accessStep(KnowiiProgramStepKind::Page, $page, 'gone');
    $page->delete();

    expect(accessSteps($this->c['owner'])['gone'])->toHaveKey('gone', true)->not->toHaveKey('page_access');
});

test('page_access is for the people who write the programs, and a token needs the ability to read the kind', function () {
    accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace(accessSpace(KnowiiSpaceType::Course, 'members'))->create(), 'lesson');

    expect(accessAsk($this->c['member'])->assertOk()->content())->not->toContain('page_access')
        ->and(accessAsk($this->c['owner'], ['programs:read'])->assertOk()->content())->not->toContain('page_access')
        ->and(accessSteps($this->c['owner'], ['programs:read', 'pages:read'])['lesson'])->toHaveKey('page_access');
});

test('the editor and the API give the same page_access', function () {
    accessEveryStep();
    $api = accessSteps($this->c['owner']);
    $page = previewAsk($this->c['owner'], 'GET', route('programs.edit', ['communitySlug' => $this->community->slug, 'programSlug' => $this->program->slug]))->assertOk()->json('props.program.stages.0.steps');

    expect(array_column($page, 'page_access', 'title'))->toBe(array_column($api, 'page_access', 'title'));
});

test('page_access costs no query for each step', function (string $role) {
    $count = function () use ($role): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        accessAsk($this->c[$role])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    foreach (['hidden', 'locked'] as $case) {
        accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace(accessSpace(KnowiiSpaceType::Course, $case))->create(['free_preview' => true]), $case);
    }
    $few = $count();
    foreach (range(1, 8) as $number) {
        accessStep(KnowiiProgramStepKind::Page, Page::factory()->inSpace(accessSpace(KnowiiSpaceType::Course, 'hidden'))->create(['free_preview' => true]), 'more '.$number);
    }

    expect($count())->toBe($few);
})->with(['owner', 'moderator']);

test('a target of the picker has the page_access of its step', function () {
    accessEveryStep();
    $steps = accessSteps($this->c['owner']);
    $targets = fn (string $rest): array => previewAsk($this->c['owner'], 'GET', ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_TARGETS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).$rest)->assertOk()->json('data');

    foreach (ProgramStep::query()->whereNotNull('page_id')->with('page.space')->get() as $step) {
        $found = $targets('/at?'.http_build_query(['space' => $step->page->space->slug, 'page' => $step->page->slug]));
        expect($found['pages'][0]['page_access'])->toBe($steps[$step->title]['page_access'], $step->title);
    }
    foreach (['event', 'resource', 'space'] as $kind) {
        $relation = $kind === 'resource' ? 'communityResource' : $kind;
        $step = ProgramStep::query()->where('kind', $kind)->where('title', 'like', match ($kind) {
            'event' => 'event published, locked', 'resource' => 'resource, locked', 'space' => 'whole discussion, locked',
        })->with($relation)->sole();
        $target = $step->{$relation};
        $space = $target instanceof Space ? $target : $target->space;
        $found = $targets('/at?'.http_build_query(['space' => $space->slug, ...($target instanceof Space ? [] : [$kind => $target->slug])]));
        expect($found[$kind.'s'][0]['page_access'])->toBe($steps[$step->title]['page_access'])->toBe(['access' => 'locked', 'space_name' => $space->name]);
    }

    // A course, alone and with its lessons
    $course = Space::query()->where('name', 'Course, locked')->sole();
    $whole = $steps['whole course, locked']['page_access'];
    expect($targets('/at?space='.$course->slug)['courses'][0]['page_access'])->toBe($whole);
    $read = $targets('/course/'.$course->cuid);
    expect($read['page_access'])->toBe($whole)
        ->and(array_column($read['sections'][0]['lessons'], 'page_access'))->toBe([$steps['course, locked']['page_access'], $steps['course, locked, free']['page_access']]);
});
