<?php

use App\ApiRoutes;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Quiz;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramCheck;
use App\Support\ProgramPaths;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The check of a program (#1867, design 6.5): for whom its steps are closed, and what its members do not see. A step that the
 * person who asks cannot open has its number in one line, and is in nothing else.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    [$this->gold, $this->silver, $this->bronze] = array_map(fn (string $name) => AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => $name]), ['Gold', 'Silver', 'Bronze']);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->program = Program::factory()->create(['community_id' => $this->community->id, 'outcome' => 'Ten notes', 'door' => KnowiiProgramDoor::Groups]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->space = function (string $name, array $groups = [], array $more = []): Space {
        $space = Space::factory()->inGroup($more['group'] ?? $this->group)->create(['name' => $name, 'type' => $more['type'] ?? KnowiiSpaceType::Pages, 'visibility' => $more['visibility'] ?? KnowiiSpaceVisibility::Groups]);
        $space->accessGroups()->attach($groups);

        return $space;
    };
    $this->open = ($this->space)('Open pages', more: ['visibility' => KnowiiSpaceVisibility::Members]);
});

/**
 * Steps to new pages of the space, at the end of the path
 *
 * @param  array<string, mixed>  $more
 * @return list<ProgramStep>
 */
function checkSteps(Space $space, int $count = 1, array $more = []): array
{
    return array_map(fn (): ProgramStep => ProgramStep::factory()->inStage(test()->stage)->toPage(Page::factory()->inSpace($space)->create())
        ->create(['position' => ProgramStep::query()->count(), 'minutes' => 10, 'title' => null, ...$more]), range(1, $count));
}

function checkStepTo(KnowiiProgramStepKind $kind, Space|Event $target, array $more = []): ProgramStep
{
    return ProgramStep::factory()->inStage(test()->stage)->to($kind, $target)->create(['position' => ProgramStep::query()->count(), 'minutes' => 10, 'title' => null, ...$more]);
}

function checkDoor(AccessGroup ...$groups): void
{
    test()->program->accessGroups()->syncWithPivotValues(array_map(fn (AccessGroup $group): int => $group->id, $groups), ['community_id' => test()->community->id]);
}

/**
 * @param  list<string>  $abilities
 */
function checkCall(string $role = 'owner', array $abilities = ['*'], ?Program $program = null): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), $abilities);

    return test()->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_CHECK, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => ($program ?? test()->program)->cuid]));
}

/**
 * The words of the lines, by their code
 *
 * @return list<array{string, string}>
 */
function checkLines(string $role = 'owner'): array
{
    return array_map(fn (array $line): array => [$line['code'], $line['text']], checkCall($role)->assertOk()->json('data'));
}

test('a path that every group of the door can do has no line', function () {
    checkDoor($this->gold, $this->silver);
    checkSteps($this->open);
    checkSteps(($this->space)('For all', more: ['visibility' => KnowiiSpaceVisibility::Public]));
    checkSteps(($this->space)('Both groups', [$this->gold->id, $this->silver->id]));
    ProgramStep::factory()->inStage($this->stage)->create(['position' => 9, 'url' => 'https://example.com', 'title' => 'The video', 'minutes' => 5]);

    expect(checkCall()->assertOk()->json('data'))->toBe([]);
});

test('the steps of one space that are closed for the same groups are one line, with their numbers and the first step', function () {
    checkDoor($this->gold, $this->silver, $this->bronze);
    checkSteps($this->open);
    $table = ($this->space)('Review table', [$this->gold->id]);
    $first = checkSteps($table, 2)[0];
    checkSteps($this->open);
    checkSteps($table, 4);
    checkSteps($this->open, 1, ['required' => false]);
    checkSteps(($this->space)('Silver room', [$this->gold->id, $this->silver->id]));

    expect(checkCall()->assertOk()->json('data'))->toBe([
        ['code' => 'closed', 'text' => 'Steps 2, 3, and 5 to 8 are not open for the people of Bronze and Silver: they are in Review table, a space for other groups.', 'step' => $first->cuid, 'asks' => false],
        ['code' => 'closed', 'text' => 'Step 9 is not open for the people of Bronze: it is in Silver room, a space for other groups.', 'step' => ProgramStep::query()->orderByDesc('position')->first()->cuid, 'asks' => false],
    ]);
});

