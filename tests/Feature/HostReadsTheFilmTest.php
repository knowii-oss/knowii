<?php

use App\Actions\Events\SaveReplay;
use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Event as EventModel;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Films\FilmWork;
use App\Support\Rooms\RecordingList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * What the people who run an event read about the film of its recording (#1940), at each moment, and what they can do: wait, try again,
 * remove. FilmMakingTest and FinishFilmsTest make the film.
 */

const HRF_NOTHING = ['progress' => null, 'reason' => null, 'is_recorded' => false, 'can_try_again' => false, 'recording_until' => null, 'missing_ms' => null, 'people' => null];

// The recording of `filmsSetUp` ended on 10 November at 09:00
const HRF_UNTIL = '2026-12-10T09:00:00.000000Z';

beforeEach(function () {
    $this->recording = filmsSetUp($this, 'member', 'other');
    $this->recording->update(['ended_at' => now()]);
    $this->minute = function (): ?Replay {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();

        return Replay::query()->where('event_id', $this->event->id)->first();
    };
});

/**
 * @param  array<string, mixed>  $input
 */
function hrfCall(string $method, string $reader, array $input = [], string $path = ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id));
    $event = test()->event;

    return test()->json($method, ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]), $input);
}

/**
 * The row of the replay as its film left it
 *
 * @param  array<string, mixed>  $row
 */
