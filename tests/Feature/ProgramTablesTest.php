<?php

use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * What the database holds true of the programs (#1861, ADR 0085), whatever the code does: each write of this file goes
 * past the actions and the models.
 */

beforeEach(function () {
    $this->community = communityWithMembers()['community'];
    $this->other = communityWithMembers()['community'];
    $this->program = Program::factory()->create(['community_id' => $this->community->id]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
});

/**
 * A page of the community, in a space of its own
 */
function programTablesPage(Community $community): Page
{
    return Page::factory()->inSpace(Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => 'pages']))->create();
}

/**
 * A target of each kind, in a space of its own in the community
 */
function programTablesTarget(string $kind, Community $community): Model
{
    $space = fn (string $type): Space => Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => $type]);

    return match ($kind) {
        'page' => programTablesPage($community),
        'space' => $space('chat'),
        'event' => Event::factory()->inSpace($space('events'))->create(),
        'resource' => CommunityResource::factory()->create(['space_id' => $space('resources')->id]),
    };
}

/**
 * The column of the target of each kind, with its table
 */
const PROGRAM_TARGET_COLUMNS = ['page' => ['page_id', 'pages'], 'space' => ['space_id', 'spaces'], 'event' => ['event_id', 'events'], 'resource' => ['community_resource_id', 'community_resources']];

/**
 * A row of the table, valid, with these values in place of its own
 *
 * @param  array<string, mixed>  $values
 */
function programTablesInsert(string $table, array $values): int
{
    $row = ['cuid' => fake()->unique()->regexify('[a-z][a-z0-9]{23}'), 'community_id' => test()->community->id, 'position' => 0];
    $row += match ($table) {
        'programs' => ['title' => 'Notes that work', 'slug' => fake()->unique()->slug(3)],
        'program_stages' => ['program_id' => test()->program->id],
        'program_steps' => ['program_id' => test()->program->id, 'program_stage_id' => test()->stage->id, 'kind' => 'page'],
    };

    return DB::table($table)->insertGetId([...$row, ...$values]);
}

/**
 * The name of the constraint that refuses the write; null when the database takes it
 */
function programTablesRefusal(Closure $write): ?string
{
    try {
        // A savepoint: the refusal ends it, and not the transaction of the test
        DB::transaction($write);
    } catch (QueryException $exception) {
        return preg_match('/constraint "([^"]+)"/', $exception->getMessage(), $m) === 1 ? $m[1] : $exception->getMessage();
    }

    return null;
}

test('the database takes a valid row of each table, also in the words of its limits', function (string $table, Closure $values) {
    expect(programTablesRefusal(fn () => programTablesInsert($table, $values->call($this))))->toBeNull();
})->with([
    'a draft with a title only' => ['programs', fn () => []],
    'a published program' => ['programs', fn () => ['state' => 'published', 'outcome' => 'Ten notes', 'published_at' => now()]],
    'an archived program' => ['programs', fn () => ['state' => 'archived', 'outcome' => 'Ten notes', 'published_at' => now()]],
    'a program for groups, with a link' => ['programs', fn () => ['door' => 'groups', 'way_in_name' => 'See what Gold gives you', 'way_in_url' => 'https://example.com/gold']],
    'a stage without words' => ['program_stages', fn () => []],
    'a step to a page' => ['program_steps', fn () => ['page_id' => programTablesPage($this->community)->id]],
    'a step that lost its page' => ['program_steps', fn () => ['page_id' => null]],
    'a step to an address, optional' => ['program_steps', fn () => ['kind' => 'link', 'url' => 'https://example.com', 'title' => 'The video', 'required' => false, 'only_if' => 'Only if you use a tablet', 'minutes' => 1440]],
]);