test('two spaces that are closed for the same group are two lines', function () {
    checkDoor($this->gold, $this->silver);
    checkSteps(($this->space)('Review table', [$this->gold->id]));
    checkSteps(($this->space)('Workshop', [$this->gold->id]));

    expect(checkLines())->toBe([
        ['closed', 'Step 1 is not open for the people of Silver: it is in Review table, a space for other groups.'],
        ['closed', 'Step 2 is not open for the people of Silver: it is in Workshop, a space for other groups.'],
        ['nothing_to_try', 'A person without access cannot try any lesson of this program.'],
    ]);
});

test('three groups or more are a list, and a group that opens the space by its space group is no group that it is closed for', function () {
    $iron = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Iron']);
    checkDoor($this->gold, $this->silver, $this->bronze, $iron);
    checkSteps($this->open);
    $area = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $area->accessGroups()->attach($iron);
    checkSteps(($this->space)('Workshop', more: ['group' => $area]));

    expect(checkLines())->toBe([['closed', 'Step 2 is not open for the people of Bronze, Gold, and Silver: it is in Workshop, a space for other groups.']]);
});

test('the editor asks when a step is closed for each group of the door, and what the question says is in no other line', function () {
    checkDoor($this->gold, $this->silver);
    checkSteps($this->open);
    $shut = checkSteps(($this->space)('Vault', [$this->bronze->id]), 2);
    checkSteps(($this->space)('Gold room', [$this->gold->id]));

    $lines = checkCall()->assertOk()->json('data');
    expect($lines)->toBe([
        ['code' => 'nobody_completes', 'text' => 'Nobody who starts by these groups can complete this program: steps 2 and 3 are closed for them.', 'step' => $shut[0]->cuid, 'asks' => true],
        ['code' => 'closed', 'text' => 'Step 4 is not open for the people of Silver: it is in Gold room, a space for other groups.', 'step' => $lines[1]['step'], 'asks' => false],
    ]);

    checkDoor($this->silver);
    expect(checkLines())->toBe([['nobody_completes', 'Nobody who starts by this group can complete this program: steps 2 to 4 are closed for them.']]);

    // One group that can do every step is enough for no question
    checkDoor($this->gold, $this->silver, $this->bronze);
    ProgramStep::query()->whereIn('id', [ProgramStep::query()->orderByDesc('position')->first()->id])->delete();
    expect(array_column(checkCall()->json('data'), 'asks'))->toBe([false]);
});

test('the editor asks too when each group misses another step', function () {
    checkDoor($this->gold, $this->silver);
    checkSteps($this->open);
    checkSteps(($this->space)('Silver room', [$this->silver->id]));
    checkSteps(($this->space)('Gold room', [$this->gold->id]), 3);

    expect(checkLines())->toBe([['nobody_completes', 'Nobody who is in only one of these groups can complete this program: step 2 is closed for Gold, and steps 3 to 5 are closed for Silver.']]);
});

test('an optional step asks for nothing: it is in no line about the groups', function () {
    checkDoor($this->gold);
    checkSteps($this->open);
    checkSteps(($this->space)('Vault', [$this->bronze->id]), 2, ['required' => false, 'minutes' => null]);

    expect(checkLines())->toBe([]);
});

test('with the door for every member, a closed step has its line and no question', function () {
    $this->program->update(['door' => 'members']);
    checkSteps($this->open);
    checkSteps(($this->space)('Review table', [$this->gold->id]));

    expect(checkCall()->json('data'))->toMatchArray([['code' => 'closed', 'text' => 'Step 2 is not open for every member: it is in Review table, a space for some groups.', 'step' => ProgramStep::query()->orderByDesc('position')->first()->cuid, 'asks' => false]]);
});

