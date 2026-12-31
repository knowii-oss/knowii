<?php

use App\ApiRoutes;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceContentChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/*
 * After the event, slice E3 (#1516, ADR 0053, "Comments and after the event"): the notes of the host (rules 22 to 26), the
 * copy (rule 6), and who reads the replay on every route that carries an event (rules 27 to 30 and 50). The routes of the
 * replay are in ReplayApiTest. The server never opens the replay link: the addresses of the tests are never fetched.
 */

// The two video hosts of lessons, as CourseSpacesTest writes them, and an address of another place
const EAF_YOUTUBE = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

const EAF_VIMEO = 'https://vimeo.com/76979871';

const EAF_OTHER = 'https://replays.example.com/recording-of-the-office-hour';

// The readers of rule 50, with the answer of each member to the events
const EAF_READERS = ['visitor', 'outsider', 'member', 'yes', 'replay', 'no', 'moderator', 'host', 'admin', 'owner'];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10T09:00:00Z'));
    Event::fake([SpaceTreeChanged::class, SpaceContentChanged::class]);
    $this->c = communityWithMembers();
    foreach (['host', 'yes', 'replay', 'no'] as $key) {
        $this->c[$key] = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($this->c[$key], ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
    $this->event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create(['title' => 'Weekly review office hour', 'replay_expected' => true]);
});

function eafPath(EventModel $event): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [
        ApiRoutes::PARAM_COMMUNITY => $event->community->cuid,
        ApiRoutes::PARAM_SPACE => $event->space->cuid,
        ApiRoutes::PARAM_EVENT => $event->cuid,
    ]);
}

function eafAs(?string $reader): void
{
    if ($reader === null || $reader === 'visitor') {
        app('auth')->forgetGuards();

        return;
    }
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id));
}

/**
 * @param  array<string, mixed>  $input
 */
function eafPatch(string $reader, EventModel $event, array $input): TestResponse
{
    eafAs($reader);

    return test()->patchJson(eafPath($event), $input);
}

// The notes of the host, and an event that has a replay (rules 22 to 26)
// ---------------------------------------------------------------------------------------------------------------------

test('the host adds notes to a published event that ended', function () {
    $response = eafPatch('host', $this->event, ['notes' => 'The **slides** of the session'])->assertOk();

    expect($this->event->fresh()->notes)->toBe('The **slides** of the session')
        ->and($response->json('data.notes'))->toBe('The **slides** of the session');
});

test('the change of an event does not take a replay: it has its own routes', function () {
    eafPatch('host', $this->event, ['replay_url' => EAF_OTHER, 'replay' => ['url' => EAF_OTHER]])->assertOk()->assertJsonPath('data.replay.state', 'planned');

    expect($this->event->fresh()->replay)->toBeNull();
});

test('notes are refused before the end, on a cancelled event and on a draft, with the words of the field', function (string $state) {
    $event = match ($state) {
        'future' => EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(),
        'now' => EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subMinutes(30), 'ends_at' => now()->addMinutes(30)]),
        'cancelled' => EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->cancelled()->create(),
        'draft' => EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->draft()->create(),
    };

    eafPatch('host', $event, ['notes' => 'Some notes'])
        ->assertStatus(400)
        ->assertJsonPath('errors.notes.0', 'Add the notes once the event is published and over.');

    expect($event->fresh()->notes)->toBe('');
})->with(['future', 'now', 'cancelled', 'draft']);

test('the end after the change decides: an event that started and ends earlier takes notes at once', function () {
    $event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create([
        'starts_at' => '2026-11-10T08:00:00Z',
        'ends_at' => '2026-11-10T10:00:00Z',
    ]);

    eafPatch('host', $event, ['ends_at' => '2026-11-10T09:30:00+01:00', 'notes' => 'Notes'])->assertOk();

    expect($event->fresh()->notes)->toBe('Notes')->and($event->fresh()->isPast())->toBeTrue();
});

test('a published event that did not start cannot get an end in the past: cancel it instead', function (string $reader, int $status, ?string $message) {
    $event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create();
    $before = [$event->starts_at->toIso8601String(), $event->ends_at->toIso8601String()];

    $response = eafPatch($reader, $event, ['starts_at' => '2026-11-03T17:00:00+01:00', 'ends_at' => '2026-11-03T18:00:00+01:00'])->assertStatus($status);
    if ($message !== null) {
        $response->assertJsonPath('message', $message);
    }

    $fresh = $event->fresh();
    expect([$fresh->starts_at->toIso8601String(), $fresh->ends_at->toIso8601String()])->toBe($before);
})->with([
    'the owner' => ['owner', 422, 'This event did not happen yet. Cancel it instead.'],
    'an admin' => ['admin', 422, 'This event did not happen yet. Cancel it instead.'],
    // The host never moves a start into the past: the field error of the start comes first
    'the host' => ['host', 400, null],
]);