test('the database refuses a row that breaks a rule', function (string $table, Closure $values, string $constraint) {
    expect(programTablesRefusal(fn () => programTablesInsert($table, $values->call($this))))->toBe($constraint);
})->with([
    'a program with another state' => ['programs', fn () => ['state' => 'hidden', 'outcome' => 'Ten notes', 'published_at' => now()], 'programs_state_check'],
    'a published program without an outcome' => ['programs', fn () => ['state' => 'published', 'published_at' => now()], 'programs_published_check'],
    'a published program without its date' => ['programs', fn () => ['state' => 'published', 'outcome' => 'Ten notes'], 'programs_published_check'],
    'an archived program without an outcome' => ['programs', fn () => ['state' => 'archived', 'published_at' => now()], 'programs_published_check'],
    'a program with another door' => ['programs', fn () => ['door' => 'everyone'], 'programs_door_check'],
    'a link of the door without its address' => ['programs', fn () => ['way_in_name' => 'See what Gold gives you'], 'programs_way_in_check'],
    'a link of the door without its words' => ['programs', fn () => ['way_in_url' => 'https://example.com/gold'], 'programs_way_in_check'],
    'two programs of a community with one slug' => ['programs', fn () => ['slug' => $this->program->slug], 'programs_community_id_slug_unique'],
    'a program of no community' => ['programs', fn () => ['community_id' => 0], 'programs_community_id_foreign'],
    'a stage of a program of another community' => ['program_stages', fn () => ['community_id' => $this->other->id], 'program_stages_program_id_community_id_foreign'],
    'a step of a program of another community' => ['program_steps', fn () => ['community_id' => $this->other->id], 'program_steps_program_id_community_id_foreign'],
    'a step in a stage of another program' => ['program_steps', fn () => ['program_stage_id' => ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => $this->community->id]))->create()->id], 'program_steps_program_stage_id_program_id_foreign'],
    'a step to a page of another community' => ['program_steps', fn () => ['page_id' => programTablesPage($this->other)->id], 'program_steps_page_id_community_id_foreign'],
    'one page twice in a program' => ['program_steps', fn () => ['page_id' => ProgramStep::factory()->inStage($this->stage)->toPage(programTablesPage($this->community))->create()->page_id], 'program_steps_program_id_page_id_unique'],
    'a step of another kind' => ['program_steps', fn () => ['kind' => 'member'], 'program_steps_kind_check'],
    'an address with a page' => ['program_steps', fn () => ['kind' => 'link', 'url' => 'https://example.com', 'title' => 'The video', 'page_id' => programTablesPage($this->community)->id], 'program_steps_page_check'],
    'a page with an address' => ['program_steps', fn () => ['url' => 'https://example.com'], 'program_steps_url_check'],
    'a link without its address' => ['program_steps', fn () => ['kind' => 'link', 'title' => 'The video'], 'program_steps_url_check'],
    'a link without a title' => ['program_steps', fn () => ['kind' => 'link', 'url' => 'https://example.com'], 'program_steps_link_title_check'],
    'no minute' => ['program_steps', fn () => ['minutes' => 0], 'program_steps_minutes_check'],
    'more minutes than a day' => ['program_steps', fn () => ['minutes' => 1441], 'program_steps_minutes_check'],
    'a required step with an "only if" line' => ['program_steps', fn () => ['only_if' => 'Only if you use a tablet'], 'program_steps_only_if_check'],
]);

test('the door holds a group of the same community, once', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    $foreign = AccessGroup::query()->create(['community_id' => $this->other->id, 'name' => 'Gold']);
    $insert = fn (AccessGroup $group, Community $community): bool => DB::table('access_group_program')->insert(['community_id' => $community->id, 'program_id' => $this->program->id, 'access_group_id' => $group->id]);

    expect(programTablesRefusal(fn () => $insert($foreign, $this->community)))->toBe('access_group_program_access_group_id_community_id_foreign')
        ->and(programTablesRefusal(fn () => $insert($foreign, $this->other)))->toBe('access_group_program_program_id_community_id_foreign')
        ->and(programTablesRefusal(fn () => $insert($group, $this->community)))->toBeNull()
        ->and(programTablesRefusal(fn () => $insert($group, $this->community)))->toBe('access_group_program_program_id_access_group_id_unique');
});

