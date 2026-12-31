<?php

use App\Actions\Events\SaveReplay;
use App\Actions\Events\TakePeopleOut;
use App\ApiRoutes;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\RecorderRejectedException;
use App\Http\Controllers\API\EventRoomApiController;
use App\Jobs\CheckRecordingParts;
use App\Jobs\HoldFilmsBack;
use App\Models\Event as EventModel;
use App\Models\Notification;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmMessages;
use App\Support\Retention;
use App\Support\Rooms\OwnRecordings;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecorderList;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomAnswers;
use App\Support\StorageUse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\NewFileWriters;

/*
 * "Take me out" (#1941, ADR 0104): from the answer on, nobody but the team sees or hears the person in a replay of the event, and no later film
 * has them, whatever stops, runs late or comes back.
 */

beforeEach(function () {
    Storage::fake('replays');
    tmoSetUp($this);
});

/**
 * An event that is over with a recording of `member` and `other`, the minute of the server, and the film from its order to its row
 */
function tmoSetUp(object $test): void
{
    $test->recording = filmsSetUp($test, 'member', 'other');
    $test->event->update(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $test->minute = function () use ($test): void {
        $test->travel(1)->minutes();
        $test->artisan('rooms:settle')->assertSuccessful();
    };
    $test->made = function () use ($test): Replay {
        ($test->minute)();
        $film = Replay::query()->sole();
        expect($film->state)->toBe(KnowiiReplayState::Making);
        $test->films->done($film->cuid);
        ($test->minute)();

        return $film->refresh();
    };
    $test->stored = function (bool $isPublished = true) use ($test): Replay {
        $film = ($test->made)();
        expect(app(FinishesFilms::class)->finish())->toBe(1);
        $film->refresh()->update(['published_at' => $isPublished ? now() : null]);

        return $film;
    };
}

/**
 * @param  ?list<string>  $abilities  Of an API token. Null: the session of the browser
 */
function tmoCall(string $method, string $path, ?string $reader, ?array $abilities = null, array $input = []): TestResponse
{
    app('auth')->forgetGuards();
    if ($reader !== null) {
        $user = User::query()->findOrFail(test()->c[$reader]->id);
        $abilities === null ? test()->actingAs($user) : Sanctum::actingAs($user, $abilities);
    }

    return test()->json($method, $path, $input);
}

function tmoEvent(string $path, array $more = []): string
{
    $event = test()->event;

    return ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid, ...$more]);
}

function tmoSelf(?string $reader, ?string $event = null, ?array $abilities = null): TestResponse
{
    return tmoCall('DELETE', ApiRoutes::path(ApiRoutes::USER_RECORDING, [ApiRoutes::PARAM_EVENT => $event ?? test()->event->cuid]), $reader, $abilities);
}

function tmoTeam(?string $reader, string $person, ?array $abilities = null): TestResponse
{
    return tmoCall('DELETE', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_PERSON, [ApiRoutes::PARAM_USER_CUID => test()->c[$person]->cuid ?? $person]), $reader, $abilities);
}

function tmoMine(string $reader): ?array
{
    return tmoCall('GET', ApiRoutes::path(ApiRoutes::USER_RECORDINGS), $reader)->assertOk()->json('data.0');
}

/**
 * Whether a member can watch the film of this moment
 */
function tmoWatches(string $reader = 'moderator'): bool
{
    $status = tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM), $reader)->baseResponse->getStatusCode();
    expect($status)->toBeIn([200, 404]);

    return $status === 200;
}

/**
 * Whether the person still counts anywhere: a proof, a film that the members can watch, or the order of the next film
 */
function tmoCounts(string $name = 'other'): bool
{
    $cuid = test()->c[$name]->cuid;
    $isShown = Replay::query()->whereNotNull('published_at')->whereNotNull('path')->whereHas('people', static fn ($people) => $people->where('user_id', test()->c[$name]->id))->exists();

    return $isShown || Recording::query()->get()->contains(static fn (Recording $recording): bool => isset(RecorderList::proofsOf($recording)[$cuid]));
}

// Who
// ---------------------------------------------------------------------------------------------------------------------

test('a person takes themselves out by their own yes, whatever their access is now', function (string $now) {
    ($this->stored)();
    match ($now) {
        'left' => $this->c['community']->users()->detach($this->c['other']),
        'host' => $this->event->update(['host_id' => $this->c['other']->id]),
        'cancelled' => $this->event->update(['state' => 'cancelled']),
        'recordings off' => config()->set('features.off', ['recordings', 'rooms']),
        default => null,
    };
    expect(tmoMine('other'))->toMatchArray(['event' => $this->event->cuid, 'title' => $this->event->title, 'in_the_replay' => true, 'taken_out_at' => null, 'can_be_made_again' => $now !== 'recordings off', 'can_manage_replay' => $now === 'host', 'files_deleted' => false]);

    $first = tmoSelf('other')->assertOk();
    expect($first->json('data'))->toMatchArray(['event' => $this->event->cuid, 'in_the_replay' => false, 'taken_out_by_team' => false])->and($first->json('data.taken_out_at'))->not->toBeNull()
        ->and(tmoCounts())->toBeFalse()->and(tmoCounts('member'))->toBeTrue();
    // Once more: the same answer, and nothing begins again
    $sum = Replay::query()->sole()->toJson();
    $this->travel(5)->minutes();
    expect(tmoSelf('other')->assertOk()->json('data'))->toBe([...$first->json('data'), 'files_deleted' => true])->and(Replay::query()->sole()->toJson())->toBe($sum);
})->with(['a member', 'left', 'host', 'cancelled', 'recordings off']);

test('nobody learns from the answer that an event was recorded', function () {
    ($this->stored)();
    $quiet = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create();
    $body = tmoSelf('outsider', 'cn0such0event0000000')->assertNotFound()->getContent();
    foreach (['outsider', 'admin', 'host', 'moderator', 'owner'] as $reader) {
        expect(tmoSelf($reader)->assertNotFound()->getContent())->toBe($body)->and(tmoSelf($reader, $quiet->cuid)->assertNotFound()->getContent())->toBe($body)
            ->and(tmoCall('GET', ApiRoutes::path(ApiRoutes::USER_RECORDINGS), $reader)->assertOk()->json('data'))->toBe([]);
    }
    tmoSelf(null)->assertUnauthorized();
    expect(tmoCounts())->toBeTrue()->and(tmoWatches())->toBeTrue();
});

test('the host, the owner and the admins take out who is in the replay, and nobody else does', function () {
    // The admin said yes and is in no film: the team never learns it
    RecordingPerson::query()->forceCreate(['community_id' => $this->recording->community_id, 'recording_id' => $this->recording->id, 'user_id' => $this->c['admin']->id, 'agreed_at' => now(), 'notice_version' => 'v1', 'first_list' => 1, 'last_list' => 3]);
    $refusals = static fn (): array => array_map(static fn (string $reader): array => array_map(
        static fn (string $person): array => [tmoTeam($reader, $person)->status(), tmoTeam($reader, $person)->getContent()], ['other', 'admin', 'cn0such0person000000'],
    ), ['moderator', 'member', 'other', 'outsider']);
    $before = $refusals();
    $film = ($this->stored)();

    // The same words with a film and without one, for a person in it and for nobody
    expect($refusals())->toBe($before);
    foreach ($before as $answers) {
        expect($answers[0][0])->toBeIn([403, 404])->and($answers[1])->toBe($answers[0])->and($answers[2])->toBe($answers[0]);
    }
    // An event that a person may not see is not there for them, and that is all they read
    expect($before[3][0][0])->toBe(404)->and($before[0][0][0])->toBe(403);
    $this->event->update(['state' => 'draft']);
    tmoTeam('moderator', 'other')->assertNotFound();
    $this->event->update(['state' => 'published']);
    tmoTeam(null, 'other')->assertUnauthorized();
    $nobody = tmoTeam('host', 'cn0such0person000000')->assertNotFound()->getContent();
    expect(tmoTeam('host', 'admin')->assertNotFound()->getContent())->toBe($nobody)->and(tmoCounts())->toBeTrue()->and($film->refresh()->path)->not->toBeNull();

    foreach (['host', 'owner', 'admin'] as $reader) {
        RecordingPerson::query()->update(['taken_out_at' => null, 'taken_out_by_team' => false]);
        $film->update(['state' => 'ready', 'path' => $film->path ?? 'films/again.mp4', 'disk' => 'replays', 'published_at' => now()]);
        tmoTeam($reader, 'other')->assertOk()->assertJsonPath('data.state', 'again')->assertJsonPath('data.team.state', 'waiting')->assertJsonPath('data.team.people', null);
        expect(tmoCounts())->toBeFalse()->and(tmoMine('other'))->toMatchArray(['taken_out_by_team' => true, 'in_the_replay' => false]);
    }
    // An account that is gone has no name to take out
    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password']);
    expect(tmoTeam('host', 'other')->assertNotFound()->getContent())->toBe($nobody);
});