test('an event that is over with a replay, published or not, or with notes is not moved to a later time, unless they are removed', function (string $reader, string $what) {
    match ($what) {
        'notes' => $this->event->forceFill(['notes' => 'Notes', 'notes_html' => '<p>Notes</p>'])->save(),
        'a replay' => Replay::factory()->of($this->event)->create(),
        'a replay that is not published' => Replay::factory()->of($this->event)->unpublished()->create(),
    };
    $later = ['starts_at' => '2026-11-20T17:00:00+01:00', 'ends_at' => '2026-11-20T18:00:00+01:00'];

    eafPatch($reader, $this->event, $later)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Remove the replay and the notes before you move this event to a later time.');
    expect($this->event->fresh()->isPast())->toBeTrue();

    // An earlier time keeps it over (the owner and the admins only enter a start in the past), and the move with the
    // removal passes
    if ($reader !== 'host') {
        eafPatch($reader, $this->event, ['starts_at' => '2026-11-02T17:00:00+01:00', 'ends_at' => '2026-11-02T18:00:00+01:00'])->assertOk();
    }
    app(RemovesReplays::class)->remove($this->c[$reader], $this->event->fresh());
    eafPatch($reader, $this->event, [...$later, 'notes' => ''])->assertOk();
    expect($this->event->fresh()->isPast())->toBeFalse();
})->with(['the host' => ['host'], 'the owner' => ['owner'], 'an admin' => ['admin']])->with(['notes', 'a replay', 'a replay that is not published']);

test('"there is no replay" goes by itself when the event moves to a later time, and stays with an earlier one', function () {
    Replay::factory()->of($this->event)->none()->create();

    eafPatch('owner', $this->event, ['starts_at' => '2026-11-02T17:00:00+01:00', 'ends_at' => '2026-11-02T18:00:00+01:00'])->assertOk()
        ->assertJsonPath('data.replay.state', 'unavailable')
        // The planned replay of an event of long ago is not available either: only the row says why
        ->assertJsonPath('data.replay.team.state', 'none');
    eafPatch('owner', $this->event, ['starts_at' => '2026-11-20T17:00:00+01:00', 'ends_at' => '2026-11-20T18:00:00+01:00'])->assertOk()
        ->assertJsonPath('data.replay.state', 'planned')
        ->assertJsonPath('data.replay.team.state', null);

    expect(Replay::query()->count())->toBe(0);
});

test('a cancelled event that is over with a replay and notes is not moved to a later time either, unless they are removed', function () {
    $this->event->forceFill(['notes' => 'Notes', 'notes_html' => '<p>Notes</p>'])->save();
    Replay::factory()->of($this->event)->create();
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    $later = ['starts_at' => '2026-11-20T17:00:00+01:00', 'ends_at' => '2026-11-20T18:00:00+01:00'];

    eafPatch('host', $this->event, $later)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Remove the replay and the notes before you move this event to a later time.');
    expect($this->event->fresh()->isPast())->toBeTrue();

    app(RemovesReplays::class)->remove($this->c['host'], $this->event->fresh());
    eafPatch('host', $this->event, [...$later, 'notes' => ''])->assertOk();
    $fresh = $this->event->fresh();
    expect($fresh->isPast())->toBeFalse()->and($fresh->notes)->toBe('');
});

test('the notes are decided from the locked row of the event, not from the model of the caller', function () {
    $stale = EventModel::query()->findOrFail($this->event->id);
    // Another request cancelled the event after the caller read it
    EventModel::query()->whereKey($this->event->id)->update(['state' => 'cancelled']);
    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = strtolower($query->sql);
    });

    expect(fn () => app(UpdatesEvents::class)->update($this->c['host'], $stale, ['notes' => 'Notes']))
        ->toThrow(ValidationException::class, 'Add the notes once the event is published and over.');

    expect(EventModel::query()->findOrFail($this->event->id)->notes)->toBe('')
        ->and(collect($statements)->contains(fn (string $sql) => preg_match('/from "events" where .* for update$/', $sql) === 1))->toBeTrue();
});