test('a deleted group leaves the door, and a deleted program leaves its groups', function () {
    [$gold, $silver] = array_map(fn (string $name) => AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => $name]), ['Gold', 'Silver']);
    $program = Program::factory()->forGroups($gold, $silver)->create(['community_id' => $this->community->id]);

    DB::table('access_groups')->where('id', $gold->id)->delete();
    expect($program->refresh()->accessGroups->modelKeys())->toBe([$silver->id])
        ->and($program->door->value)->toBe('groups');

    DB::table('programs')->where('id', $program->id)->delete();
    expect(DB::table('access_group_program')->count())->toBe(0)
        ->and($silver->fresh())->not->toBeNull();
});

test('a cuid is unique in each table', function (string $table) {
    programTablesInsert($table, ['cuid' => 'abcdefghijklmnopqrstuvwx']);

    expect(programTablesRefusal(fn () => programTablesInsert($table, ['cuid' => 'abcdefghijklmnopqrstuvwx'])))->toBe($table.'_cuid_unique');
})->with(['programs', 'program_stages', 'program_steps']);

test('the keys that later tables point at are unique with the community and with the program', function () {
    $indexes = DB::table('pg_indexes')->whereIn('tablename', ['access_groups', 'pages', 'spaces', 'events', 'community_resources', 'programs', 'program_stages', 'program_steps'])->where('indexdef', 'like', 'CREATE UNIQUE%')->pluck('indexname')->all();

    expect($indexes)->toContain('access_groups_id_community_id_unique', 'pages_id_community_id_unique', 'spaces_id_community_id_unique', 'events_id_community_id_unique', 'community_resources_id_community_id_unique', 'programs_id_community_id_unique', 'program_stages_id_program_id_unique', 'program_stages_id_community_id_unique', 'program_steps_id_program_id_unique', 'program_steps_id_community_id_unique');
});

test('a deleted page leaves its step, with its words, its place and its community', function (string $way) {
    $page = programTablesPage($this->community);
    $step = ProgramStep::factory()->inStage($this->stage)->toPage($page)->create(['title' => 'Read the guide', 'position' => 4]);

    // The database does it by itself: no model event of a page runs here
    DB::table($way === 'the page' ? 'pages' : 'spaces')->where('id', $way === 'the page' ? $page->id : $page->space_id)->delete();

    expect((array) DB::table('program_steps')->where('id', $step->id)->first(['page_id', 'kind', 'title', 'position', 'community_id', 'program_id']))
        ->toBe(['page_id' => null, 'kind' => 'page', 'title' => 'Read the guide', 'position' => 4, 'community_id' => $this->community->id, 'program_id' => $this->program->id]);
})->with(['the page', 'its space']);

test('a stage takes its steps with it, a program its stages, and a community its programs', function () {
    $page = programTablesPage($this->community);
    ProgramStep::factory()->inStage($this->stage)->toPage($page)->create();
    ProgramStep::factory()->inStage($this->stage)->create();
    $second = ProgramStage::factory()->ofProgram($this->program)->create(['position' => 1]);
    ProgramStep::factory()->inStage($second)->create();
    $kept = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => $this->other->id]))->create())->create();
    $counts = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), ['programs', 'program_stages', 'program_steps']);
    expect($counts())->toBe([2, 3, 4]);

    DB::table('program_stages')->where('id', $this->stage->id)->delete();
    expect($counts())->toBe([2, 2, 2]);

    DB::table('programs')->where('id', $this->program->id)->delete();
    expect($counts())->toBe([1, 1, 1])
        ->and(Page::query()->whereKey($page->id)->exists())->toBeTrue();

    DB::table('communities')->where('id', $this->community->id)->delete();
    expect($counts())->toBe([1, 1, 1])
        ->and(ProgramStep::query()->sole()->id)->toBe($kept->id);

    DB::table('communities')->where('id', $this->other->id)->delete();
    expect($counts())->toBe([0, 0, 0]);
});