test('a door without a group is the only line', function () {
    checkSteps(($this->space)('Vault', [$this->bronze->id]), 1, ['minutes' => null]);

    expect(checkCall()->json('data'))->toBe([['code' => 'no_group', 'text' => 'No group can start this program. Choose one, or open it to every member.', 'step' => null, 'asks' => false]]);
});

test('the lines about the events, the courses and the time', function () {
    checkDoor($this->gold);
    $events = ($this->space)('Sessions', more: ['visibility' => KnowiiSpaceVisibility::Members, 'type' => KnowiiSpaceType::Events]);
    $event = fn (string $title, array $more = []): Event => Event::factory()->inSpace($events)->create(['title' => $title, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), ...$more]);
    $past = ['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()];

    checkSteps($this->open, 1, ['minutes' => 90]);
    checkStepTo(KnowiiProgramStepKind::Event, $event('To come'), ['minutes' => null]);
    checkStepTo(KnowiiProgramStepKind::Event, $event('Read it aloud', ['state' => KnowiiEventState::Draft]), ['minutes' => null]);
    checkStepTo(KnowiiProgramStepKind::Event, $event('Meet the team', ['state' => KnowiiEventState::Cancelled]), ['minutes' => null]);
    checkStepTo(KnowiiProgramStepKind::Event, $event('Last week', $past), ['required' => false, 'title' => 'The first session']);
    checkStepTo(KnowiiProgramStepKind::Event, tap($event('With a replay', $past), static fn (Event $over) => Replay::factory()->of($over)->create()));
    checkStepTo(KnowiiProgramStepKind::Space, ($this->space)('Empty course', more: ['visibility' => KnowiiSpaceVisibility::Members, 'type' => KnowiiSpaceType::Course]));

    expect(checkLines())->toBe([
        ['draft_event', 'The event "Read it aloud" is a draft: members do not see this step.'],
        ['cancelled_event', 'The event "Meet the team" is cancelled, so this step does not count.'],
        ['past_event', 'The event "The first session" is over and has no replay, so this step does not count.'],
        ['empty_course', 'The course "Empty course" has no lesson, so this step does not count.'],
        ['no_minutes', '1 step has no minutes, so the page shows no total.'],
        ['long_start', 'The first step takes 90 min. A first step of 30 min or less gets more people going.'],
    ]);

    ProgramStep::query()->where('position', 0)->update(['minutes' => 30]);
    checkSteps($this->open, 1, ['minutes' => null]);
    expect(array_slice(checkLines(), 4))->toBe([['no_minutes', '2 steps have no minutes, so the page shows no total.']]);
});

test('a step that nobody can do now is closed for no group', function () {
    checkDoor($this->gold);
    checkSteps($this->open);
    checkStepTo(KnowiiProgramStepKind::Space, ($this->space)('Closed course', [$this->bronze->id], ['type' => KnowiiSpaceType::Course]));

    // The owner did an event before it was cancelled: it counts for them, and the check says the same
    $event = Event::factory()->inSpace(($this->space)('Closed sessions', [$this->bronze->id], ['type' => KnowiiSpaceType::Events]))->create(['title' => 'Meet the team', 'state' => KnowiiEventState::Cancelled]);
    checkStepTo(KnowiiProgramStepKind::Event, $event);
    ProgramMark::query()->create(['user_id' => $this->c['owner']->id, 'community_id' => $this->community->id, 'event_id' => $event->id, 'marked_at' => now()]);

    expect(array_column(checkLines(), 0))->toBe(['empty_course', 'cancelled_event']);
});

// ---------------------------------------------------------------------------------------------------------------------
// A step that the person who asks cannot open (rule 5 of the plan). The moderator writes the programs and is in no group
// ---------------------------------------------------------------------------------------------------------------------