test('a token needs the ability of the act, and no other one opens it', function () {
    ($this->stored)();
    foreach ([[], ['user:read'], ['events:write', 'events:read'], ['account:delete'], ['rooms:join', 'rooms:run']] as $abilities) {
        tmoSelf('other', abilities: $abilities)->assertForbidden();
    }
    foreach ([[], ['user:write'], ['events:read'], ['rooms:run']] as $abilities) {
        tmoTeam('host', 'other', $abilities)->assertForbidden();
    }
    foreach ([['user:write'], ['events:read']] as $abilities) {
        tmoCall('GET', ApiRoutes::path(ApiRoutes::USER_RECORDINGS), 'other', $abilities)->assertForbidden();
    }
    expect(tmoCounts())->toBeTrue();
    tmoCall('GET', ApiRoutes::path(ApiRoutes::USER_RECORDINGS), 'other', ['user:read'])->assertOk()->assertJsonCount(1, 'data');
    tmoSelf('other', abilities: ['user:write'])->assertOk();
    tmoTeam('host', 'member', ['events:write'])->assertOk()->assertJsonPath('data.team.people', null);
    expect(tmoCounts())->toBeFalse()->and(tmoCounts('member'))->toBeFalse();
});

// The replay
// ---------------------------------------------------------------------------------------------------------------------

test('a replay that can be made again goes at once and comes back by itself, without the person', function (bool $isPublished) {
    $film = ($this->stored)($isPublished);
    $old = $film->path;
    $address = tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team.film.url');
    $bytes = StorageUse::of($this->event->community);
    expect(tmoWatches())->toBe($isPublished);
    Event::fake([SpaceContentChanged::class, ReplayChanged::class]);
    tmoSelf('other')->assertOk()->assertJsonPath('data.replay', 'not_published')->assertJsonPath('data.can_be_made_again', null);

    $isPublished ? Event::assertDispatched(SpaceContentChanged::class) : Event::assertNotDispatched(SpaceContentChanged::class);
    expect(tmoWatches())->toBeFalse()->and($film->refresh())->state->toBe(KnowiiReplayState::Waiting)->waiting_since->not->toBeNull()->path->toBeNull()->recordings->toEqual([$this->recording->cuid => 0])
        ->and($film->published_at !== null)->toBe($isPublished)->and(StorageUse::of($this->event->community))->toBeLessThan($bytes);
    tmoCall('GET', $address, 'host')->assertNotFound();
    Storage::disk('replays')->assertMissing($old);
    expect(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'moderator')->json('data'))->toMatchArray(['state' => $isPublished ? 'again' : 'absent', 'film' => null, 'published_at' => null, 'team' => null]);

    $again = ($this->made)();
    expect(array_column(array_last($this->films->orders)['people'], 'key'))->toBe([$this->c['member']->cuid])
        ->and(app(FinishesFilms::class)->finish())->toBe(1)
        ->and($again->refresh()->path)->not->toBe($old)->and(tmoWatches())->toBe($isPublished)
        ->and(ReplayPerson::query()->pluck('user_id')->all())->toBe([$this->c['member']->id])
        ->and(tmoMine('other'))->toMatchArray(['in_the_replay' => false, 'files_deleted' => true, 'replay' => $isPublished ? 'published' : 'not_published'])
        ->and(tmoCall('GET', $address, 'host')->status())->toBe(404);
})->with(['published' => true, 'not published' => false]);

test('a replay that cannot be made again goes offline for good, and only the team watches it', function (string $why) {
    $second = $why === 'one session of two is gone' ? recordedSession($this->event, 'member') : null;
    $film = ($this->stored)();
    match ($why) {
        'the files are gone' => $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]),
        'one session of two is gone' => $second->update(['parts_deleted_at' => now(), 'size_bytes' => 0]),
        'the files go within a day' => $this->recording->update(['ended_at' => now()->subDays(29)->subMinute()]),
        'the volume is empty after a restore' => RecordingParts::deleteFolder($this->recording->cuid),
        'no film maker' => config()->set(['films.url' => null, 'films.secret' => null]),
        'the recordings are off' => config()->set('features.off', ['recordings']),
    };
    expect(tmoMine('other')['can_be_made_again'])->toBeFalse()->and(tmoWatches())->toBeTrue();
    tmoSelf('other')->assertOk()->assertJsonPath('data.replay', 'not_published')->assertJsonPath('data.in_the_replay', false);

    expect(tmoWatches())->toBeFalse()->and(tmoWatches('host'))->toBeTrue()->and($film->refresh())->state->toBe(KnowiiReplayState::Ready)->published_at->toBeNull()->published_by_id->toBeNull()->taken_out_at->not->toBeNull();
    $since = $film->taken_out_at;
    foreach (['host', 'owner'] as $reader) {
        tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), $reader, input: ['published' => true])->assertConflict()->assertJsonPath('message', SaveReplay::TAKEN_OUT_MESSAGE)->assertJsonPath('data.team.taken_out_at', $since->toJSON());
    }
    $this->travel(2)->days();
    ($this->minute)();
    tmoTeam('host', 'member')->assertOk();
    // The first person counts: slice by slice, the days of the team begin with them
    expect($film->refresh()->taken_out_at->equalTo($since))->toBeTrue()->and(tmoWatches())->toBeFalse();
})->with(['the files are gone', 'one session of two is gone', 'the files go within a day', 'the volume is empty after a restore', 'no film maker', 'the recordings are off'])->group('tmo');

test('a second press changes nothing, also when the replay could be made again by now, and the others stay in it', function () {
    $film = ($this->stored)();
    config()->set('features.off', ['recordings']);
    tmoSelf('other')->assertOk()->assertJsonPath('data.can_be_made_again', null);
    config()->set('features.off', []);
    $before = Replay::query()->sole()->toJson();
    tmoSelf('other')->assertOk();
    tmoTeam('host', 'other')->assertOk();
    expect(Replay::query()->sole()->toJson())->toBe($before)->and(tmoMine('other'))->toMatchArray(['in_the_replay' => false, 'taken_out_by_team' => false])
        // Somebody else is still in the film that the team has, and can go
        ->and(tmoMine('member'))->toMatchArray(['in_the_replay' => true, 'can_be_made_again' => true, 'taken_out_at' => null]);
    tmoSelf('member')->assertOk();
    expect($film->refresh())->path->toBeNull()->taken_out_at->toBeNull()->published_at->toBeNull();
});

