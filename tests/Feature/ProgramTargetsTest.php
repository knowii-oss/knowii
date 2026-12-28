<?php

use App\Actions\Programs\SaveProgramPath;
use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiResourceType;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ResourceCapture;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * What a person can add to a program (#1863, #1865, ADR 0085): rule 4 of the design, a manager adds only what they read. The picker
 * and the save of a path give the same answer.
 */

const TARGET_SECRET = 'QUOKKA';

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->guides = targetSpace(['name' => 'Guides', 'type' => KnowiiSpaceType::Pages]);
    $this->course = targetSpace(['name' => 'Better notes', 'type' => KnowiiSpaceType::Course, 'emoji' => null]);
});

/**
 * @param  array<string, mixed>  $values
 */
function targetSpace(array $values = []): Space
{
    return Space::factory()->inGroup(test()->group)->create(['visibility' => KnowiiSpaceVisibility::Members, ...$values]);
}

/**
 * @param  array<string, mixed>  $values
 */
function targetPage(Space $space, string $title, array $values = []): Page
{
    return Page::factory()->inSpace($space)->create(['title' => $title, 'video_url' => null, 'position' => Page::query()->count(), ...$values]);
}

/**
 * @param  array<string, string>  $query
 */
function targetCall(string $role, string $rest = '', array $query = [], ?Community $community = null): TestResponse
{
    app('auth')->forgetGuards();
    if ($role !== 'visitor') {
        test()->actingAs(User::findOrFail(test()->c[$role]->id), 'sanctum');
    }
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_TARGETS, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]).$rest;

    return test()->getJson($path.($query === [] ? '' : '?'.http_build_query($query)));
}

/**
 * The titles of an answer: the courses, then the pages
 *
 * @return list<string>
 */
function targetTitles(string $role, ?string $search = null): array
{
    $data = targetCall($role, query: $search === null ? [] : ['search' => $search])->assertOk()->json('data');

    return [...array_column($data['courses'], 'name'), ...array_column($data['pages'], 'title')];
}

function targetQueries(Closure $call): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $call();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

test('a search finds the courses, the lessons and the pages by a part of their title, and not the section headings', function () {
    // Before the lesson by the alphabet, and after it in the answer
    $page = targetPage($this->guides, 'A page of notes');
    $lesson = targetPage($this->course, 'Notes on a busy day');
    targetPage($this->course, 'Notes, the section', ['kind' => KnowiiPageKind::Section]);
    targetPage($this->guides, 'The words that we use', ['body' => 'All about notes']);

    $data = targetCall('owner', query: ['search' => 'NOTES'])->assertOk()->json('data');

    expect($data['courses'])->toBe([['cuid' => $this->course->cuid, 'slug' => $this->course->slug, 'name' => 'Better notes', 'emoji' => '', 'lessons_count' => 1, 'minutes' => 1, 'page_access' => ['access' => 'members', 'space_name' => 'Better notes']]])
        // The title that starts with the text comes first
        ->and(array_column($data['pages'], 'cuid'))->toBe([$lesson->cuid, $page->cuid])
        ->and($data['pages'][0])->toEqual([
            'type' => 'lesson', 'cuid' => $lesson->cuid, 'slug' => $lesson->slug, 'title' => 'Notes on a busy day', 'minutes' => 1,
            'space' => ['cuid' => $this->course->cuid, 'slug' => $this->course->slug, 'name' => 'Better notes'],
            'page_access' => ['access' => 'members', 'space_name' => 'Better notes', 'can_set_free_preview' => false],
        ])
        ->and($data['pages'][1]['type'])->toBe('page');
});

test('without a text: the courses, and the pages outside the courses that changed last', function (?string $search) {
    targetPage($this->course, 'A lesson');
    targetPage($this->guides, 'Old', ['updated_at' => now()->subDay()]);
    targetPage($this->guides, 'New');

    expect(targetTitles('owner', $search))->toBe(['Better notes', 'New', 'Old']);
})->with([null, '', '   ']);