test('the steps that a moderator cannot open are in one line, without a reason', function () {
    checkDoor($this->gold);
    checkSteps($this->open);
    $vault = ($this->space)('Secret vault', [$this->bronze->id]);
    $unknown = checkSteps($vault, 1, ['minutes' => null]);

    expect(checkCall('moderator')->assertOk()->json('data'))->toBe([['code' => 'unknown', 'text' => 'You cannot open step 2, so this check says nothing about it.', 'step' => $unknown[0]->cuid, 'asks' => false]]);
    checkSteps($vault, 2);
    checkSteps($this->open);
    checkSteps($vault, 1);
    checkSteps($vault, 1, ['required' => false]);
    expect(checkLines('moderator'))->toBe([['unknown', 'You cannot open steps 2 to 4 and 6, so this check says nothing about them.']]);

    // The owner opens every space, and reads the reason
    expect(checkLines()[0][1])->toContain('Nobody who starts by this group');
});

test('nothing that is true of a step that the moderator cannot open changes the check', function (Closure $change) {
    checkDoor($this->gold, $this->silver);
    checkSteps($this->open, 2, ['minutes' => null]);
    $read = ($this->space)('Review table', [$this->gold->id]);
    $mine = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Team']);
    $read->accessGroups()->attach($mine);
    $mine->members()->attach($this->c['moderator']);
    checkSteps($read);
    $this->vault = ($this->space)('Secret vault', [$this->gold->id, $this->silver->id]);
    $this->sessions = ($this->space)('Secret sessions', [$this->gold->id, $this->silver->id], ['type' => KnowiiSpaceType::Events]);
    $this->secret = checkSteps($this->vault)[0];
    $this->event = Event::factory()->inSpace($this->sessions)->create(['title' => 'Secret session', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    checkStepTo(KnowiiProgramStepKind::Event, $this->event);

    $before = checkCall('moderator')->assertOk()->json('data');
    expect(array_column($before, 'text'))->toBe([
        'Step 3 is not open for the people of Silver: it is in Review table, a space for other groups.',
        'You cannot open steps 4 and 5, so this check says nothing about them.',
        '2 steps have no minutes, so the page shows no total.',
    ]);

    $change->call($this);
    expect(checkCall('moderator')->assertOk()->json('data'))->toBe($before);
})->with([
    'its space closes for one group of the door' => [fn () => $this->vault->accessGroups()->detach($this->silver)],
    'its space closes for each group of the door' => [fn () => $this->vault->accessGroups()->detach()],
    'its space opens by the space group' => [function () {
        $area = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
        $area->accessGroups()->attach($this->silver);
        $this->vault->accessGroups()->detach();
        $this->vault->update(['space_group_id' => $area->id]);
    }],
    'its space has another name' => [fn () => $this->vault->update(['name' => 'Another vault'])],
    'its page has another title' => [fn () => $this->secret->page->update(['title' => 'Another page'])],
    'its minutes go' => [fn () => $this->secret->update(['minutes' => null])],
    'its minutes rise' => [fn () => $this->secret->update(['minutes' => 500])],
    'its event is a draft' => [fn () => $this->event->update(['state' => KnowiiEventState::Draft])],
    'its event is cancelled' => [fn () => $this->event->update(['state' => KnowiiEventState::Cancelled])],
    'its event is over' => [fn () => $this->event->update(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()])],
]);

test('a change of the groups of the door says nothing of the steps that the moderator cannot open', function () {
    checkSteps($this->open);
    checkSteps(($this->space)('Secret vault', [$this->gold->id]));
    checkSteps(($this->space)('Secret room', [$this->silver->id, $this->bronze->id]));

    $answers = [];
    foreach ([[$this->gold], [$this->silver], [$this->bronze], [$this->gold, $this->silver], [$this->gold, $this->silver, $this->bronze]] as $door) {
        checkDoor(...$door);
        $answers[] = checkCall('moderator')->assertOk()->json('data');
    }
    $this->program->update(['door' => 'members']);
    $answers[] = checkCall('moderator')->assertOk()->json('data');

    expect(array_column($answers[0], 'code'))->toBe(['unknown'])
        ->and(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
});

test('a question about the steps that the moderator can open counts no other step', function () {
    checkDoor($this->gold);
    $team = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Team']);
    $team->members()->attach($this->c['moderator']);
    checkSteps(($this->space)('Team room', [$team->id]));
    checkSteps(($this->space)('Secret vault', [$this->silver->id]));

    expect(checkLines('moderator'))->toBe([
        ['nobody_completes', 'Nobody who starts by this group can complete this program: step 1 is closed for them.'],
        // The free lessons of a space that they cannot open are steps that they can: this line is true for the whole path
        ['nothing_to_try', 'A person without access cannot try any lesson of this program.'],
        ['unknown', 'You cannot open step 2, so this check says nothing about it.'],
    ]);
});

test('a long first step that the moderator cannot open has no line of its own, and the next step is not the first one', function () {
    checkDoor($this->gold);
    checkSteps(($this->space)('Secret vault', [$this->gold->id]), 1, ['minutes' => 90]);
    checkSteps($this->open, 1, ['minutes' => 90]);

    expect(array_column(checkLines('moderator'), 0))->toBe(['unknown'])
        ->and(array_column(checkLines(), 0))->toBe(['long_start']);
});

test('a step whose kind a token does not read is a step that it cannot open', function () {
    checkDoor($this->gold);
    checkSteps($this->open);
    checkSteps(($this->space)('Review table', [$this->silver->id]));

    expect(checkCall(abilities: ['programs:write', 'groups:read', 'pages:read'])->assertOk()->json('data.0.code'))->toBe('nobody_completes')
        ->and(checkCall(abilities: ['programs:write', 'groups:read'])->assertOk()->json('data.*.text'))->toBe(['You cannot open steps 1 and 2, so this check says nothing about them.']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Who asks
// ---------------------------------------------------------------------------------------------------------------------

test('only the people who write the programs ask for the check', function () {
    checkDoor($this->gold);
    checkCall('member')->assertNotFound();
    $this->program->update(['state' => 'published', 'published_at' => now()]);
    checkCall('member')->assertForbidden();
    checkCall('outsider')->assertNotFound();
    foreach (['owner', 'admin', 'moderator'] as $role) {
        checkCall($role)->assertOk();
    }
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => false]]);
    checkCall('moderator')->assertForbidden();
});

test('a step is open for a group by the space alone', function (KnowiiSpaceVisibility $visibility, bool $withoutGroup) {
    $space = ($this->space)('A space', [$this->gold->id], ['visibility' => $visibility]);
    checkSteps($space);
    $program = Program::query()->findOrFail($this->program->id);
    ProgramPaths::load($this->c['owner'], $program->newCollection([$program]), true);
    $step = $program->stages[0]->steps[0];

    expect(ProgramCheck::isOpenFor($this->gold, $step))->toBeTrue()
        ->and(ProgramCheck::isOpenFor($this->silver, $step))->toBe($withoutGroup)
        ->and(ProgramCheck::isOpenFor(null, $step))->toBe($withoutGroup);
})->with([[KnowiiSpaceVisibility::Public, true], [KnowiiSpaceVisibility::Members, true], [KnowiiSpaceVisibility::Groups, false]]);

test('a free lesson of a closed space is open for every group: no line and no question names it', function () {
    checkDoor($this->gold, $this->silver);
    $course = ($this->space)('Closed course', more: ['type' => KnowiiSpaceType::Course]);
    [$free] = checkSteps($course);
    Page::query()->whereKey($free->page_id)->update(['free_preview' => true]);
    expect(checkLines())->toBe([]);

    // The next lesson has no mark
    checkSteps($course);
    expect(checkLines())->toBe([['nobody_completes', 'Nobody who starts by these groups can complete this program: step 2 is closed for them.']]);
});

test('a manager who cannot open the space reads the free lesson in the check, and nothing of its other lessons', function () {
    checkDoor($this->gold);
    $course = ($this->space)('Closed course', more: ['type' => KnowiiSpaceType::Course]);
    [$free] = checkSteps($course, 1, ['minutes' => null]);
    Page::query()->whereKey($free->page_id)->update(['free_preview' => true]);
    $before = checkCall('moderator')->assertOk()->json('data');
    [$closed] = checkSteps($course, 1, ['minutes' => null]);

    $answer = checkCall('moderator')->assertOk();
    expect($before)->toBe([['code' => 'no_minutes', 'text' => '1 step has no minutes, so the page shows no total.', 'step' => $free->cuid, 'asks' => false]])
        ->and($answer->json('data'))->toBe([
            ['code' => 'unknown', 'text' => 'You cannot open step 2, so this check says nothing about it.', 'step' => $closed->cuid, 'asks' => false],
            ...$before,
        ])
        ->and($answer->content())->not->toContain('Closed course');
});

test('a free lesson does not open the step of its whole course', function () {
    checkDoor($this->gold);
    $course = ($this->space)('Closed course', more: ['type' => KnowiiSpaceType::Course]);
    Page::factory()->inSpace($course)->create()->forceFill(['free_preview' => true])->save();
    checkStepTo(KnowiiProgramStepKind::Space, $course);

    expect(checkLines())->toBe([['nobody_completes', 'Nobody who starts by this group can complete this program: step 1 is closed for them.']]);
});

// ---------------------------------------------------------------------------------------------------------------------
// What a person without access can try (#1881, design free-preview.md, 9.2)
// ---------------------------------------------------------------------------------------------------------------------

function checkFree(ProgramStep ...$steps): void
{
    Page::query()->whereKey(array_map(static fn (ProgramStep $step): ?int => $step->page_id, $steps))->update(['free_preview' => true]);
}

/**
 * The codes of the three lines about the preview
 *
 * @return list<string>
 */
function checkTry(string $role = 'owner'): array
{
    return array_values(array_intersect(array_column(checkLines($role), 0), ['nothing_to_try', 'closed_start', 'quiz_not_free']));
}

test('no lesson that a person without access can try is a line without a step, and it stops nothing', function () {
    checkDoor($this->gold);
    $steps = checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]), 4);
    expect(checkCall()->assertOk()->json('data'))->toBe([['code' => 'nothing_to_try', 'text' => 'A person without access cannot try any lesson of this program.', 'step' => null, 'asks' => false]]);

    // A web address is open for every person, and it is no lesson
    $link = ProgramStep::factory()->inStage($this->stage)->create(['position' => 9, 'url' => 'https://example.com', 'title' => 'The video', 'minutes' => 5]);
    expect(checkTry())->toBe(['nothing_to_try']);
    $link->delete();

    // One free lesson, also far in the path or optional, and one that every member opens are enough
    checkFree($steps[3]);
    expect(checkTry())->toBe(['closed_start']);
    $steps[3]->update(['required' => false]);
    expect(checkTry())->toBe([]);
    Page::query()->update(['free_preview' => false]);
    checkSteps($this->open);
    expect(checkTry())->toBe([]);
});