test('the people who run the event read at once that a film can never be published', function () {
    ($this->stored)(false);
    expect(Notification::query()->where('user_id', $this->c['host']->id)->where('kind', KnowiiNotificationKind::EventRecording)->count())->toBe(1);
    $seen = $this->event->fresh()->replayVersion();
    RecordingParts::deleteFolder($this->recording->cuid);
    Event::fake([ReplayChanged::class]);
    tmoSelf('other')->assertOk();

    Event::assertDispatched(ReplayChanged::class);
    expect($this->event->fresh()->replayVersion())->not->toBe($seen)->and(Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->count())->toBe(0);
    // A second person changes only the names, and the team hears it too. The check of the files sends the same event
    Event::fake([ReplayChanged::class]);
    Queue::fake([CheckRecordingParts::class]);
    tmoSelf('other')->assertOk();
    Event::assertNotDispatched(ReplayChanged::class);
    tmoSelf('member')->assertOk();
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => true, 'expected_version' => $seen])
        ->assertConflict()->assertJsonPath('message', 'The replay changed meanwhile, and nothing was saved. A person went out of it, and it cannot be published any more.');
});

test('the press is for one event, and changes nothing of another one', function () {
    ($this->stored)();
    $second = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $recording = recordedSession($second, 'other', 'admin');
    $film = Replay::factory()->of($second)->film()->create(['recordings' => [$recording->cuid => 0], 'published_at' => now()]);
    $film->people()->createMany([['user_id' => $this->c['other']->id], ['user_id' => $this->c['admin']->id]]);
    // Who is only in the replay of another event is nobody here
    expect(tmoTeam('host', 'admin')->assertNotFound()->getContent())->toBe(tmoTeam('host', 'cn0such0person000000')->getContent());
    tmoSelf('other')->assertOk();
    RecordingParts::check($recording->refresh());

    expect(RecorderList::proofsOf($recording))->toHaveKeys([$this->c['other']->cuid, $this->c['admin']->cuid])->and($recording->tracks()->count())->toBe(2)
        ->and(RecordingPerson::query()->whereNotNull('taken_out_at')->pluck('recording_id')->all())->toBe([$this->recording->id])
        ->and($film->refresh())->path->not->toBeNull()->published_at->not->toBeNull();
});

test('the last day before the files go decides, to the minute', function (int $minutes, bool $can) {
    $film = ($this->stored)();
    $this->recording->update(['ended_at' => now()->subDays(29)->addMinutes($minutes)]);
    expect(FilmMaking::canMakeAgain($film))->toBe($can);
})->with([[1, true], [0, false], [-1, false]]);

test('a recording where nothing is stored any more does not decide', function () {
    $older = recordedSession($this->event, 'host');
    $film = ($this->stored)();
    $older->update(['ended_at' => now()->subDays(29)->subHour()]);
    expect(array_keys($film->recordings))->toHaveCount(2)->and(FilmMaking::canMakeAgain($film))->toBeFalse();
    tmoSelf('host')->assertOk();
    // The film shows the host and goes offline for good. Of the others nothing goes within a day
    expect($film->refresh()->taken_out_at)->not->toBeNull()->and($older->refresh()->size_bytes)->toBe(0)->and(FilmMaking::canMakeAgain($film))->toBeTrue();
});

test('a person in no film changes no replay, and their files go', function (string $when) {
    if ($when === 'after the film') {
        ($this->stored)();
        $later = recordedSession($this->event, 'host', 'member');
    } else {
        ($this->minute)();
        expect(Replay::query()->sole()->isMadeAgain())->toBeFalse();
        $later = $this->recording;
    }
    $name = $when === 'after the film' ? 'host' : 'other';
    $before = Replay::query()->sole()->only(['path', 'published_at', 'taken_out_at']);
    tmoSelf($name)->assertOk();

    expect(Replay::query()->sole()->only(['path', 'published_at', 'taken_out_at']))->toEqual($before)->and($later->tracks()->where('user_id', $this->c[$name]->id)->exists())->toBeFalse()
        ->and($later->tracks()->count())->toBe(1)->and(tmoMine($name))->toMatchArray(['files_deleted' => true, 'in_the_replay' => false]);
    if ($when !== 'after the film') {
        // The film that was made at this moment begins again without them
        ($this->made)();
        expect(app(FinishesFilms::class)->finish())->toBe(1)->and(ReplayPerson::query()->pluck('user_id')->all())->toBe([$this->c['member']->id]);
    }
})->with(['while it is made', 'after the film']);

test('two people at once leave nobody: there is no film, and the team hears it', function () {
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    tmoSelf('member')->assertOk();
    ($this->minute)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('empty')->path->toBeNull()
        ->and(Storage::disk('replays')->allFiles())->toBe([])->and(tmoWatches())->toBeFalse()
        ->and(FilmMessages::ofLine(Notification::query()->where('user_id', $this->c['host']->id)->where('kind', KnowiiNotificationKind::EventRecording)->sole()))->toContain('could not be made again');
});

test('after the last person there is no replay, and nobody reads that one comes', function () {
    $film = ($this->stored)();
    $film->people()->where('user_id', '!=', $this->c['other']->id)->delete();
    tmoSelf('other')->assertOk()->assertJsonPath('data.replay', 'none')->assertJsonPath('data.in_the_replay', false);

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('empty')->path->toBeNull()
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'member')->json('data.state'))->not->toBe('again')
        ->and(Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->pluck('user_id')->all())->toBe([$this->c['host']->id]);
});

test('a person whose account is gone does not count as somebody who is left', function () {
    $film = ($this->stored)();
    $film->people()->where('user_id', $this->c['member']->id)->update(['user_id' => null]);
    expect(tmoMine('other')['is_alone'])->toBeTrue();
    tmoSelf('other')->assertOk()->assertJsonPath('data.replay', 'none');

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('empty');
});

// The disk of the files
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The volume of the recorder is away while this runs: its files and its mark
 */
function tmoWithoutTheFiles(Closure $do): void
{
    $disk = Storage::disk(RecordingList::DISK);
    rename($disk->path(RecordingList::FOLDER), $disk->path('away'));
    try {
        $do();
    } finally {
        $disk->deleteDirectory(RecordingList::FOLDER);
        rename($disk->path('away'), $disk->path(RecordingList::FOLDER));
    }
}

test('a film waits while its files are away, says why, and is made without the person when they are back', function (Closure $begin) {
    $second = recordedSession($this->event, 'host');
    $film = ($this->stored)();
    $isTriedAgain = $begin($this, $film);
    $rows = RecordingTrack::query()->pluck('file')->all();
    tmoWithoutTheFiles(function () use ($film, $rows, $isTriedAgain): void {
        if ($isTriedAgain) {
            tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['state' => 'waiting'])->assertOk();
        }
        foreach (range(1, 3) as $minute) {
            ($this->minute)();
            expect($film->refresh())->state->toBe(KnowiiReplayState::Waiting)->failed_reason->toBe(KnowiiFilmProblem::NoPlace)->tries->toBe(0)
                ->and(RecordingTrack::query()->pluck('file')->all())->toBe($rows);
        }
        expect(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data'))->toMatchArray(['state' => 'again'])->team->toMatchArray(['state' => 'waiting', 'reason' => 'no_place']);
    });
    ($this->minute)();
    expect(tmoWatches())->toBeFalse();
    ($this->made)();
    app(FinishesFilms::class)->finish();

    expect(tmoWatches())->toBeTrue()->and($film->refresh()->recordings)->toEqual([$this->recording->cuid => 0, $second->cuid => 11_000])
        ->and($film->people()->pluck('user_id')->all())->toEqualCanonicalizing([$this->c['member']->id, $this->c['host']->id]);
})->with([
    'the files are checked' => [static function (): bool {
        tmoSelf('other')->assertOk();

        return false;
    }],
    'the check comes next' => [static function (): bool {
        tmoSelf('other')->assertOk();
        Recording::query()->update(['parts_checked_at' => null]);

        return false;
    }],
    'the film maker says that they are empty' => [static function (object $test, Replay $film): bool {
        tmoSelf('other')->assertOk();
        ($test->minute)();
        expect($film->refresh()->state)->toBe(KnowiiReplayState::Making);
        $test->films->fails($film->cuid, KnowiiFilmProblem::Empty);

        return false;
    }],
    'the film maker says that they are broken' => [static function (object $test, Replay $film): bool {
        tmoSelf('other')->assertOk();
        ($test->minute)();
        expect($film->refresh()->state)->toBe(KnowiiReplayState::Making);
        $test->films->fails($film->cuid, KnowiiFilmProblem::Broken);

        return false;
    }],
    'the team tries again' => [static function (object $test, Replay $film): bool {
        tmoSelf('other')->assertOk();
        $film->refresh()->update(['state' => 'failed', 'failed_reason' => 'broken', 'tries' => FilmMaking::TRIES]);

        return true;
    }],
]);