test('the pages that changed at the same time keep one order, the one that is there the longest first', function () {
    $second = targetPage($this->guides, 'Second', ['updated_at' => '2026-01-01 10:00:00']);
    targetPage($this->guides, 'Third', ['updated_at' => '2026-01-01 10:00:00']);
    // The last row of the table has the first id: the order does not come from the place of the rows
    $first = targetPage($this->guides, 'First', ['updated_at' => '2026-01-01 10:00:00']);
    DB::table('pages')->where('id', $first->id)->update(['id' => $second->id - 1_000_000]);

    expect(targetTitles('owner'))->toBe(['Better notes', 'First', 'Second', 'Third']);
});

test('a manager finds only what they read, and the save of a path gives the same answer (rule 4)', function (KnowiiSpaceType $type) {
    $hidden = targetSpace(['name' => 'Notes '.TARGET_SECRET, 'type' => $type, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    $page = targetPage($hidden, 'Notes of '.TARGET_SECRET);
    $other = targetPage(targetSpace(['community_id' => Community::factory()->create()->id, 'type' => $type]), 'Notes of '.TARGET_SECRET);

    // The owner reads every space of the community: the other community stays out
    expect(targetTitles('owner', TARGET_SECRET))->toBe($type === KnowiiSpaceType::Course ? ['Notes '.TARGET_SECRET, 'Notes of '.TARGET_SECRET] : ['Notes of '.TARGET_SECRET]);

    foreach ([TARGET_SECRET, 'notes', null] as $search) {
        $answer = targetCall('moderator', query: $search === null ? [] : ['search' => $search])->assertOk()->getContent();
        expect($answer)->not->toContain(TARGET_SECRET)->not->toContain($hidden->cuid)->not->toContain($hidden->slug);
    }

    $program = Program::factory()->create(['community_id' => $this->community->id]);
    foreach ([$page->cuid, $other->cuid, 'tz4a98xxat96iws9zmbrgj3a'] as $cuid) {
        app('auth')->forgetGuards();
        $this->actingAs(User::findOrFail($this->c['moderator']->id), 'sanctum')
            ->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]), ['stages' => [['steps' => [['target' => ['type' => 'page', 'cuid' => $cuid]]]]]])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['stages.0.steps.0.target' => [SaveProgramPath::NO_SUCH_TARGET]]);
    }
})->with([KnowiiSpaceType::Pages, KnowiiSpaceType::Course]);

test('a course comes with its sections and its lessons, in their order', function () {
    $lesson = fn (string $title, array $values = []): Page => targetPage($this->course, $title, $values);
    $lesson('Welcome', ['position' => 0]);
    $lesson('Start', ['kind' => KnowiiPageKind::Section, 'position' => 1]);
    $lesson('Second', ['position' => 3]);
    $lesson('First', ['position' => 2]);
    $lesson('Empty', ['kind' => KnowiiPageKind::Section, 'position' => 4]);
    $lesson('The end', ['kind' => KnowiiPageKind::Section, 'position' => 5]);
    $lesson('Last', ['position' => 6]);

    $data = targetCall('owner', '/course/'.$this->course->cuid)->assertOk()->json('data');

    expect($data['lessons_count'])->toBe(4)
        ->and(array_map(fn (array $section): array => [$section['title'], array_column($section['lessons'], 'title')], $data['sections']))
        ->toBe([[null, ['Welcome']], ['Start', ['First', 'Second']], ['The end', ['Last']]]);
});