test('a slug is unique in its community, short enough for its number, and never empty', function (string $title, string $slug, string $next) {
    $slugOf = fn (Community $community): string => Program::factory()->create(['community_id' => $community->id, 'title' => $title])->slug;

    expect([$slugOf($this->community), $slugOf($this->community), $slugOf($this->other)])->toBe([$slug, $next, $slug]);
})->with([
    'words' => ['Notes that work', 'notes-that-work', 'notes-that-work-2'],
    'letters that become longer' => [str_repeat('ß', 100), str_repeat('s', 120), str_repeat('s', 120).'-2'],
    'signs only' => ['🎉🎉🎉', 'program', 'program-2'],
]);

test('a start and a mark hold what the design says, whatever the code does (#1864)', function (Closure $write, ?string $constraint) {
    $user = $this->community->users()->firstOrFail();
    $step = programTablesInsert('program_steps', ['kind' => 'link', 'url' => 'https://example.com', 'title' => 'The video']);
    $page = programTablesPage($this->community);
    $mine = ['user_id' => $user->id, 'community_id' => $this->community->id];
    $start = [...$mine, 'program_id' => $this->program->id, 'started_at' => now(), 'last_activity_at' => now()];
    $mark = [...$mine, 'marked_at' => now()];
    DB::table('program_enrolments')->insert($start);
    DB::table('program_marks')->insert([[...$mark, 'page_id' => $page->id, 'program_step_id' => null], [...$mark, 'page_id' => null, 'program_step_id' => $step]]);
    $otherProgram = Program::factory()->create(['community_id' => $this->community->id]);

    [$table, $row] = $write($start, $mark, $page->id, $step, $otherProgram, $this->other);
    expect(programTablesRefusal(fn () => DB::table($table)->insert($row)))->toBe($constraint);
})->with([
    'one start of a person and a program' => [fn (array $start) => ['program_enrolments', $start], 'program_enrolments_user_id_program_id_unique'],
    'a start in the community of the program' => [fn (array $start, array $mark, int $page, int $step, Program $program, Community $other) => ['program_enrolments', [...$start, 'program_id' => $program->id, 'community_id' => $other->id]], 'program_enrolments_program_id_community_id_foreign'],
    'the last step is of the same program' => [fn (array $start, array $mark, int $page, int $step, Program $program) => ['program_enrolments', [...$start, 'program_id' => $program->id, 'last_step_id' => $step]], 'program_enrolments_last_step_id_program_id_foreign'],
    'one mark of a page' => [fn (array $start, array $mark, int $page) => ['program_marks', [...$mark, 'page_id' => $page]], 'program_marks_user_id_page_id_unique'],
    'one mark of a step' => [fn (array $start, array $mark, int $page, int $step) => ['program_marks', [...$mark, 'program_step_id' => $step]], 'program_marks_user_id_program_step_id_unique'],
    'a mark of something' => [fn (array $start, array $mark) => ['program_marks', $mark], 'program_marks_item_check'],
    'a mark of one thing' => [fn (array $start, array $mark, int $page, int $step) => ['program_marks', [...$mark, 'page_id' => $page, 'program_step_id' => $step]], 'program_marks_item_check'],
]);