test('files that are gone from the volume of the recorder are not waited for', function () {
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    $disk = Storage::disk(RecordingList::DISK);
    $disk->put(RecorderCheck::MARK, 'x');
    RecordingParts::deleteFolder($this->recording->cuid);
    ($this->minute)();
    ($this->minute)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->toBe(KnowiiFilmProblem::Empty)->and(RecordingTrack::query()->count())->toBe(0);
});

test('a replay with a file that is gone cannot be made again', function () {
    $film = ($this->stored)();
    $file = RecordingTrack::query()->where('user_id', $this->c['member']->id)->sole()->file;
    Storage::disk(RecordingList::DISK)->delete(RecordingList::FOLDER."/{$this->recording->cuid}/{$file}");
    // While its check is on its way, the rows say nothing
    $this->recording->update(['parts_checked_at' => null]);
    expect(tmoMine('other')['can_be_made_again'])->toBeTrue();
    $this->recording->update(['parts_checked_at' => now()]);
    expect(tmoMine('other')['can_be_made_again'])->toBeFalse();
    tmoSelf('other')->assertOk();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Ready)->taken_out_at->not->toBeNull();
});

test('a film whose last person goes before it is stored never says that its files are away', function (bool $hasSecond) {
    $hasSecond ? recordedSession($this->event, 'host') : null;
    $film = ($this->made)();
    // The step that holds the film back comes later
    Queue::fake([HoldFilmsBack::class]);
    $lines = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message;
    });
    tmoSelf('other')->assertOk();
    tmoSelf('member')->assertOk();
    $before = $film->refresh()->toJson();

    expect($film->state)->toBe(KnowiiReplayState::Making)->and(app(FinishesFilms::class)->finish())->toBe(0)->and($film->refresh()->toJson())->toBe($before)
        ->and($lines)->not->toContain('A film waits: the files that it was made from are away')->and(Storage::disk('replays')->allFiles())->toBe([]);
    ($this->minute)();
    expect($film->refresh())->state->toBe($hasSecond ? KnowiiReplayState::Making : KnowiiReplayState::Failed)->failed_reason->toBe($hasSecond ? null : KnowiiFilmProblem::Empty);
})->with(['the only session' => false, 'one of two sessions' => true]);

test('a session that nobody has watched is published by a person, also after somebody went out', function (bool $isPressedAgain) {
    $second = recordedSession($this->event, 'host');
    $film = ($this->stored)();
    // The film before could not read the second session, and the members were told about it
    $film->update(['recordings' => [$this->recording->cuid => 0, $second->cuid => null], 'published_by_id' => $this->c['host']->id]);
    $this->event->update(['replay_notified_at' => now()]);
    Notification::query()->delete();
    // The people who run the event read it before the press and after it, and in no list
    $says = static fn (): array => tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team');
    expect($says()['has_unwatched_session'])->toBeTrue()
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENTS).'?scope=past', 'host')->assertOk()->json('data.0.replay.team.has_unwatched_session'))->toBeFalse();
    // Nothing of it is stored any more, so it can be in no film
    $second->update(['size_bytes' => 0]);
    expect($says()['has_unwatched_session'])->toBeFalse();
    $second->update(['size_bytes' => 700]);
    $reads = static fn (): string => tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'moderator')->json('data.state');
    tmoSelf('other')->assertOk();
    expect($reads())->toBe('again')->and($says())->toMatchArray(['is_made_again' => true, 'has_unwatched_session' => true]);
    ($this->made)();
    if ($isPressedAgain) {
        // In the middle: the film is made, and not stored
        tmoSelf('member')->assertOk();
        ($this->made)();
    }
    expect($reads())->toBe('again')->and(app(FinishesFilms::class)->finish())->toBe(1);

    expect($film->refresh())->state->toBe(KnowiiReplayState::Ready)->published_at->toBeNull()->published_by_id->toBeNull()
        ->and($film->people()->pluck('user_id')->all())->toEqualCanonicalizing([$this->c['host']->id, ...($isPressedAgain ? [] : [$this->c['member']->id])])
        ->and(tmoWatches())->toBeFalse()->and($reads())->toBe('absent')->and($says()['has_unwatched_session'])->toBeFalse();
    $line = Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->sole();
    expect($line->user_id)->toBe($this->c['host']->id)->and(FilmMessages::ofLine($line))->toBe("The film of \u{2068}{$this->event->title}\u{2069} is ready, and it waits for you to publish it");
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => true])->assertOk();
    expect(tmoWatches())->toBeTrue()->and($reads())->toBe('published');
})->with(['one person' => false, 'and another one before the film is stored' => true]);

// What the team reads
// ---------------------------------------------------------------------------------------------------------------------
test('a replay that fails after somebody went out tells the team, and one that cannot be made again is never called ready', function () {
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->count())->toBe(0);
    ($this->minute)();
    $film->refresh()->update(['tries' => FilmMaking::TRIES - 1]);
    FilmMaking::failed($film);
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->pluck('user_id')->all())->toBe([$this->c['host']->id])
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team'))->toMatchArray(['state' => 'failed', 'can_try_again' => true]);
    // The film comes back by itself after another try
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['state' => 'waiting', 'expected_version' => $this->event->fresh()->replayVersion()])->assertOk();
    ($this->made)();
    app(FinishesFilms::class)->finish();
    expect(tmoWatches())->toBeTrue();

    // The message about a new film can run after the person went out
    Notification::query()->delete();
    $film->refresh()->update(['published_at' => null, 'taken_out_at' => now()]);
    FilmMessages::tell($film->id);
    expect(Notification::query()->count())->toBe(0);
});

test('a replay that failed after somebody went out has no other try when the last person goes too', function () {
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    $film->refresh()->update(['state' => 'failed', 'failed_reason' => 'broken', 'tries' => FilmMaking::TRIES]);
    tmoSelf('member')->assertOk();
    ($this->minute)();

    expect(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team'))->toMatchArray(['state' => 'failed', 'reason' => 'empty', 'can_try_again' => false, 'recording_until' => null]);
});

test('the refusal of a change says that a replay is made again, and never that it is published', function () {
    ($this->stored)();
    $seen = $this->event->fresh()->replayVersion();
    tmoSelf('other')->assertOk();
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => false, 'expected_version' => $seen])
        ->assertConflict()->assertJsonPath('message', 'The replay changed meanwhile, and nothing was saved. We are making it.');
    // "Do not publish it by itself"
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => false])->assertOk()->assertJsonPath('data.state', 'absent');
    ($this->made)();
    app(FinishesFilms::class)->finish();
    expect(tmoWatches())->toBeFalse()->and(tmoWatches('host'))->toBeTrue();
});

// The files
// ---------------------------------------------------------------------------------------------------------------------

test('the yes of who went out and of who is in the film stays, also when their files are gone', function () {
    ($this->stored)();
    RecordingPerson::query()->forceCreate(['community_id' => $this->recording->community_id, 'recording_id' => $this->recording->id, 'user_id' => $this->c['owner']->id, 'agreed_at' => now(), 'notice_version' => 'v1', 'first_list' => 1, 'last_list' => 3]);
    tmoSelf('other')->assertOk();
    $names = fn (): array => RecordingPerson::query()->orderBy('id')->pluck('user_id')->map(fn (int $id): string => (string) array_find_key($this->c, static fn ($one): bool => $one instanceof User && $one->id === $id))->all();
    expect($names())->toBe(['member', 'other']);
    // After a restore the volume is empty, and the check finds no file of anybody
    RecordingParts::deleteFolder($this->recording->cuid);
    RecordingParts::check($this->recording->refresh());
    expect($names())->toBe(['member', 'other']);
});