test('the migration of the replay link and the notes goes down and up again', function () {
    $this->event->forceFill(['notes' => 'Notes'])->save();
    // The later migration takes the column away
    // This table came later, and names it (#1941)
    Schema::dropIfExists('replay_people');
    $later = require database_path('migrations/2027_01_02_100000_create_replays_table.php');
    $later->down();
    $migration = require database_path('migrations/2026_11_23_210000_add_replay_and_notes_to_events.php');

    $migration->down();
    expect(Schema::hasColumn('events', 'replay_url'))->toBeFalse()
        ->and(Schema::hasColumn('events', 'notes'))->toBeFalse()
        ->and(Schema::hasColumn('events', 'notes_html'))->toBeFalse()
        ->and(EventModel::query()->whereKey($this->event->id)->exists())->toBeTrue();

    $migration->up();
    $row = DB::table('events')->where('id', $this->event->id)->first(['replay_url', 'notes', 'notes_html']);
    expect($row?->replay_url)->toBeNull()->and($row?->notes)->toBe('')->and($row?->notes_html)->toBe('');
});

test('an empty value clears the notes, also on a cancelled event and on a draft', function (string $state, mixed $empty) {
    $factory = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past();
    $event = match ($state) {
        'published' => $factory->create(['notes' => 'Notes', 'notes_html' => '<p>Notes</p>']),
        'cancelled' => $factory->cancelled()->create(['notes' => 'Notes', 'notes_html' => '<p>Notes</p>']),
        'draft' => $factory->draft()->create(['notes' => 'Notes', 'notes_html' => '<p>Notes</p>']),
    };

    eafPatch('host', $event, ['notes' => $empty])->assertOk();

    $fresh = $event->fresh();
    expect($fresh->notes)->toBe('')->and($fresh->notes_html)->toBe('');
})->with(['published', 'cancelled', 'draft'])->with(['null' => [null], 'an empty text' => ['']]);

test('the owner, an admin and the host set the notes, a moderator with the right to delete content and a member are refused', function (string $reader, int $status) {
    eafPatch($reader, $this->event, ['notes' => 'Notes'])->assertStatus($status);

    expect($this->event->fresh()->notes)->toBe($status === 200 ? 'Notes' : '');
})->with([
    'the owner' => ['owner', 200],
    'an admin' => ['admin', 200],
    'the host' => ['host', 200],
    'a moderator' => ['moderator', 403],
    'a member' => ['member', 403],
]);

test('the notes have at most 20 000 characters', function () {
    eafPatch('host', $this->event, ['notes' => str_repeat('a', 20001)])->assertStatus(400)->assertJsonValidationErrors(['notes']);
});

test('a change of the notes does not move the sequence, and sends space.event.updated', function () {
    $this->event->forceFill(['sequence' => 3])->save();

    eafPatch('host', $this->event, ['notes' => 'Notes'])->assertOk();

    expect($this->event->fresh()->sequence)->toBe(3);
    Event::assertDispatched(SpaceContentChanged::class, fn (SpaceContentChanged $sent) => $sent->broadcastAs() === SpaceContentChanged::EVENT_UPDATED);
});

test('the notes are rendered with the HTML escaped, a mention is a link that tells nobody, and an image of the notes is used', function () {
    $this->c['member']->forceFill(['username' => 'eaf-member'])->save();
    $upload = Upload::create([
        'community_id' => $this->c['community']->id, 'user_id' => $this->c['host']->id, 'disk' => 'public',
        'path' => sprintf('uploads/%s/2026/11/eafslide.png', $this->c['community']->cuid),
        'mime_type' => 'image/png', 'width' => 10, 'height' => 10, 'size_bytes' => 9, 'alt' => 'A slide',
    ]);
    $upload->forceFill(['cuid' => 'eafslide'])->save();

    eafPatch('host', $this->event, ['notes' => "The **slides** <script>alert(1)</script> for @eaf-member\n\n![A slide](".$upload->url().')'])->assertOk();

    $fresh = $this->event->fresh();
    expect($fresh->notes_html)->toContain('<strong>slides</strong>')
        ->not->toContain('<script>')
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(DB::table('mentions')->count())->toBe(0)
        ->and(DB::table('upload_usages')->where('event_id', $fresh->id)->where('upload_id', $upload->id)->exists())->toBeTrue();

    // The image goes out of use when the notes lose it
    eafPatch('host', $this->event, ['notes' => 'No image any more'])->assertOk();
    expect(DB::table('upload_usages')->where('event_id', $fresh->id)->where('upload_id', $upload->id)->exists())->toBeFalse();
});