test('without a lesson near the start that can be free, the line is not there', function () {
    checkDoor($this->gold);
    $events = ($this->space)('Sessions', [$this->gold->id], ['type' => KnowiiSpaceType::Events]);
    foreach (range(1, 3) as $number) {
        checkStepTo(KnowiiProgramStepKind::Event, Event::factory()->inSpace($events)->create(['title' => 'Session '.$number, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]));
    }
    checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]));
    expect(checkTry())->toBe([]);

    // The lesson is the third step now
    ProgramStep::query()->where('position', 0)->update(['required' => false]);
    expect(checkTry())->toBe(['nothing_to_try']);
});

test('a free lesson after a closed first step is a line at the first step', function () {
    checkDoor($this->gold);
    $steps = checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]), 4);
    checkFree($steps[2], $steps[3]);
    expect(checkCall()->assertOk()->json('data'))->toBe([['code' => 'closed_start', 'text' => 'Step 1 is closed for a person without access, and step 3 is free. Make step 1 free too, so they start at the beginning.', 'step' => $steps[0]->cuid, 'asks' => false]]);

    checkFree($steps[0]);
    expect(checkTry())->toBe([]);
});

test('with a first step that nobody can make free, the line about the start is not there', function () {
    checkDoor($this->gold);
    checkStepTo(KnowiiProgramStepKind::Event, Event::factory()->inSpace(($this->space)('Sessions', [$this->gold->id], ['type' => KnowiiSpaceType::Events]))->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]));
    checkFree(checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]))[0]);

    expect(checkLines())->toBe([]);
});