test('a check of the files that began before somebody went out does not call them checked', function () {
    ($this->stored)();
    $isOut = false;
    // The proofs are read, and then the person goes out: before the check has its lock
    DB::listen(function ($query) use (&$isOut): void {
        if (! $isOut && str_starts_with($query->sql, 'SELECT users.cuid, first_list')) {
            $isOut = true;
            app(TakesPeopleOut::class)->takeOutOneself($this->c['other']->fresh(), $this->event->cuid);
        }
    });
    $stale = $this->recording->fresh();
    Queue::fake();
    RecordingParts::check($stale);

    expect($isOut)->toBeTrue()->and($this->recording->refresh()->parts_checked_at)->toBeNull();
    RecordingParts::check($this->recording);
    expect($this->recording->refresh()->parts_checked_at)->not->toBeNull()->and($this->recording->tracks()->pluck('user_id')->all())->toBe([$this->c['member']->id]);
});

test('a yes that comes after the press counts, also before its transaction', function () {
    ($this->stored)();
    $new = null;
    DB::beforeExecuting(function (string $query) use (&$new): void {
        if ($new === null && str_starts_with($query, 'UPDATE recording_people SET taken_out_at')) {
            $new = RecorderList::nextNumber();
            RecordingPerson::query()->forceCreate(['community_id' => $this->recording->community_id, 'recording_id' => $this->recording->id, 'user_id' => $this->c['other']->id, 'agreed_at' => now()->addSecond(), 'notice_version' => 'v1', 'first_list' => $new, 'last_list' => $new]);
        }
    });
    tmoSelf('other')->assertOk()->assertJsonPath('data.taken_out_at', null);
    expect($new)->toBeInt()->and(RecorderList::proofsOf($this->recording)[$this->c['other']->cuid])->toBe([[$new, $new]]);
});

test('a yes that a check of the files deletes at this moment is no error', function () {
    DB::beforeExecuting(function (string $query): void {
        str_contains($query, 'for key share') ? RecordingPerson::query()->where('user_id', $this->c['other']->id)->delete() : null;
    });
    tmoSelf('other')->assertNotFound();
});

// What the screens read
// ---------------------------------------------------------------------------------------------------------------------

test('whoever is in the replay reads it under it, and nobody reads it about somebody else', function () {
    $film = ($this->stored)();
    $mine = static fn (string $reader, ?array $abilities = null): ?array => tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), $reader, $abilities)->assertOk()->json('data.mine');
    $answer = tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'other')->assertOk();
    // The page of the event has it too. Nothing between the server and the browser stores such an answer
    expect($answer->json('data.mine'))->toBe(tmoMine('other'))->and($answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT), 'other')->json('data.replay.mine'))->toBe($answer->json('data.mine'))
        ->and($mine('member'))->toBe(tmoMine('member'));
    foreach (['host', 'owner', 'admin', 'moderator'] as $reader) {
        expect($mine($reader))->toBeNull();
    }
    // A list says nothing, and neither does a token that cannot read the account
    expect(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENTS).'?scope=past', 'other')->assertOk()->json('data.0.replay'))->toMatchArray(['state' => 'published', 'mine' => null]);
    expect($mine('other', ['events:read']))->toBeNull()->and($mine('other', ['events:read', 'user:read']))->not->toBeNull();

    // For the members there is no replay that is not published. The people who run the event read their own row then too
    $film->update(['published_at' => null]);
    expect($mine('other'))->toBeNull()->and(tmoMine('other')['in_the_replay'])->toBeTrue();
    $this->event->update(['host_id' => $this->c['other']->id]);
    expect($mine('other')['in_the_replay'])->toBeTrue();
    $film->update(['published_at' => now()]);
    tmoSelf('member')->assertOk();
    expect($mine('member'))->toBe(tmoMine('member'))->and($mine('member'))->toMatchArray(['in_the_replay' => false, 'replay' => 'not_published']);
});

test('nobody says who is in a replay that the team added in place of the one of the recording', function () {
    $film = ($this->stored)();
    RecordingParts::deleteFolder($this->recording->cuid);
    tmoSelf('other')->assertOk();
    // What the block of the team proposes: they cut the person out, delete the replay, and add their own film as a link
    tmoCall('DELETE', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->assertNoContent();
    expect(tmoMine('member')['replay'])->toBe('none')->and($film->fresh())->toBeNull();
    $link = static fn (bool $isPublished) => tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['url' => 'https://example.com/cut', 'published' => $isPublished])->assertOk();
    $link(true);
    foreach (['other', 'member'] as $reader) {
        expect(tmoMine($reader))->toMatchArray(['replay' => 'other', 'in_the_replay' => false, 'kept_by_team' => false])
            // Under this one, "You are out" would be a promise that nobody can keep
            ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), $reader)->json('data'))->toMatchArray(['state' => 'published', 'mine' => null]);
    }
    // For the members there is none that is not published
    $link(false);
    expect(tmoMine('member')['replay'])->toBe('none');
});

test('the people who run the event read what follows a "Take out", and that a replay was made again', function (bool $canBeMadeAgain) {
    $film = ($this->stored)();
    $team = static fn (): array => tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team');
    $canBeMadeAgain ? null : RecordingParts::deleteFolder($this->recording->cuid);
    expect($team())->toMatchArray(['can_be_made_again' => $canBeMadeAgain, 'is_made_again' => false, 'made_again_at' => null])->and(array_column($team()['people'], 'is_out'))->toBe([false, false])
        ->and(tmoMine('other'))->toMatchArray(['is_alone' => false, 'kept_by_team' => false]);
    tmoTeam('host', 'other')->assertOk();
    expect(tmoMine('member')['is_alone'])->toBe(false);

    if (! $canBeMadeAgain) {
        // The film of the team still shows them, and both sides read it
        // A yes to a recording that is not in this film changes nothing: of another event, or of a later session
        recordedSession(EventModel::factory()->inSpace($this->event->space)->past()->create(), 'other');
        recordedSession($this->event, 'other');
        expect(array_column($team()['people'], 'is_out', 'cuid'))->toEqual([$this->c['other']->cuid => true, $this->c['member']->cuid => false])
            ->and($team())->toMatchArray(['is_made_again' => false, 'can_be_made_again' => false])
            ->and(OwnRecordings::of($this->c['other'], $this->event->fresh())?->isKeptByTeam)->toBeTrue();

        return;
    }
    expect($team())->toMatchArray(['is_made_again' => true, 'can_be_made_again' => null, 'state' => 'waiting'])->and(tmoMine('other')['kept_by_team'])->toBeFalse()
        // Whoever else is in it can go out meanwhile
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'member')->json('data.mine'))->toBe(tmoMine('member'))->toMatchArray(['taken_out_at' => null, 'in_the_replay' => false]);
    // "Do not publish it by itself"
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => false, 'expected_version' => $team()['version']])->assertOk()->assertJsonPath('data.state', 'absent')->assertJsonPath('data.team.is_made_again', true);
    ($this->made)();
    app(FinishesFilms::class)->finish();
    expect($film->refresh())->published_at->toBeNull()->made_again_at->not->toBeNull()
        ->and($team())->toMatchArray(['state' => 'ready', 'is_made_again' => false, 'made_again_at' => $film->made_again_at->toJSON()])
        // Nobody else is in it now
        ->and(tmoMine('member')['is_alone'])->toBeTrue();
    // A token that only writes gets this answer too, and learns no name from it
    $written = tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', ['events:write'], ['published' => true, 'expected_version' => $team()['version']])->assertOk();
    expect($written->json('data.team'))->toMatchArray(['people' => null, 'can_be_made_again' => null])->and($team()['people'])->toHaveCount(1);
    // The day was the one of the film that goes now
    tmoTeam('host', 'member')->assertOk();
    expect($team()['made_again_at'])->toBeNull();
})->with(['it can be made again' => true, 'it cannot' => false]);