test('a create and a duplicate take no replay and no notes, and the copy of an event never takes them (rule 6)', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid]);
    eafAs('admin');
    $created = $this->postJson($path, [
        'title' => 'A new event',
        'starts_at' => '2026-11-18T17:00:00+01:00',
        'ends_at' => '2026-11-18T18:00:00+01:00',
        'time_zone' => 'Europe/Brussels',
        'replay_url' => EAF_OTHER,
        'notes' => 'Ignored',
    ])->assertCreated();
    expect($created->json('data.replay.state'))->toBe('absent')
        ->and($created->json('data.notes'))->toBe('')
        ->and($created->json('data.notes_html'))->toBe('');

    $this->event->forceFill(['notes' => 'Notes', 'notes_html' => '<p>Notes</p>'])->save();
    Replay::factory()->of($this->event)->create();
    $copy = app(DuplicatesEvents::class)->duplicate($this->c['admin'], $this->event);

    expect($copy->notes)->toBe('')->and($copy->notes_html)->toBe('')
        ->and($copy->fresh()->replay)->toBeNull()->and($copy->fresh()->notes)->toBe('');
});

test('content:render-again renders the notes of events again', function () {
    $this->event->forceFill(['notes' => 'The **slides**', 'notes_html' => '<p>old</p>'])->save();

    app(RendersContentAgain::class)->renderAgain();

    expect($this->event->fresh()->notes_html)->toContain('<strong>slides</strong>');
});

// Who reads the replay (rules 27 to 30 and 50)
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Every object of an event of the given cuids in a decoded answer
 *
 * @param  array<mixed>  $data
 * @param  list<string>  $cuids
 * @return list<array<string, mixed>>
 */
function eafEventsIn(array $data, array $cuids): array
{
    $found = [];
    if (isset($data['cuid'], $data['starts_at']) && in_array($data['cuid'], $cuids, true)) {
        $found[] = $data;
    }
    foreach ($data as $value) {
        if (is_array($value)) {
            $found = [...$found, ...eafEventsIn($value, $cuids)];
        }
    }

    return $found;
}

/**
 * The decoded answer of a route for a reader: the JSON of the API, or the props of a page
 *
 * @return array<mixed>|null null when the route does not answer this reader
 */
function eafRead(string $reader, string $route, EventModel $past, EventModel $future): ?array
{
    $test = test();
    $community = $test->c['community'];
    $space = $past->space;
    $base = [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_SPACE => $space->cuid];
    $slugs = ['communitySlug' => $community->slug, 'spaceSlug' => $space->slug];
    eafAs($reader);

    $response = match ($route) {
        'space, upcoming' => $test->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, $base).'?scope=upcoming'),
        'space, past' => $test->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, $base).'?scope=past'),
        'community' => $test->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid])),
        'one event' => $test->getJson(eafPath($past)),
        'one future event' => $test->getJson(eafPath($future)),
        'my events, upcoming' => $test->getJson(ApiRoutes::path(ApiRoutes::USER_EVENTS).'?scope=upcoming'),
        'my events, past' => $test->getJson(ApiRoutes::path(ApiRoutes::USER_EVENTS).'?scope=past'),
        'the event page' => $test->get(route('events.show', [...$slugs, 'eventSlug' => $past->slug])),
        'the space page' => $test->get(route('spaces.show', $slugs).'?scope=past'),
        'the form' => $test->get(route('events.edit', [...$slugs, 'eventSlug' => $past->slug])),
    };
    if ($response->status() !== 200) {
        return null;
    }

    return str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')
        ? (array) $response->json()
        : (array) ($response->viewData('page')['props'] ?? []);
}