function hrfRow(array $row, ?EventModel $event = null): Replay
{
    return Replay::factory()->of($event ?? test()->event)->film()->unpublished()->create([
        ...($row['state'] === 'ready' ? [] : ['disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null]), 'source' => 'recording', ...$row,
    ]);
}

const HRF_ROWS = [
    'it waits' => [['state' => 'waiting'], ['recording_until' => HRF_UNTIL]],
    'it waits for its second film' => [['state' => 'waiting', 'missing_ms' => 90_000], ['reason' => 'incomplete', 'recording_until' => HRF_UNTIL]],
    'it waits for the server' => [['state' => 'waiting', 'failed_reason' => 'no_space', 'missing_ms' => 90_000], ['reason' => 'no_space', 'recording_until' => HRF_UNTIL]],
    'it waits for the next try' => [['state' => 'waiting', 'failed_reason' => 'broken', 'tries' => 2], ['reason' => 'broken', 'recording_until' => HRF_UNTIL]],
    'it is made' => [['state' => 'making', 'progress' => 40], ['progress' => 40, 'recording_until' => HRF_UNTIL]],
    'it is made, and its place does not answer' => [['state' => 'making', 'progress' => 100, 'failed_reason' => 'no_place'], ['progress' => 100, 'reason' => 'no_place', 'recording_until' => HRF_UNTIL]],
    'no try is left' => [['state' => 'failed', 'failed_reason' => 'broken', 'tries' => 3], ['reason' => 'broken', 'can_try_again' => true, 'recording_until' => HRF_UNTIL]],
    'nobody is in it' => [['state' => 'failed', 'failed_reason' => 'empty'], ['reason' => 'empty', 'recording_until' => HRF_UNTIL]],
    'it is ready' => [['state' => 'ready', 'missing_ms' => 12_000], ['missing_ms' => 12_000, 'people' => []]],
];

test('the people who run the event read what happens with the film, and nobody else learns that there is one', function (array $row, array $says) {
    $read = static fn (string $reader): array => [hrfCall('GET', $reader)->assertOk()->json('data'), hrfCall('GET', $reader, path: ApiRoutes::COMMUNITY_SPACE_EVENT)->assertOk()->json('data')];
    $moderator = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($moderator, ['role' => KnowiiCommunityMemberRole::Moderator]);
    $this->c['moderator'] = $moderator;
    $before = array_map($read, ['member' => 'member', 'moderator' => 'moderator']);
    $film = hrfRow($row)->fresh();

    foreach (['host', 'owner', 'admin'] as $reader) {
        [$replay, $event] = $read($reader);
        expect($replay['team'])->toMatchArray(['state' => $row['state'], 'source' => 'recording', ...HRF_NOTHING, ...$says])->and($event['replay'])->toBe($replay)
            ->and($replay['state'])->toBe('absent');
    }
    expect(array_map($read, ['member' => 'member', 'moderator' => 'moderator']))->toBe($before);
    // They cannot act on it either, and what they get does not say that it is there
    foreach (['member', 'moderator'] as $reader) {
        hrfCall('PATCH', $reader, ['state' => 'waiting'])->assertForbidden();
        hrfCall('DELETE', $reader)->assertForbidden();
    }
    expect(Replay::query()->sole()->getAttributes())->toBe($film->getAttributes());
})->with(HRF_ROWS);

test('in the minute before the replay has its row, the team reads that the session was recorded', function () {
    $says = static fn (): array => [hrfCall('GET', 'host')->json('data.team.state'), hrfCall('GET', 'host')->json('data.team.is_recorded')];
    expect($says())->toBe([null, true])->and(hrfCall('GET', 'member')->json('data.team'))->toBeNull();
    // Its files are not checked yet
    $this->recording->update(['parts_checked_at' => null]);
    expect($says())->toBe([null, true]);
    // The session goes on without the recording
    $session = RoomSession::factory()->of($this->event)->create();
    expect($says())->toBe([null, false]);
    $session->delete();
    $this->recording->update(['parts_checked_at' => now()]);
    ($this->minute)();
    expect($says())->toBe(['making', false]);

    // Nobody said yes: no replay comes of it
    Replay::query()->delete();
    $this->recording->tracks()->delete();
    $this->recording->update(['size_bytes' => 0]);
    expect($says())->toBe([null, false]);
});

test('a link stays when the session is recorded, and the film comes when the link is gone', function () {
    Replay::factory()->of($this->event)->create();
    ($this->minute)();

    expect(hrfCall('GET', 'host')->json('data.team'))->toMatchArray([...HRF_NOTHING, 'source' => 'link', 'is_recorded' => true])->and(hrfCall('GET', 'member')->json('data.team'))->toBeNull();
    hrfCall('DELETE', 'host')->assertSuccessful();
    expect(($this->minute)()->source->value)->toBe('recording');

    // Without a recording a link says nothing about one
    Recording::query()->update(['size_bytes' => 0]);
    Replay::query()->delete();
    Replay::factory()->of($this->event)->create();
    expect(hrfCall('GET', 'host')->json('data.team'))->toMatchArray(['source' => 'link', ...HRF_NOTHING]);
});

test('without the film maker, or with the recordings off, a film that waits says so and cannot be asked for again', function (array $config) {
    $film = hrfRow(['state' => 'waiting']);
    config()->set($config);
    expect(hrfCall('GET', 'host')->json('data.team.reason'))->toBe('no_answer');
    $film->update(['state' => 'failed', 'failed_reason' => 'broken']);

    expect(hrfCall('GET', 'host')->json('data.team'))->toMatchArray(['reason' => 'broken', 'can_try_again' => false]);
    hrfCall('PATCH', 'host', ['state' => 'waiting'])->assertUnprocessable()->assertJsonPath('message', SaveReplay::NO_FILMS_HERE_MESSAGE);
})->with(['no film maker' => [['films.url' => null, 'recorder.url' => null]], 'the recordings are off' => [['features.off' => ['recordings']]]]);

test('the recording stays until the first of its files goes, and a list does not ask for that day', function () {
    hrfRow(['state' => 'failed', 'failed_reason' => 'broken']);
    recordedSession($this->event, 'member')->update(['ended_at' => now()->subDays(4)]);
    recordedSession($this->event, 'member')->update(['ended_at' => now()->subDays(20), 'parts_deleted_at' => now(), 'size_bytes' => 0]);
    expect(hrfCall('GET', 'host')->json('data.team.recording_until'))->toBe('2026-12-06T09:00:00.000000Z');

    $list = static function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = hrfCall('GET', 'host', path: ApiRoutes::COMMUNITY_SPACE_EVENTS)->assertOk()->json('data');

        return [array_column(array_column(array_column($rows['items'] ?? $rows, 'replay'), 'team'), 'recording_until'), count(DB::getQueryLog())];
    };
    $list();
    [$days, $queries] = $list();
    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
    hrfRow(['state' => 'failed', 'failed_reason' => 'broken'], $other);

    expect($days)->toBe([null])->and($list())->toBe([[null, null], $queries]);
});

test('"Try again" gives the film its three tries again', function (string $reader) {
    $film = hrfRow(['state' => 'failed', 'failed_reason' => 'broken', 'tries' => 3, 'missing_ms' => 90_000, 'next_try_at' => now()->addMinutes(10), 'waiting_since' => now()->subDays(2)]);
    $version = hrfCall('GET', $reader)->json('data.team.version');
    Event::fake([ReplayChanged::class, SpaceContentChanged::class]);

    hrfCall('PATCH', $reader, ['state' => 'waiting', 'expected_version' => $version])->assertOk()
        ->assertJsonPath('data.team.state', 'waiting')->assertJsonPath('data.team.reason', null)->assertJsonPath('data.team.can_try_again', false);

    $film->refresh();
    expect($film->only(['tries', 'next_try_at', 'failed_reason', 'missing_ms']))->toBe(['tries' => 0, 'next_try_at' => null, 'failed_reason' => null, 'missing_ms' => null])
        ->and($film->waiting_since->equalTo(now()))->toBeTrue();
    // The team, once, and never the space
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    Event::assertNotDispatched(SpaceContentChanged::class);
    // The next minute makes it. A second click finds nothing to try again
    expect(($this->minute)()->state)->toBe(KnowiiReplayState::Making);
    hrfCall('PATCH', $reader, ['state' => 'waiting'])->assertUnprocessable()->assertJsonPath('message', SaveReplay::NOTHING_TO_MAKE_MESSAGE);
    hrfCall('PATCH', $reader, ['state' => 'waiting', 'expected_version' => $version])->assertConflict()->assertJsonPath('message', 'The replay changed meanwhile, and nothing was saved. We are making it.');
})->with(['host', 'owner', 'admin']);

test('"Try again" is refused in words when no film can come', function (?array $row, string $words) {
    if ($row !== null) {
        hrfRow($row);
    }
    $before = Replay::query()->first()?->getAttributes();

    hrfCall('PATCH', 'host', ['state' => 'waiting'])->assertUnprocessable()->assertJsonPath('message', $words);
    expect(Replay::query()->first()?->getAttributes())->toBe($before);
})->with([
    'no replay' => [null, SaveReplay::NOTHING_TO_MAKE_MESSAGE],
    'it is ready' => [['state' => 'ready'], SaveReplay::NOTHING_TO_MAKE_MESSAGE],
    'a file that somebody uploaded' => [['state' => 'failed', 'source' => 'file'], SaveReplay::NOTHING_TO_MAKE_MESSAGE],
    'nobody is in it' => [['state' => 'failed', 'failed_reason' => 'empty'], SaveReplay::NEVER_A_FILM_MESSAGE],
    'its time is over' => [['state' => 'failed', 'failed_reason' => 'expired'], SaveReplay::NEVER_A_FILM_MESSAGE],
]);

test('"Try again" ends with the files of the recording', function () {
    hrfRow(['state' => 'failed', 'failed_reason' => 'broken', 'tries' => 3]);
    // Between the end of the files and the next minute
    Recording::query()->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    hrfCall('PATCH', 'host', ['state' => 'waiting'])->assertUnprocessable()->assertJsonPath('message', SaveReplay::NEVER_A_FILM_MESSAGE);
    Recording::query()->update(['parts_deleted_at' => null, 'size_bytes' => 200]);

    $this->travel(30)->days();
    expect(($this->minute)()->failed_reason->value)->toBe('expired')
        ->and(hrfCall('GET', 'host')->json('data.team'))->toMatchArray(['state' => 'failed', ...HRF_NOTHING, 'reason' => 'expired']);
});

test('"Try again" goes alone', function (array $input) {
    hrfRow(['state' => 'failed', 'failed_reason' => 'broken']);

    hrfCall('PATCH', 'host', ['state' => 'waiting', ...$input])->assertStatus(400)->assertJsonStructure(['errors' => ['state']]);
})->with(['with a link' => [['url' => 'https://replays.example.com/one']], 'with a publication' => [['published' => true]]]);

test('"Remove" takes the recording too, whatever happens with the film', function (array $row) {
    hrfRow($row);
    $files = fn (): array => Storage::disk(RecordingList::DISK)->allFiles(RecordingList::FOLDER.'/'.$this->recording->cuid);
    expect($files())->not->toBe([]);

    hrfCall('DELETE', 'host', ['expected_version' => hrfCall('GET', 'host')->json('data.team.version')])->assertNoContent();

    expect(hrfCall('GET', 'host')->json('data.team'))->toMatchArray(['state' => null, 'source' => null, ...HRF_NOTHING])
        ->and(FilmWork::recordingsOf(new Replay(['event_id' => $this->event->id]))->exists())->toBeFalse()->and($files())->toBe([])
        // And no film comes back
        ->and(($this->minute)())->toBeNull();
})->with(array_map(static fn (array $row): array => [$row[0]], HRF_ROWS));

test('a question that was open while the film began is answered, and one that was open when it came is not', function () {
    $film = hrfRow(['state' => 'waiting']);
    $version = hrfCall('GET', 'host')->json('data.team.version');
    foreach (['ready' => 'It is ready to check, and not published.', 'failed' => 'It could not be made.'] as $state => $words) {
        $film->update(['state' => $state, ...($state === 'ready' ? ['disk' => 'local', 'path' => 'films/one.mp4', 'size_bytes' => 9] : ['disk' => null, 'path' => null, 'size_bytes' => null])]);
        hrfCall('DELETE', 'host', ['expected_version' => $version])->assertConflict()->assertJsonPath('message', 'The replay changed meanwhile, and nothing was saved. '.$words);
    }
    $film->update(['state' => 'making', 'progress' => 3]);

    hrfCall('DELETE', 'host', ['expected_version' => $version])->assertNoContent();
});

test('an act on one film never reaches the next one of the same event, also in the same state', function (string $state) {
    $old = hrfRow($state === 'waiting' ? ['state' => 'waiting', 'waiting_since' => now()] : ['state' => 'failed', 'failed_reason' => 'broken', 'waiting_since' => now()]);
    $seen = hrfCall('GET', 'host')->json('data.team.version');
    $this->travel(1)->days();
    if ($state === 'waiting') {
        // Another person removed it, and the event has a new session
        hrfCall('DELETE', 'admin', ['expected_version' => $seen])->assertNoContent();
    }
    $next = recordedSession($this->event, 'member');
    $next->update(['started_at' => now(), 'ended_at' => now()]);
    ($this->minute)();
    Replay::query()->update(['state' => $state, 'failed_reason' => $state === 'failed' ? 'broken' : null, 'progress' => null, 'work_sum' => null, 'work_path' => null]);

    hrfCall('DELETE', 'host', ['expected_version' => $seen])->assertConflict();
    expect($next->refresh()->parts_deleted_at)->toBeNull()->and(Replay::query()->sole()->id === $old->id)->toBe($state === 'failed');
})->with(['waiting', 'failed']);

test('a film that takes the place of another one in the same second is another replay', function () {
    $row = ['state' => 'waiting', 'waiting_since' => now()->startOfSecond()];
    hrfRow($row);
    $seen = hrfCall('GET', 'host')->json('data.team.version');
    Replay::query()->delete();
    $next = hrfRow($row);

    hrfCall('DELETE', 'host', ['expected_version' => $seen])->assertConflict();
    expect(Replay::query()->sole()->id)->toBe($next->id);
});

test('a recording to which nobody said yes: the page that is open hears that no replay comes', function () {
    Recording::query()->delete();
    $empty = Recording::factory()->ended()->create(['room_session_id' => RoomSession::factory()->of($this->event)->ended()->create()->id, 'parts_checked_at' => null]);
    recordingFiles($empty, []);
    expect(hrfCall('GET', 'host')->json('data.team.is_recorded'))->toBeTrue();
    Event::fake([ReplayChanged::class]);
    ($this->minute)();

    expect($empty->refresh()->size_bytes)->toBe(0)->and(hrfCall('GET', 'host')->json('data.team'))->toMatchArray(['state' => null, ...HRF_NOTHING, 'reason' => 'empty'])
        ->and(hrfCall('GET', 'member')->json('data.team'))->toBeNull();
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    // One with files brings its replay, which says so itself
    recordedSession($this->event, 'member');
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    expect(hrfCall('GET', 'host')->json('data.team'))->toMatchArray([...HRF_NOTHING, 'is_recorded' => true]);
});

test('the team reads that the recording is looked at from the end of the session on, before the recorder has closed its files', function () {
    $this->recording->update(['state' => 'stopping', 'ended_at' => null, 'parts_checked_at' => null, 'size_bytes' => 0]);
    expect(hrfCall('GET', 'host')->json('data.team.is_recorded'))->toBeTrue()->and(hrfCall('GET', 'member')->json('data.team'))->toBeNull();
});

test('beside a link, a recording counts once something is in it', function () {
    Replay::factory()->of($this->event)->create();
    $this->recording->update(['parts_checked_at' => null]);
    expect(hrfCall('GET', 'host')->json('data.team.is_recorded'))->toBeFalse();

    $this->recording->update(['parts_checked_at' => now()]);
    expect(hrfCall('GET', 'host')->json('data.team.is_recorded'))->toBeTrue();
});

test('a recording without a file promises nothing: no day, and no other try', function () {
    hrfRow(['state' => 'failed', 'failed_reason' => 'broken', 'tries' => 3]);
    // It ended before the one with files
    $empty = recordedSession($this->event);
    $empty->update(['ended_at' => now()->subDays(9)]);
    expect($empty->size_bytes)->toBe(0)->and(hrfCall('GET', 'host')->json('data.team.recording_until'))->toBe(HRF_UNTIL);

    // It is the only one that is left: the last person of the other one deleted their account
    $this->recording->tracks()->delete();
    $this->recording->update(['size_bytes' => 0]);
    hrfCall('PATCH', 'host', ['state' => 'waiting'])->assertUnprocessable()->assertJsonPath('message', SaveReplay::NEVER_A_FILM_MESSAGE);
    expect(($this->minute)()->failed_reason->value)->toBe('empty')
        ->and(hrfCall('GET', 'host')->json('data.team'))->toMatchArray(['state' => 'failed', ...HRF_NOTHING, 'reason' => 'empty']);
});