test('the page of the account has the recordings of who said yes, also after they left, and no such part for the others', function () {
    ($this->stored)();
    $this->c['community']->users()->detach($this->c['other']);
    config()->set('features.off', ['recordings', 'rooms']);
    $page = static fn (string $reader): array => tmoCall('GET', '/user/profile', $reader)->assertOk()->inertiaProps();

    expect($page('other')['recordings']['items'])->toBe([tmoMine('other')])->and($page('other')['recordings']['pagination'])->toMatchArray(['nextOffset' => null, 'totalCount' => 1])
        ->and($page('moderator'))->not->toHaveKey('recordings');
});

// The open room
// ---------------------------------------------------------------------------------------------------------------------

/**
 * An open room with these people, and a replay of an earlier session where `member` is in
 */
function tmoRoom(object $test, string ...$people): RoomSession
{
    $test->session = recordingSetUp($test, ...$people);
    $test->earlier = recordedSession($test->event, 'member');
    Replay::factory()->of($test->event)->film()->create(['recordings' => [$test->earlier->cuid => 0]])->people()->create(['user_id' => $test->c['member']->id]);

    return $test->session;
}

test('a person who is recorded now stops that first, and a silent media server is no answer', function () {
    tmoRoom($this, 'host', 'member');
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    tmoSelf('member')->assertConflict()->assertJsonPath('message', TakePeopleOut::RECORDED_NOW_MESSAGE);
    // The same event says nothing to somebody else
    tmoSelf('host')->assertNotFound();
    $this->media->fail();
    tmoSelf('member')->assertStatus(503)->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    expect(tmoCounts('member'))->toBeTrue()->and(recordedPeople())->toBe(['member'])->and(RoomAnswers::of($this->session, $this->c['member']->cuid)->isYes)->toBeTrue();

    recordingAnswer('member', false)->assertOk();
    tmoSelf('member')->assertOk();
    expect(tmoCounts('member'))->toBeFalse()->and(tmoMine('member')['files_deleted'])->toBeFalse();
    // What was stored before the no is there until the files are checked
    recordingFiles($recording, [['member', $recording->refresh()->first_list]]);
    Queue::fake();
    roomCall('POST', '/end', 'host')->assertNoContent();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($recording->refresh()->ended_at)->not->toBeNull()->and(tmoMine('member')['files_deleted'])->toBeFalse();
    RecordingParts::check($recording);
    expect(tmoMine('member')['files_deleted'])->toBeTrue()->and(Storage::disk('media-work')->allFiles("recordings/{$recording->cuid}"))->toBe(["recordings/{$recording->cuid}/list.jsonl"]);
});

test('an open page never brings an old yes back, and a new yes counts from then on', function (string $way, bool $isByTeam) {
    tmoRoom($this, 'host', 'member');
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    $old = array_last($this->recorder->calls)[2];
    // The person closed the page, or lost the connection
    $this->media->leave($this->session->room_name, $this->c['member']->cuid);
    $this->travel(2)->seconds();
    ($isByTeam ? tmoTeam('host', 'member') : tmoSelf('member'))->assertOk();

    // The page repeats the yes by itself: with its place of before, or with another one
    if ($way === 'the same place') {
        roomCall('PUT', '/answer', 'member', ['recorded' => true, 'again' => true, 'place' => $this->places['member'], 'number' => 7, 'notice_version' => RecordingNotice::version()])->assertConflict();
    } else {
        recordingEnter('member', true, isAgain: true);
    }
    // The page still learns who did it, also after the no that it says by itself
    $team = static fn (): bool => roomCall('GET', '', 'member')->json('data.recording.taken_out_by_team');
    expect($team())->toBe($isByTeam);
    recordingAnswer('member', false)->assertOk();
    expect($team())->toBe($isByTeam);
    // On each of their devices: a page with an older place learns it, and its late answer takes the words from nobody
    $first = $this->places['member'];
    recordingDoor('member', false);
    roomCall('PUT', '/answer', 'member', ['recorded' => false, 'place' => $first, 'number' => 9]);
    foreach (['', '?place='.$first] as $asked) {
        expect(roomCall('GET', $asked, 'member')->json('data.recording.taken_out_by_team'))->toBe($isByTeam);
    }
    recordingEnter('member', false);
    $this->artisan('rooms:settle')->assertSuccessful();
    expect(recordedPeople())->toBe([])->and(tmoCounts('member'))->toBeFalse()->and(RoomAnswers::of($this->session, $this->c['member']->cuid)?->said())->not->toBeTrue();

    // They are asked, and say yes: only what comes after it stays
    $way === 'the same place' ? recordingEnter('member', false) : null;
    $this->travel(2)->seconds();
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', true);
    $new = array_last($this->recorder->calls)[2];
    expect(tmoMine('member')['taken_out_at'])->toBeNull();
    recordingFiles($recording, [['member', $old], ['member', $new]]);
    roomCall('POST', '/end', 'host')->assertNoContent();
    RecordingParts::check($recording->refresh());
    expect($recording->tracks()->pluck('file')->all())->toBe(['t2-1.mkv'])->and(array_keys(RecorderList::proofsOf($recording)))->toBe([$this->c['member']->cuid])->and(RecorderList::proofsOf($this->earlier))->toBe([]);
})->with(['the same place', 'a new place'])->with(['by themselves' => false, 'by the team' => true]);

test('the team takes out somebody who is recorded at this moment, also without an answer of the recorder', function (bool $isSilent) {
    tmoRoom($this, 'host', 'member', 'other');
    foreach (['member', 'other'] as $name) {
        recordingAnswer($name, true)->assertOk();
    }
    recordingRuns();
    $isSilent ? $this->recorder->fail() : null;
    // The host learns nothing about the yes of today
    tmoTeam('host', 'member')->assertOk()->assertJsonMissingPath('data.recorded');

    expect(tmoCounts('member'))->toBeFalse()->and(tmoCounts('other'))->toBeTrue()->and(recordedPeople())->toBe($isSilent ? ['member', 'other'] : ['other']);
    $this->artisan('rooms:settle')->assertSuccessful();
    expect(recordedPeople())->toBe(['other'])->and(tmoCounts('member'))->toBeFalse()
        ->and(roomCall('GET', '', 'member')->json('data.recording'))->toMatchArray(['your_answer' => false, 'taken_out_by_team' => true]);
    // The host and the others read nothing of it, and a new answer of the person ends it
    foreach (['host', 'other'] as $reader) {
        expect(roomCall('GET', '', $reader)->json('data.recording.taken_out_by_team'))->toBeFalse();
    }
    $this->recorder->fail(false);
    recordingAnswer('member', true)->assertOk();
    expect(roomCall('GET', '', 'member')->json('data.recording'))->toMatchArray(['your_answer' => true, 'taken_out_by_team' => false]);
})->with(['the recorder answers' => false, 'the recorder is silent' => true]);

test('a list that read the yes of before and is written later counts for nothing', function (bool $wasOutBefore, int $secondsAhead = 0) {
    tmoRoom($this, 'host', 'member');
    recordingRuns();
    if ($wasOutBefore) {
        tmoTeam('host', 'member')->assertOk();
        Replay::query()->sole()->people()->firstOrCreate(['user_id' => $this->c['member']->id]);
        $this->travel(1)->minutes();
    }
    $isOut = false;
    DB::beforeExecuting(function (string $query) use (&$isOut, $secondsAhead): void {
        if (! $isOut && str_starts_with($query, 'INSERT INTO recording_people')) {
            $isOut = true;
            $this->travel(-$secondsAhead)->seconds();
            app(TakesPeopleOut::class)->takeOut($this->c['host']->fresh(), $this->event->fresh(), $this->c['member']->cuid);
        }
    });
    // The server that hears the yes can have another clock than the one that takes them out
    $this->travel($secondsAhead)->seconds();
    recordingAnswer('member', true);

    expect($isOut)->toBeTrue()->and(RecordingPerson::query()->where('user_id', $this->c['member']->id)->whereNull('taken_out_at')->count())->toBe(1)->and(tmoCounts('member'))->toBeFalse();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect(recordedPeople())->toBe([]);
})->with(['the first time' => [false], 'they were out before' => [true], 'the clock of another server' => [false, 5]]);