test('with the door for every member nobody tries, and only the line about the quiz stays', function () {
    $this->program->update(['door' => 'members']);
    $steps = checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]), 3);
    expect(checkTry())->toBe([]);
    checkFree($steps[1]);
    expect(checkTry())->toBe([]);
    Quiz::query()->create(['community_id' => $this->community->id, 'page_id' => $steps[1]->page_id, 'pass_mark' => 100]);
    expect(checkTry())->toBe(['quiz_not_free']);
});

test('the quizzes of the free lessons are one line, and an optional step has its own', function () {
    checkDoor($this->gold);
    $steps = checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]), 4);
    [$optional] = checkSteps($steps[0]->page->space, 1, ['required' => false, 'title' => 'Go further']);
    [$open] = checkSteps($this->open);
    foreach ([$steps[1], $steps[2], $steps[3], $optional, $open] as $step) {
        Quiz::query()->create(['community_id' => $this->community->id, 'page_id' => $step->page_id, 'pass_mark' => 100]);
    }
    checkFree($steps[0], $steps[1]);
    // Step 3 and 4 are closed, and a lesson that every member opens gives its quiz
    expect(checkCall()->assertOk()->json('data'))->toBe([['code' => 'quiz_not_free', 'text' => 'Step 2 has a quiz. The quiz is not in the free preview.', 'step' => $steps[1]->cuid, 'asks' => false]]);

    checkFree($steps[2], $optional);
    expect(checkLines())->toBe([
        ['quiz_not_free', 'Steps 2 and 3 have a quiz. The quizzes are not in the free preview.'],
        ['quiz_not_free', 'The optional step "Go further" has a quiz. The quiz is not in the free preview.'],
    ]);

    // Without a title in the program, the line has the one of the lesson
    $optional->page->update(['title' => 'Write a letter']);
    $optional->update(['title' => null]);
    expect(checkLines()[1])->toBe(['quiz_not_free', 'The optional step "Write a letter" has a quiz. The quiz is not in the free preview.']);
});