test('a deleted page, program, person or community takes the starts and the marks with it (#1864)', function (string $what, int $starts, int $marks) {
    $user = $this->community->users()->firstOrFail();
    $step = programTablesInsert('program_steps', ['kind' => 'link', 'url' => 'https://example.com', 'title' => 'The video']);
    $page = programTablesPage($this->community);
    $mine = ['user_id' => $user->id, 'community_id' => $this->community->id];
    DB::table('program_enrolments')->insert([...$mine, 'program_id' => $this->program->id, 'started_at' => now(), 'last_activity_at' => now(), 'last_step_id' => $step]);
    DB::table('program_marks')->insert([[...$mine, 'marked_at' => now(), 'page_id' => $page->id, 'program_step_id' => null], [...$mine, 'marked_at' => now(), 'page_id' => null, 'program_step_id' => $step]]);

    match ($what) {
        'page' => DB::table('pages')->where('id', $page->id)->delete(),
        'step' => DB::table('program_steps')->where('id', $step)->delete(),
        'program' => DB::table('programs')->where('id', $this->program->id)->delete(),
        'person' => DB::table('users')->where('id', $user->id)->delete(),
        'community' => DB::table('communities')->where('id', $this->community->id)->delete(),
    };

    expect(DB::table('program_enrolments')->count())->toBe($starts)->and(DB::table('program_marks')->count())->toBe($marks);
})->with([['page', 1, 1], ['step', 1, 1], ['program', 0, 1], ['person', 0, 0], ['community', 0, 0]]);

test('a step of each kind points at one target of its community, once in a program (#1865)', function (string $kind) {
    [$column, $table] = PROGRAM_TARGET_COLUMNS[$kind];
    $target = programTablesTarget($kind, $this->community);
    $insert = fn (array $values): ?string => programTablesRefusal(fn () => programTablesInsert('program_steps', ['kind' => $kind, ...$values]));

    expect($insert([$column => $target->id]))->toBeNull()
        ->and($insert([$column => null]))->toBeNull()
        ->and($insert([$column => $target->id]))->toBe("program_steps_program_id_{$column}_unique")
        ->and($insert([$column => programTablesTarget($kind, $this->other)->id]))->toBe("program_steps_{$column}_community_id_foreign")
        ->and($insert([$column => programTablesTarget($kind, $this->community)->id, 'url' => 'https://example.com']))->toBe('program_steps_url_check');

    // Each column is of one kind, so a step has one target at most
    foreach (array_diff_key(PROGRAM_TARGET_COLUMNS, [$kind => true]) as $other => [$otherColumn]) {
        $check = $other === 'page' ? 'program_steps_page_check' : "program_steps_{$otherColumn}_check";
        expect($insert([$otherColumn => programTablesTarget($other, $this->community)->id]))->toBe($check);
    }

    // The database does it by itself: the step stays, without its target
    DB::table($table)->where('id', $target->id)->delete();
    $left = (array) DB::table('program_steps')->where('kind', $kind)->orderBy('id')->first(array_column(PROGRAM_TARGET_COLUMNS, 0));
    expect($left)->toBe(['page_id' => null, 'space_id' => null, 'event_id' => null, 'community_resource_id' => null])
        ->and(DB::table('program_steps')->where('community_id', $this->community->id)->count())->toBe(2);
})->with(array_keys(PROGRAM_TARGET_COLUMNS));

test('a program comes after another one of its community, once and never after itself (#1868)', function () {
    $make = fn (Community $community): int => Program::factory()->create(['community_id' => $community->id])->id;
    $next = $make($this->community);
    $insert = fn (array $values): ?string => programTablesRefusal(fn () => DB::table('program_links')->insert(['community_id' => $this->community->id, 'program_id' => $this->program->id, 'position' => 0, 'for_whom' => 'For you', ...$values]));

    expect($insert(['next_program_id' => $next]))->toBeNull()
        ->and($insert(['next_program_id' => $next]))->toBe('program_links_program_id_next_program_id_unique')
        ->and($insert(['next_program_id' => $this->program->id]))->toBe('program_links_itself_check')
        ->and($insert(['next_program_id' => $make($this->other)]))->toBe('program_links_next_program_id_community_id_foreign')
        ->and($insert(['next_program_id' => $make($this->other), 'community_id' => $this->other->id]))->toBe('program_links_program_id_community_id_foreign')
        ->and($insert(['program_id' => $next, 'next_program_id' => $this->program->id]))->toBeNull();

    DB::table('programs')->where('id', $next)->delete();
    expect(DB::table('program_links')->count())->toBe(0);
});