test('no list proves a yes that ended before its number, whoever the list is for', function () {
    $session = tmoRoom($this, 'host', 'member', 'other');
    tmoSelf('member')->assertOk();
    $this->travel(1)->minutes();
    recordingAnswer('other', true)->assertOk();
    recordingRuns();
    recordingAnswer('other', false)->assertOk();
    $cuid = $this->c['member']->cuid;
    // The list of this yes is on its way
    RoomAnswers::say($session, $cuid, $this->places['member'], 8, true, isThere: true);
    $this->travel(1)->seconds();
    $hasRead = $isOut = false;
    DB::beforeExecuting(function (string $query) use (&$hasRead, &$isOut, $session, $cuid): void {
        if ($hasRead && ! $isOut && str_starts_with($query, 'SELECT nextval')) {
            $isOut = true;
            RoomAnswers::say($session, $cuid, $this->places['member'], 9, false, isThere: true);
            expect(Recordings::confirmNo($session, now()))->toBeTrue();
            $this->travel(1)->seconds();
            tmoSelf('member')->assertOk();
        }
        $hasRead = $hasRead || str_contains($query, '"recording_people"."agreed_at"');
    });
    recordingAnswer('other', true)->assertOk();

    expect($isOut)->toBeTrue()->and(tmoCounts('member'))->toBeFalse()->and(recordedPeople())->toBe(['other']);
});

test('a yes with the time of a server that is ahead is out too, also when the session is over', function () {
    RecordingPerson::query()->where('user_id', $this->c['other']->id)->update(['agreed_at' => now()->addSeconds(5)]);
    expect(tmoCounts())->toBeTrue();
    tmoSelf('other')->assertOk();
    expect(tmoCounts())->toBeFalse()->and(tmoCounts('member'))->toBeTrue();
});

test('the end of an answer knows the last yes of each place, whatever clock it has', function () {
    $session = tmoRoom($this, 'host', 'member');
    $this->travel(5)->seconds();
    recordingAnswer('member', true)->assertOk();
    $last = RoomAnswers::of($session, $this->c['member']->cuid)->agreedAt;
    $this->travel(-5)->seconds();
    recordingDoor('member', true);

    expect(RoomAnswers::end($session, $this->c['member']->cuid)?->equalTo($last))->toBeTrue()
        ->and(RoomAnswers::end($session, $this->c['member']->cuid))->toBeNull();
});

test('an older answer of any place that arrives after the press counts for nothing', function () {
    $session = tmoRoom($this, 'host', 'member');
    recordingAnswer('member', true)->assertOk();
    recordingAnswer('member', false)->assertOk();
    recordingDoor('member', true);
    tmoSelf('member')->assertOk();

    expect(RoomAnswers::say($session, $this->c['member']->cuid, $this->places['member'], 1, true, isThere: true))->toBeFalse()
        ->and(RoomAnswers::of($session, $this->c['member']->cuid)->isYes)->toBeFalse();
});

test('a person is not held back while somebody else is recorded', function () {
    tmoRoom($this, 'host', 'member', 'other');
    recordingAnswer('other', true)->assertOk();
    recordingRuns();
    expect(recordedPeople())->toBe(['other']);
    tmoSelf('member')->assertOk();
    expect(tmoCounts('member'))->toBeFalse()->and(recordedPeople())->toBe(['other']);
});

test('an answer that another process changes at this moment is asked again later, and nobody is half out', function () {
    $session = tmoRoom($this, 'host', 'member');
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock("rooms:answer:{$session->cuid}:{$this->c['member']->cuid}:lock", 60);
    expect($lock->get())->toBeTrue();
    tmoSelf('member')->assertStatus(503)->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    tmoTeam('host', 'member')->assertStatus(503)->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    expect(tmoCounts('member'))->toBeTrue()->and(RecordingPerson::query()->whereNotNull('taken_out_at')->exists())->toBeFalse();
    $lock->release();
    tmoSelf('member')->assertOk();
    expect(tmoCounts('member'))->toBeFalse();
});

test('no log line says who went out', function () {
    ($this->stored)();
    $lines = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.' '.json_encode($line->context);
    });
    tmoSelf('other')->assertOk();
    tmoTeam('host', 'member')->assertOk();

    $text = implode("\n", $lines);
    expect($text)->toContain('taken out');
    foreach (['other', 'member'] as $name) {
        expect($text)->not->toContain($this->c[$name]->cuid)->not->toContain($this->c[$name]->name)->not->toContain($this->c[$name]->email);
    }
});

test('a new yes proves nothing of before the press, also when the first list that holds it has an older number', function () {
    $session = tmoRoom($this, 'host', 'member', 'other');
    $recording = recordingRuns();
    $cuid = $this->c['member']->cuid;
    $old = $new = $step = null;
    DB::beforeExecuting(function (string $query) use (&$old, &$new, &$step, $session, $recording, $cuid): void {
        if ($step === null && str_contains($query, 'from "room_sessions"')) {
            // This list has its number, and reads the answers later: a yes, a no, the press and a new yes come before
            $step = 'they say it';
            recordingAnswer('member', true)->assertOk();
            $old = array_last($this->recorder->calls)[2];
            $this->travel(1)->seconds();
            recordingAnswer('member', false)->assertOk();
            tmoSelf('member')->assertOk();
            $this->travel(1)->seconds();
            RoomAnswers::say($session, $cuid, $this->places['member'], 9, true, isThere: true);
            $step = 'said';
        } elseif ($step === 'said' && str_contains($query, '"recording_people"."agreed_at"')) {
            $step = 'sent';
            [$new] = RecorderList::send($recording, $session);
        }
    });
    expect(fn () => RecorderList::send($recording, $session))->toThrow(RecorderRejectedException::class);

    $proofs = RecorderList::proofsOf($recording);
    expect($step)->toBe('sent')->and($old)->toBeLessThan($new)->and(RecorderList::isProven($proofs, $cuid, $new))->toBeTrue()
        ->and(RecorderList::isProven($proofs, $cuid, $old))->toBeFalse();
});

test('a person whom the host removes has a no at once, and nothing of them is recorded from then on', function () {
    recordingSetUp($this, 'host');
    $place = roomCall('POST', '/place', 'member', ['recorded' => true, 'notice_version' => RecordingNotice::version()])->assertCreated()->json('data.token');
    $this->media->join($place);
    recordingRuns();
    expect(recordedPeople())->toBe(['member']);
    $answer = fn (): ?bool => RoomAnswers::of(RoomSession::query()->open()->sole(), $this->c['member']->cuid)->isYes;
    Queue::fake();
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent();

    expect($answer())->toBeFalse()->and(recordedPeople())->toBe([])->and(RoomSessionRemoval::query()->count())->toBe(1);
    // Whatever connection the room has for them
    expect($this->media->join($place))->toBe(101);
    RecorderList::send(Recording::query()->active()->sole(), RoomSession::query()->open()->sole());
    expect(recordedPeople())->toBe([]);
    // A yes that was on its way at the moment of the removal
    RoomAnswers::say(RoomSession::query()->open()->sole(), $this->c['member']->cuid, RoomAnswers::of(RoomSession::query()->open()->sole(), $this->c['member']->cuid)->place, 9, true);
    RecorderList::send(Recording::query()->active()->sole(), RoomSession::query()->open()->sole());
    expect($answer())->toBeTrue()->and(recordedPeople())->toBe([]);
});