test('a course that the manager does not read answers as one that does not exist, with the same queries', function () {
    $hidden = targetSpace(['name' => TARGET_SECRET, 'type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    targetPage($hidden, TARGET_SECRET);
    $elsewhere = targetSpace(['community_id' => Community::factory()->create()->id, 'type' => KnowiiSpaceType::Course]);

    $answer = fn (string $cuid): string => str_replace($cuid, 'CUID', (string) targetCall('moderator', '/course/'.$cuid)->assertNotFound()->getContent());
    $unknown = 'tz4a98xxat96iws9zmbrgj3a';
    $queries = targetQueries(fn () => $answer($unknown));
    foreach ([$hidden->cuid, $elsewhere->cuid, $this->guides->cuid] as $cuid) {
        expect($answer($cuid))->toBe($answer($unknown))
            ->and(targetQueries(fn () => $answer($cuid)))->toBe($queries);
    }

    targetCall('owner', '/course/'.$hidden->cuid)->assertOk();
});

test('an address of the community gives its page, its lesson or its course', function () {
    $page = targetPage($this->guides, 'The guide');
    $lesson = targetPage($this->course, 'The lesson');
    $section = targetPage($this->course, 'The section', ['kind' => KnowiiPageKind::Section]);
    $chat = targetSpace(['name' => 'Talk', 'type' => KnowiiSpaceType::Chat]);
    $at = fn (string $space, ?string $page = null): TestResponse => targetCall('moderator', '/at', ['space' => $space, ...($page === null ? [] : ['page' => $page])]);

    expect($at($this->guides->slug, $page->slug)->assertOk()->json('data.pages.0'))->toMatchArray(['type' => 'page', 'cuid' => $page->cuid, 'minutes' => 1])
        ->and($at($this->course->slug, $lesson->slug)->assertOk()->json('data.pages.0'))->toMatchArray(['type' => 'lesson', 'cuid' => $lesson->cuid])
        ->and($at($this->course->slug)->assertOk()->json('data'))->toBe(['courses' => [['cuid' => $this->course->cuid, 'slug' => $this->course->slug, 'name' => 'Better notes', 'emoji' => '', 'lessons_count' => 1, 'minutes' => 1, 'page_access' => ['access' => 'members', 'space_name' => 'Better notes']]], 'pages' => [], 'events' => [], 'resources' => [], 'spaces' => []]);
    // Another space is a step as a whole (#1865), but not a link space: its address is
    foreach ([$this->guides, $chat] as $space) {
        expect($at($space->slug)->assertOk()->json('data.spaces.*.cuid'))->toBe([$space->cuid]);
    }
    $at(targetSpace(['name' => 'Elsewhere', 'type' => KnowiiSpaceType::Link, 'url' => 'https://example.com'])->slug)->assertNotFound();
    $at($this->course->slug, (string) $section->slug)->assertNotFound();
    $at($this->guides->slug, $lesson->slug)->assertNotFound();
    targetCall('moderator', '/at')->assertNotFound();
    targetCall('moderator', '/at?space[]=x&page[]=y')->assertNotFound();
});

test('an address that the manager cannot open answers as an address of nothing, with the same queries', function () {
    $hidden = targetSpace(['name' => TARGET_SECRET, 'type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]);
    $lesson = targetPage($hidden, TARGET_SECRET);
    $elsewhere = targetSpace(['name' => 'Elsewhere', 'community_id' => Community::factory()->create()->id, 'type' => KnowiiSpaceType::Course]);
    $talk = targetSpace(['name' => 'Secret talk', 'type' => KnowiiSpaceType::Chat, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $answer = fn (array $query): string => (string) targetCall('moderator', '/at', $query)->assertNotFound()->getContent();

    foreach ([[$hidden->slug, $lesson->slug], [$elsewhere->slug, null], [$hidden->slug, null], [$talk->slug, null]] as [$space, $page]) {
        $rest = $page === null ? [] : ['page' => $page];
        $nothing = ['space' => 'no-such-space', ...($page === null ? [] : ['page' => 'no-such-page'])];
        $queries = targetQueries(fn () => $answer($nothing));
        expect($answer(['space' => $space, ...$rest]))->toBe($answer($nothing))
            ->and(targetQueries(fn () => $answer(['space' => $space, ...$rest])))->toBe($queries);
    }
    targetCall('owner', '/at', ['space' => $hidden->slug, 'page' => $lesson->slug])->assertOk();
});

test('the picker is for the people who write the programs', function (string $role, int $status) {
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => $role !== 'moderator']]);

    targetCall($role)->assertStatus($status);
    targetCall($role, '/course/'.$this->course->cuid)->assertStatus($status);
    targetCall($role, '/course/tz4a98xxat96iws9zmbrgj3a')->assertStatus($status === 200 ? 404 : $status);
    targetCall($role, '/at', ['space' => $this->course->slug])->assertStatus($status);
    targetCall($role, '/at', ['space' => 'no-such-space'])->assertStatus($status === 200 ? 404 : $status);
})->with([['owner', 200], ['admin', 200], ['moderator', 403], ['member', 403], ['outsider', 404], ['visitor', 401]]);

test('a personal community has no picker, for its owner too', function () {
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);

    targetCall('owner', community: $personal)->assertNotFound();
});

test('the minutes come from the text, at the rate of a saved article', function (string $body, ?string $video, ?int $minutes) {
    $lesson = targetPage($this->course, 'The lesson', ['body' => $body, 'video_url' => $video]);

    expect(targetCall('owner', query: ['search' => 'lesson'])->json('data.pages.0.minutes'))->toBe($minutes)
        ->and(targetCall('owner', '/course/'.$this->course->cuid)->json('data.sections.0.lessons.0.minutes'))->toBe($minutes);
    if ($minutes !== null && ! str_contains($body, '-') && mb_check_encoding($body, 'ASCII')) {
        expect($minutes)->toBe(ResourceCapture::measure($lesson->body)['reading_time']);
    }
})->with([
    'no text' => ['', null, 1],
    '200 words' => [str_repeat('note ', 200), null, 1],
    '201 words' => [str_repeat('note ', 201), null, 2],
    'the marks of a list and of a heading are no words' => ["## Title\n\n".str_repeat("- note\n", 199), null, 1],
    'a video' => [str_repeat('note ', 900), 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', null],
    'Japanese' => [str_repeat('毎日のノートを書く。', 200), null, null],
    'Thai' => [str_repeat('บันทึกทุกวัน ', 200), null, null],
    'English with some Chinese words' => [str_repeat('note ', 200).'笔记 方法', null, 2],
]);

test('a lesson with a video in its text says no time, and only a text that shows a player to its reader has one', function (string $text, bool $hasVideo) {
    $lesson = targetPage($this->course, 'The lesson', ['body' => str_repeat('note ', 300)."\n\n".$text]);
    $minutes = $hasVideo ? null : 2;

    // What the reader of the lesson gets: the player shows in this block (MarkdownContent.tsx)
    expect((bool) preg_match('/<div [^>]*data-video-embed-url=/', $lesson->body_html ?? ''))->toBe($hasVideo)
        ->and(targetCall('owner', query: ['search' => 'lesson'])->json('data.pages.0.minutes'))->toBe($minutes)
        ->and(targetCall('owner', '/at', ['space' => $this->course->slug, 'page' => $lesson->slug])->json('data.pages.0.minutes'))->toBe($minutes)
        ->and(targetCall('owner', '/course/'.$this->course->cuid)->json('data.sections.0.lessons.0.minutes'))->toBe($minutes)
        // The sum of the course
        ->and(targetCall('owner', '/course/'.$this->course->cuid)->json('data.minutes'))->toBe($minutes)
        ->and(targetCall('owner', query: ['search' => 'Better'])->json('data.courses.0.minutes'))->toBe($minutes);
})->with([
    'a YouTube address alone on its line' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', true],
    'a Vimeo address alone on its line' => ['https://vimeo.com/76979871', true],
    'an address in a list' => ['- https://youtu.be/dQw4w9WgXcQ', true],
    'an address in a sentence' => ['See https://www.youtube.com/watch?v=dQw4w9WgXcQ for more', false],
    'a link with its own words' => ['[The film](https://www.youtube.com/watch?v=dQw4w9WgXcQ)', false],
    'an address in a code block' => ["```\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n```", false],
    'the HTML of a player that the person typed' => ['<div class="video-embed not-prose" data-video-embed-url="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"></div>', false],
    'the same HTML in a code block' => ["```\n<div class=\"video-embed not-prose\" data-video-provider=\"youtube\"></div>\n```", false],
    'another site' => ['https://example.com/watch?v=dQw4w9WgXcQ', false],
]);

test('the text of a search is text: no sign has a meaning, and any text gets an answer', function (string $search, array $titles) {
    // Fixed dates: a text of nothing is no search, and then the page that changed last is first
    targetPage($this->guides, '100% done', ['updated_at' => '2026-01-01 10:00:00']);
    targetPage($this->guides, 'A_line', ['updated_at' => '2026-01-02 10:00:00']);
    targetPage($this->guides, 'A line', ['updated_at' => '2026-01-03 10:00:00']);

    expect(targetTitles('owner', $search))->toBe($titles);
})->with([
    'a percent sign' => ['0%', ['100% done']],
    'an underscore' => ['a_', ['A_line']],
    'a backslash' => ['\\', []],
    'a null byte' => ["\0", ['Better notes', 'A line', 'A_line', '100% done']],
    'a byte that is no text' => ["\xff", []],
    'a very long text' => [str_repeat('é', 5000), []],
]);

test('a search that is not a text is no search', function () {
    targetCall('owner', '?search[]=x')->assertOk();
});

test('one answer holds 20 items at most, with 8 courses at most, and the ones that it does not hold cost no query', function () {
    // The events bring their replays, with one query for all of them (#1936)
    Event::factory()->inSpace(targetSpace(['name' => 'Calendar of notes', 'type' => KnowiiSpaceType::Events]))->create(['title' => 'Notes event']);
    $few = targetQueries(fn () => targetCall('moderator', query: ['search' => 'notes']));
    foreach (range(1, 10) as $index) {
        targetPage(targetSpace(['name' => 'Notes course '.$index, 'type' => KnowiiSpaceType::Course]), 'Notes lesson '.$index);
        targetPage(targetSpace(['name' => 'Space '.$index, 'type' => KnowiiSpaceType::Pages]), 'Notes page '.$index);
        targetPage($this->guides, 'Notes guide '.$index);
        Event::factory()->inSpace(targetSpace(['name' => 'Notes calendar '.$index, 'type' => KnowiiSpaceType::Events]))->create(['title' => 'Notes event '.$index]);
        CommunityResource::factory()->create(['space_id' => targetSpace(['name' => 'Notes library '.$index, 'type' => KnowiiSpaceType::Resources])->id, 'name' => 'Notes resource '.$index]);
    }
    $many = 0;
    $data = [];
    $many = targetQueries(function () use (&$data) {
        $data = targetCall('moderator', query: ['search' => 'notes'])->json('data');
    });

    expect(count($data['courses']))->toBe(Constants::MAX_PROGRAM_TARGET_COURSES)
        ->and(count($data['courses']) + count($data['pages']))->toBe(Constants::MAX_PROGRAM_TARGETS)
        ->and($many)->toBe($few);

    // The search alone, on top of what each request of the API reads: the person, the community and the right
    $base = targetQueries(fn () => targetCall('moderator', '/course/'.str_repeat('a', 24)));
    expect($many)->toBeLessThanOrEqual($base + 6)->toBeLessThanOrEqual(16);
});

// ---------------------------------------------------------------------------------------------------------------------
// Events, resources and whole spaces (#1865)

/**
 * @param  array<string, mixed>  $values
 */
function targetEvent(Space $space, string $title, array $values = []): Event
{
    return Event::factory()->inSpace($space)->hostedBy(test()->c['owner'])->create(['title' => $title, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(90), ...$values]);
}

test('a search finds the events, the resources and the spaces too, each with what the picker shows of it', function () {
    $calendar = targetSpace(['name' => 'Calendar', 'type' => KnowiiSpaceType::Events]);
    $library = targetSpace(['name' => 'Library', 'type' => KnowiiSpaceType::Resources]);
    $talk = targetSpace(['name' => 'Notes talk', 'type' => KnowiiSpaceType::Chat]);
    targetSpace(['name' => 'Notes elsewhere', 'type' => KnowiiSpaceType::Link, 'url' => 'https://example.com']);
    $event = targetEvent($calendar, 'Notes hour');
    targetEvent($calendar, 'Notes that will not be', ['state' => KnowiiEventState::Cancelled]);
    $saved = CommunityResource::factory()->create(['space_id' => $library->id, 'name' => 'How to take notes', 'type' => KnowiiResourceType::Book]);
    ResourceCapture::factory()->create(['community_resource_id' => $saved->id, 'reading_time' => 12]);
    $bare = CommunityResource::factory()->create(['space_id' => $library->id, 'name' => 'Notes without a copy']);

    $data = targetCall('owner', query: ['search' => 'notes'])->assertOk()->json('data');
    $in = static fn (Space $space): array => ['cuid' => $space->cuid, 'slug' => $space->slug, 'name' => $space->name];

    expect($data['events'])->toEqual([['type' => 'event', 'cuid' => $event->cuid, 'slug' => $event->slug, 'title' => 'Notes hour', 'minutes' => 90, 'space' => $in($calendar),
        'event' => ['starts_at' => $event->starts_at->toJSON(), 'ends_at' => $event->ends_at->toJSON(), 'state' => 'published', 'has_replay' => false, 'replay' => 'absent'], 'page_access' => ['access' => 'members', 'space_name' => 'Calendar']]])
        ->and($data['resources'])->toEqual([
            ['type' => 'resource', 'cuid' => $bare->cuid, 'slug' => $bare->slug, 'title' => 'Notes without a copy', 'minutes' => null, 'space' => $in($library), 'resource_type' => 'article', 'page_access' => ['access' => 'members', 'space_name' => 'Library']],
            ['type' => 'resource', 'cuid' => $saved->cuid, 'slug' => $saved->slug, 'title' => 'How to take notes', 'minutes' => 12, 'space' => $in($library), 'resource_type' => 'book', 'page_access' => ['access' => 'members', 'space_name' => 'Library']],
        ])
        ->and($data['spaces'])->toEqual([['type' => 'space', 'cuid' => $talk->cuid, 'slug' => $talk->slug, 'title' => 'Notes talk', 'minutes' => null, 'space' => $in($talk), 'space_type' => 'chat', 'page_access' => ['access' => 'members', 'space_name' => 'Notes talk']]]);

    $at = fn (array $query): array => array_filter(targetCall('owner', '/at', $query)->assertOk()->json('data'));
    expect($at(['space' => $calendar->slug, 'event' => $event->slug]))->toBe(['events' => $data['events']])
        ->and($at(['space' => $library->slug, 'resource' => $bare->slug]))->toBe(['resources' => [$data['resources'][0]]])
        ->and($at(['space' => $talk->slug]))->toBe(['spaces' => $data['spaces']]);
    targetCall('owner', '/at', ['space' => $library->slug, 'event' => $event->slug])->assertNotFound();
});

test('an event of a day at most gives its minutes, a longer one gives none', function (int $minutes, ?int $given) {
    targetEvent(targetSpace(['name' => 'Calendar', 'type' => KnowiiSpaceType::Events]), 'Notes camp', ['starts_at' => now()->startOfHour(), 'ends_at' => now()->startOfHour()->addMinutes($minutes)]);

    expect(targetCall('owner', query: ['search' => 'camp'])->json('data.events.0.minutes'))->toBe($given);
})->with([[1440, 1440], [1441, null], [3 * 1440, null]]);

test('without a text the next events come first, then the ones that were last', function () {
    $calendar = targetSpace(['name' => 'Calendar', 'type' => KnowiiSpaceType::Events]);
    foreach (['Next month' => 30, 'Long ago' => -30, 'Tomorrow' => 1, 'Yesterday' => -1] as $title => $days) {
        targetEvent($calendar, $title, ['starts_at' => now()->addDays($days), 'ends_at' => now()->addDays($days)->addHour()]);
    }

    expect(array_column(targetCall('owner')->json('data.events'), 'title'))->toBe(['Tomorrow', 'Next month', 'Yesterday', 'Long ago']);
});

test('the time of a course is the one of its lessons, and none when one of them says none', function () {
    foreach ([200, 350] as $words) {
        targetPage($this->course, 'A lesson', ['body' => str_repeat('note ', $words)]);
    }
    targetPage($this->course, 'A section', ['kind' => KnowiiPageKind::Section]);
    $minutes = fn (): array => [targetCall('owner', query: ['search' => 'Better'])->json('data.courses.0.minutes'), targetCall('owner', '/course/'.$this->course->cuid)->json('data.minutes')];

    expect($minutes())->toBe([3, 3]);
    targetPage($this->course, 'A film', ['video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
    expect($minutes())->toBe([null, null]);
});

test('a manager finds no event, no resource and no space that they do not read, and the save gives the same answer (rule 4)', function (string $kind) {
    $type = ['event' => KnowiiSpaceType::Events, 'resource' => KnowiiSpaceType::Resources, 'space' => KnowiiSpaceType::Discussion, 'course' => KnowiiSpaceType::Course, 'draft' => KnowiiSpaceType::Events][$kind];
    $item = static function (Space $space) use ($kind): Event|CommunityResource|Space {
        return match ($kind) {
            'event' => targetEvent($space, 'Notes '.TARGET_SECRET),
            // A draft of another host, in a space that the moderator reads
            'draft' => targetEvent($space, 'Notes '.TARGET_SECRET, ['state' => KnowiiEventState::Draft]),
            'resource' => CommunityResource::factory()->create(['space_id' => $space->id, 'name' => 'Notes '.TARGET_SECRET]),
            default => $space,
        };
    };
    $isDraft = $kind === 'draft';
    $closed = $item(targetSpace(['name' => $isDraft ? 'Calendar' : 'Notes '.TARGET_SECRET, 'type' => $type, 'visibility' => $isDraft ? KnowiiSpaceVisibility::Members : KnowiiSpaceVisibility::Groups, 'show_locked' => ! $isDraft]));
    $foreign = $item(targetSpace(['name' => 'Notes '.TARGET_SECRET, 'community_id' => Community::factory()->create()->id, 'type' => $type]));

    $list = ['event' => 'events', 'draft' => 'events', 'resource' => 'resources', 'space' => 'spaces', 'course' => 'courses'][$kind];
    expect(array_column(targetCall('owner', query: ['search' => TARGET_SECRET])->json('data.'.$list), 'cuid'))->toBe([$closed->cuid]);
    foreach ([TARGET_SECRET, 'notes', null] as $search) {
        expect(targetCall('moderator', query: $search === null ? [] : ['search' => $search])->assertOk()->getContent())->not->toContain(TARGET_SECRET)->not->toContain($closed->cuid);
    }

    $address = static fn (string $space, string $slug): array => ['space' => $space, ...($kind === 'resource' ? ['resource' => $slug] : (in_array($kind, ['event', 'draft'], true) ? ['event' => $slug] : []))];
    $answer = fn (array $query): string => (string) targetCall('moderator', '/at', $query)->assertNotFound()->getContent();
    $of = static fn (Event|CommunityResource|Space $one): array => $address($one instanceof Space ? $one->slug : $one->space->slug, $one->slug);
    $nothing = $address('no-such-space', 'nothing');
    $queries = targetQueries(fn () => $answer($nothing));
    foreach ([$closed, $foreign] as $one) {
        expect($answer($of($one)))->toBe($answer($nothing))->and(targetQueries(fn () => $answer($of($one))))->toBe($queries);
    }

    $program = Program::factory()->create(['community_id' => $this->community->id]);
    $save = function (string $cuid) use ($kind, $program): string {
        app('auth')->forgetGuards();

        return (string) $this->actingAs(User::findOrFail($this->c['moderator']->id), 'sanctum')
            ->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]), ['stages' => [['steps' => [['target' => ['type' => $kind === 'draft' ? 'event' : $kind, 'cuid' => $cuid]]]]]])
            ->assertUnprocessable()->assertJsonPath('errors', ['stages.0.steps.0.target' => [SaveProgramPath::NO_SUCH_TARGET]])->getContent();
    };
    $unknown = 'tz4a98xxat96iws9zmbrgj3a';
    $queries = targetQueries(fn () => $save($unknown));
    foreach ([$closed, $foreign] as $one) {
        expect($save($one->cuid))->toBe($save($unknown))->and(targetQueries(fn () => $save($one->cuid)))->toBe($queries);
    }
})->with(['event', 'draft', 'resource', 'space', 'course']);

test('a token finds and saves a kind only with the ability to read it', function (string $kind, string $ability) {
    $calendar = targetSpace(['name' => 'Notes calendar', 'type' => KnowiiSpaceType::Events]);
    $library = targetSpace(['name' => 'Library', 'type' => KnowiiSpaceType::Resources]);
    $items = [
        'courses' => $this->course,
        'pages' => targetPage($this->guides, 'Notes'),
        'events' => targetEvent($calendar, 'Notes hour'),
        'resources' => CommunityResource::factory()->create(['space_id' => $library->id, 'name' => 'Notes book']),
        'spaces' => $calendar,
    ];
    $program = Program::factory()->create(['community_id' => $this->community->id]);
    $url = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_TARGETS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    $address = match ($kind) {
        'pages' => ['space' => $this->guides->slug, 'page' => $items['pages']->slug],
        'events' => ['space' => $calendar->slug, 'event' => $items['events']->slug],
        'resources' => ['space' => $library->slug, 'resource' => $items['resources']->slug],
        default => ['space' => $items[$kind]->slug],
    };
    $all = ['pages:read', 'events:read', 'resources:read', 'communities:read', 'posts:read', 'chat:read'];

    foreach ([[...array_diff($all, [$ability])], [$ability]] as $abilities) {
        $can = in_array($ability, $abilities, true);
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::findOrFail($this->c['owner']->id), ['programs:write', ...$abilities]);

        expect($this->getJson($url.'?search=notes')->assertOk()->json('data.'.$kind.'.*.cuid'))->toBe($can ? [$items[$kind]->cuid] : [])
            ->and($this->getJson($url.'/at?'.http_build_query($address))->status())->toBe($can ? 200 : 404);
        $this->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]), ['stages' => [['steps' => [['target' => ['type' => rtrim($kind, 's'), 'cuid' => $items[$kind]->cuid]]]]]])
            ->assertStatus($can ? 200 : 422);
    }
})->with([['courses', 'pages:read'], ['pages', 'pages:read'], ['events', 'events:read'], ['resources', 'resources:read'], ['spaces', 'communities:read']]);

test('one answer holds 8 events, 8 resources and 8 spaces at most, and the number of queries does not grow', function () {
    $calendar = targetSpace(['name' => 'Calendar', 'type' => KnowiiSpaceType::Events]);
    $library = targetSpace(['name' => 'Library', 'type' => KnowiiSpaceType::Resources]);
    $counts = [];
    foreach ([1, 12] as $many) {
        foreach (range(1, $many) as $index) {
            targetEvent($calendar, 'Notes '.$index);
            CommunityResource::factory()->create(['space_id' => $library->id, 'name' => 'Notes '.$index]);
            targetSpace(['name' => 'Notes space '.$index, 'type' => KnowiiSpaceType::Chat]);
        }
        $counts[] = targetQueries(function () use (&$data) {
            $data = targetCall('moderator', query: ['search' => 'notes'])->json('data');
        });
    }

    expect([count($data['events']), count($data['resources']), count($data['spaces'])])->toBe([8, 8, 8])
        ->and($counts[1])->toBe($counts[0]);
});