test('a mark is of one item of the community, once for a person, and goes with the item (#1865)', function (string $kind) {
    $user = $this->community->users()->firstOrFail();
    [$column, $table] = [...PROGRAM_TARGET_COLUMNS, 'stage' => ['program_stage_id', 'program_stages']][$kind];
    $make = fn (Community $community): int => $kind === 'stage'
        ? ProgramStage::factory()->ofProgram(Program::factory()->create(['community_id' => $community->id]))->create()->id
        : programTablesTarget($kind, $community)->id;
    $item = $make($this->community);
    $insert = fn (array $values): ?string => programTablesRefusal(fn () => DB::table('program_marks')->insert(['user_id' => $user->id, 'community_id' => $this->community->id, 'marked_at' => now(), ...$values]));

    expect($insert([$column => $item]))->toBeNull()
        ->and($insert([$column => $item]))->toBe("program_marks_user_id_{$column}_unique")
        ->and($insert([$column => $make($this->other)]))->toBe("program_marks_{$column}_community_id_foreign")
        ->and($insert([$column => $make($this->community), 'program_step_id' => programTablesInsert('program_steps', ['kind' => 'link', 'url' => 'https://example.com', 'title' => 'The video'])]))->toBe('program_marks_item_check');

    DB::table($table)->where('id', $item)->delete();
    expect(DB::table('program_marks')->count())->toBe(0);
})->with([...array_keys(PROGRAM_TARGET_COLUMNS), 'stage']);

test('the lesson that was open last is of the community, and a deleted one leaves the start (#1865)', function () {
    $user = $this->community->users()->firstOrFail();
    $start = ['user_id' => $user->id, 'community_id' => $this->community->id, 'program_id' => $this->program->id, 'started_at' => now(), 'last_activity_at' => now()];
    $lesson = programTablesPage($this->community);

    expect(programTablesRefusal(fn () => DB::table('program_enrolments')->insert([...$start, 'last_page_id' => programTablesPage($this->other)->id])))->toBe('program_enrolments_last_page_id_community_id_foreign')
        ->and(programTablesRefusal(fn () => DB::table('program_enrolments')->insert([...$start, 'last_page_id' => $lesson->id])))->toBeNull();

    DB::table('pages')->where('id', $lesson->id)->delete();
    expect(DB::table('program_enrolments')->sole())->last_page_id->toBeNull()->program_id->toBe($this->program->id);
});

test('the names of the link change with their values, up and down (#1915)', function () {
    $shape = static fn (): array => [
        array_map(static fn (object $row): string => implode(' | ', (array) $row), DB::select("SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'programs'::regclass ORDER BY 1")),
        array_map(static fn (object $row): string => implode(' | ', (array) $row), DB::select("SELECT column_name, data_type, character_maximum_length, is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'programs' ORDER BY 1")),
    ];
    $link = ['See what Gold gives you', 'https://example.com/gold'];
    $id = programTablesInsert('programs', ['door' => 'groups', 'way_in_name' => $link[0], 'way_in_url' => $link[1]]);
    $values = static fn (int $id, string $name, string $url): array => array_values((array) DB::table('programs')->where('id', $id)->first([$name, $url]));
    $before = $shape();
    expect(implode(' ', $before[1]))->not->toContain('offer');

    $migration = require base_path('database/migrations/2026_12_30_100000_name_the_link_of_a_program.php');
    $migration->down();
    expect($values($id, 'offer_name', 'offer_url'))->toBe($link)
        ->and($values($this->program->id, 'offer_name', 'offer_url'))->toBe([null, null])
        ->and(programTablesRefusal(fn () => programTablesInsert('programs', ['offer_name' => $link[0]])))->toBe('programs_offer_check');
    $migration->up();
    expect($values($id, 'way_in_name', 'way_in_url'))->toBe($link)
        ->and($values($this->program->id, 'way_in_name', 'way_in_url'))->toBe([null, null])
        ->and($shape())->toBe($before);
});