test('a published replay reaches the members who can see the event and nobody else, on every route that carries an event', function (string $visibility, string $url, bool $player) {
    $make = fn (array $state) => EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withReplay($url)->create([
        'location_visibility' => $visibility === 'going' ? KnowiiEventLocationVisibility::Going : KnowiiEventLocationVisibility::Members,
        'replay_expected' => true,
        'notes' => 'EAF-NOTES-OF-THE-HOST',
        'notes_html' => '<p>EAF-NOTES-OF-THE-HOST</p>',
        ...$state,
    ]);
    // The replay is set after the end; a future event with a replay checks the cut of the lists of upcoming events
    $past = $make(['starts_at' => now()->subWeek(), 'ends_at' => now()->subWeek()->addHour()]);
    $future = $make([]);
    foreach ([$past, $future] as $event) {
        EventAnswer::factory()->to($event)->of($this->c['yes'])->yes()->create();
        EventAnswer::factory()->to($event)->of($this->c['replay'])->replay()->create();
        EventAnswer::factory()->to($event)->of($this->c['no'])->no()->create();
    }
    $cuids = [$past->cuid, $future->cuid];
    $routes = ['space, upcoming', 'space, past', 'community', 'one event', 'one future event', 'my events, upcoming', 'my events, past', 'the event page', 'the space page', 'the form'];

    foreach (EAF_READERS as $reader) {
        $allowed = ! in_array($reader, ['visitor', 'outsider'], true);
        foreach ($routes as $route) {
            $data = eafRead($reader, $route, $past, $future);
            if ($data === null) {
                continue;
            }
            $label = "{$reader}, {$route}";
            $events = eafEventsIn($data, $cuids);
            foreach ($events as $event) {
                if (! $allowed) {
                    expect($event['replay'])->toBeNull($label);

                    continue;
                }
                expect($event['replay']['state'])->toBe('published', $label)
                    ->and($event['replay']['url'])->toBe($url, $label)
                    ->and($event['replay']['video']['url'] ?? null)->toBe($player ? $url : null, $label)
                    ->and($event['replay']['team'] !== null)->toBe(in_array($reader, ['host', 'admin', 'owner'], true), $label);
            }
            // Nothing else in the answer holds the address
            $text = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (! $allowed) {
                expect(str_contains((string) $text, $url))->toBeFalse($label);
            }
            // The notes are for every reader of the event, with the description, as HTML. Their Markdown source is for the
            // members in the API, and on the page for the people who change the event (ADR 0044)
            if (in_array($route, ['one event', 'the event page'], true)) {
                $source = $route === 'one event' ? $allowed : in_array($reader, ['host', 'admin', 'owner'], true);
                expect($events)->not->toBeEmpty($label)
                    ->and($events[0]['notes_html'])->toBe('<p>EAF-NOTES-OF-THE-HOST</p>', $label)
                    ->and($events[0]['notes'])->toBe($source ? 'EAF-NOTES-OF-THE-HOST' : null, $label);
            }
        }
    }
})->with([
    'a going event' => ['going'],
    'a members event' => ['members'],
])->with([
    'a link of the first video host' => [EAF_YOUTUBE, true],
    'a link of the second video host' => [EAF_VIMEO, true],
    'a link of another place' => [EAF_OTHER, false],
]);

test('a visitor and a person who is not a member learn nothing of a replay, and read the notes (as HTML, without their source)', function (string $reader) {
    $this->event->forceFill(['notes' => 'EAF-NOTES', 'notes_html' => '<p>EAF-NOTES</p>'])->save();
    Replay::factory()->of($this->event)->create(['url' => EAF_YOUTUBE]);
    eafAs($reader);

    $data = $this->getJson(eafPath($this->event))->assertOk()->json('data');

    expect($data['replay'])->toBeNull()
        ->and($data['notes'])->toBeNull()
        ->and($data['notes_html'])->toBe('<p>EAF-NOTES</p>');
})->with(['visitor', 'outsider']);

test('the lists carry no notes, as they carry no description', function () {
    $this->event->forceFill(['notes' => 'EAF-NOTES', 'notes_html' => '<p>EAF-NOTES</p>'])->save();
    eafAs('member');

    $data = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid]).'?scope=past')->assertOk()->json('data.0');

    expect($data['notes'])->toBeNull()->and($data['notes_html'])->toBeNull();
});

test('the calendar file holds no replay and no notes (rule 30)', function () {
    $this->event->forceFill(['notes' => 'EAF-NOTES-IN-NO-FILE', 'notes_html' => '<p>EAF-NOTES-IN-NO-FILE</p>'])->save();
    Replay::factory()->of($this->event)->create(['url' => EAF_OTHER]);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, [
        ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid,
        ApiRoutes::PARAM_SPACE => $this->space->cuid,
        ApiRoutes::PARAM_EVENT => $this->event->cuid,
    ]);

    foreach (['host', 'member'] as $reader) {
        $file = (string) $this->actingAs(User::query()->findOrFail($this->c[$reader]->id))->get($path, ['Accept' => 'text/html'])->assertOk()->getContent();
        $file = str_replace("\r\n ", '', $file);

        expect(str_contains($file, 'replays.example.com'))->toBeFalse($reader)
            ->and(str_contains($file, 'EAF-NOTES-IN-NO-FILE'))->toBeFalse($reader);
    }
});