test('a moderator gets no line that asks for a lesson that they cannot open', function () {
    checkDoor($this->gold);
    $steps = checkSteps(($this->space)('Closed course', [$this->gold->id], ['type' => KnowiiSpaceType::Course]), 3);
    expect(checkTry('moderator'))->toBe([])->and(checkTry())->toBe(['nothing_to_try']);
    checkFree($steps[1]);
    expect(checkTry('moderator'))->toBe([])->and(checkTry())->toBe(['closed_start']);

    // Their first step is step 2: they read nothing of step 1
    $team = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Team']);
    $team->members()->attach($this->c['moderator']);
    $room = ($this->space)('Team room', [$team->id]);
    $steps[1]->update(['page_id' => Page::factory()->inSpace($room)->create()->id]);
    checkFree($steps[2]);
    expect(checkTry('moderator'))->toBe([])->and(checkTry())->toBe(['closed_start']);
});

test('the check takes the same number of queries for each number of steps and of groups', function (string $role, int $most) {
    checkDoor($this->gold);
    $queries = [];
    foreach ([2, 40] as $more) {
        checkSteps($this->open, $more);
        foreach (checkSteps(($this->space)('Room '.$more, [$this->gold->id]), $more) as $step) {
            checkFree($step);
            Quiz::query()->create(['community_id' => $this->community->id, 'page_id' => $step->page_id, 'pass_mark' => 100]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        checkCall($role)->assertOk();
        $queries[] = count(DB::getQueryLog());
        DB::disableQueryLog();
        checkDoor($this->gold, $this->silver, $this->bronze);
    }

    expect($queries[1])->toBe($queries[0])->and($queries[0])->toBeLessThanOrEqual($most);
    // One query reads the quizzes of the free lessons. The routes of the programs ask for the rights of a moderator with 6 more
})->with([['owner', 16], ['moderator', 22]]);