test('the recorder stores with a list whose number was taken after its start, and never with one of before', function () {
    recordingSetUp($this, 'host', 'member');
    $before = null;
    $this->recorder->before('start', function () use (&$before): void {
        // Somebody answers while the start is on its way
        recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', null);
        $before = RecorderList::nextNumber();
    });
    $recording = recordingRuns();
    $calls = array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] !== 'state');
    [$first, $store] = [array_find_key($calls, static fn (array $call): bool => $call[0] === 'people'), array_find_key($calls, static fn (array $call): bool => $call[0] === 'store')];

    expect(array_find_key($calls, static fn (array $call): bool => $call[0] === 'start'))->toBeLessThan($first)->and($first)->toBeLessThan($store)
        ->and($before)->toBeInt()->toBeLessThan($recording->first_list)->and($calls[$first][2])->toBe($recording->first_list)->and($calls[$store][2])->toBe($recording->first_list)
        ->and(recordedPeople())->toBe(['member']);
});

// At the same moment, and stopped by force
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Every minute until the film of now is stored: nobody of these people is in it, or in a file
 */
function tmoNeverComesBack(string ...$names): void
{
    $ids = array_map(static fn (string $name): int => test()->c[$name]->id, $names);
    (test()->minute)();
    $film = Replay::query()->first();
    if ($film?->state === KnowiiReplayState::Making) {
        test()->films->done($film->cuid);
        (test()->minute)();
        app(FinishesFilms::class)->finish();
    }
    expect($film?->people()->whereIn('user_id', $ids)->exists() === true && $film->refresh()->state === KnowiiReplayState::Ready && $film->published_at !== null)->toBeFalse()
        ->and(DB::table('recording_tracks')->whereIn('user_id', $ids)->exists())->toBeFalse()
        ->and(array_filter(array_map(tmoCounts(...), $names)))->toBe([]);
}

test('whatever happens at the same moment, the person stays out', function (string $what, string $standsAt, bool $isOutFirst) {
    withoutTestTransaction(function () use ($what, $standsAt, $isOutFirst): void {
        tmoSetUp($this);
        $film = $what === 'its film is stored' ? ($this->made)() : ($this->stored)($what !== 'somebody publishes it');
        $film->update(['published_at' => $what === 'somebody publishes it' ? null : now()]);
        $what === 'somebody publishes it' ? $this->recording->update(['ended_at' => now()->subDays(29)->subHour()]) : null;
        $what === 'the time of the files is over' ? $this->recording->update(['ended_at' => now()->subDays(Retention::recordingPartsDays() + 1)]) : null;
        $host = $this->c['host']->fresh();
        $out = fn () => app(TakesPeopleOut::class)->takeOutOneself($this->c['other']->fresh(), $this->event->cuid);
        $act = match ($what) {
            'its film is stored' => static fn () => app(FinishesFilms::class)->finish(),
            'the files are checked' => fn () => RecordingParts::check($this->recording->fresh()),
            'another person goes out' => fn () => app(TakesPeopleOut::class)->takeOut($host, $this->event->fresh(), $this->c['member']->cuid),
            'they press twice' => $out,
            'their account is deleted' => fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password']),
            'the replay is removed' => fn () => app(RemovesReplays::class)->remove($host, $this->event->fresh()),
            'the time of the files is over' => static fn () => RecordingParts::prune(false),
            'they become the owner' => transferAsked($this->c['owner'], $this->c['community'], $this->c['other']),
            'somebody publishes it' => fn () => rescue(fn () => app(SavesReplays::class)->save($host, $this->event->fresh(), ['published' => true]), report: false),
        };
        if ($what === 'their account is deleted' && ! $isOutFirst) {
            // The account is gone, so this is no answer 200: the film stays as it was, as after each deletion
            NewFileWriters::together($act, $standsAt, static fn () => expect($out)->toThrow(ModelNotFoundException::class));
            expect(ReplayPerson::query()->whereNull('user_id')->count())->toBe(1)->and(RecorderList::proofsOf($this->recording))->toHaveCount(1);

            return;
        }
        $isOutFirst ? NewFileWriters::together($out, $standsAt, $act) : NewFileWriters::together($act, $standsAt, $out);

        expect(tmoCounts())->toBeFalse()->and(tmoWatches())->toBeFalse();
        tmoNeverComesBack('other', ...($what === 'another person goes out' ? ['member'] : []));
    });
})->with([
    ['its film is stored', '/^UPDATE recording_people/', true],
    ['its film is stored', '/^insert into "replay_people"/', false],
    ['the files are checked', '/^UPDATE recording_people/', true],
    ['the files are checked', '/^insert into "recording_tracks"/', false],
    ['another person goes out', '/^update "replays"/', true],
    ['they press twice', '/^update "replays"/', true],
    ['their account is deleted', '/^UPDATE recording_people/', true],
    ['their account is deleted', '/^delete from "users"/', false],
    ['the replay is removed', '/^update "replays"/', true],
    ['the replay is removed', '/^delete from "replays"/', false],
    ['the time of the files is over', '/^UPDATE recording_people/', true],
    ['the time of the files is over', '/^update "recordings"/', false],
    ['they become the owner', '/^UPDATE recording_people/', true],
    // The change of the owner has the community, and the press has the account: the press goes through all the same
    ['they become the owner', '/^select \* from "users" .* for update$/', false],
    ['somebody publishes it', '/^update "replays"/', true],
    ['somebody publishes it', '/^update "replays"/', false],
]);

test('stopped by force at any step, the person is wholly in or wholly out, and what is left is done within a minute', function (bool $canBeMadeAgain) {
    withoutTestTransaction(function () use ($canBeMadeAgain): void {
        tmoSetUp($this);
        $film = ($this->stored)();
        [$row, $bytes] = [$film->only(['disk', 'path', 'size_bytes', 'duration_ms', 'published_at', 'recordings']), Storage::disk('replays')->get($film->path)];
        $canBeMadeAgain ? null : $this->recording->update(['ended_at' => now()->subDays(29)->subHour()]);
        $out = fn () => app(TakesPeopleOut::class)->takeOutOneself($this->c['other']->fresh(), $this->event->cuid);
        $states = ['in' => 0, 'out' => 0];
        $isKilledAt = static function (int $step) use ($out): bool {
            $now = 0;
            $next = static function () use (&$now, $step): void {
                ++$now === $step ? posix_kill(getmypid(), SIGKILL) : null;
            };

            return NewFileWriters::end(NewFileWriters::process($out, static function () use ($next): void {
                DB::beforeExecuting($next);
                Event::listen(TransactionCommitting::class, $next);
            })) === SIGKILL;
        };
        for ($step = 1; $isKilledAt($step); $step++) {
            $isOut = RecordingPerson::query()->whereNotNull('taken_out_at')->exists();
            $states[$isOut ? 'out' : 'in']++;
            expect(tmoWatches())->toBe(! $isOut, "step {$step}")->and(tmoCounts())->toBe(! $isOut, "step {$step}");
            if ($isOut) {
                tmoNeverComesBack('other');
                // As it was before, for the next step
                RecordingPerson::query()->update(['taken_out_at' => null]);
                Storage::disk('replays')->put($row['path'], $bytes);
                recordingFiles($this->recording, [['member', 1], ['other', 1]]);
                RecordingParts::check($this->recording->refresh());
                $film->refresh()->update([...$row, 'state' => 'ready', 'taken_out_at' => null, 'tries' => 0, 'waiting_since' => null]);
                $film->people()->firstOrCreate(['user_id' => $this->c['other']->id]);
            }
        }
        expect($step)->toBeGreaterThan(20)->and($states['in'])->toBeGreaterThan(10)->and($states['out'])->toBeGreaterThan(0)->and(tmoCounts())->toBeFalse();
        tmoNeverComesBack('other');
    });
})->with(['a film that is made again' => true, 'a film that cannot be made again' => false]);
