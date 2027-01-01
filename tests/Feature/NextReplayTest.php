<?php

use App\Actions\Events\MakeNextReplay;
use App\Actions\Events\ReplayChange;
use App\Actions\Events\SaveReplay;
use App\ApiRoutes;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplayState;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\Recording;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Films\FilmMessages;
use App\Support\Removals\RemovalLine;
use App\Support\Removals\RemovalList;
use App\Support\Rooms\OwnRecordings;
use App\Support\Rooms\RecordingParts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

// A newer replay (ADR 0104, point 19): `member` and `other` are in the published one of the first session, `other` and `owner` in the later session

beforeEach(function () {
    Storage::fake('replays');
    $this->first = filmsSetUp($this, 'member', 'other');
    $this->event->update(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $this->minute = function (): void {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
    };
    $this->stored = function (): Replay {
        ($this->minute)();
        $film = Replay::query()->where('state', KnowiiReplayState::Making)->sole();
        $this->films->done($film->cuid);
        ($this->minute)();
        expect(app(FinishesFilms::class)->finish())->toBe(1);

        return $film->refresh();
    };
    EventAnswer::factory()->create(['event_id' => $this->event->id, 'user_id' => $this->c['moderator']->id, 'answer' => KnowiiEventAnswer::Yes]);
    $this->film = ($this->stored)();
    nrCall('PATCH', input: ['published' => true], path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk();
    $this->film->refresh();
    $this->later = recordedSession($this->event, 'other', 'owner');
    $this->ready = function (): Replay {
        nrCall('POST')->assertOk();

        return ($this->stored)();
    };
});

/** @param  ?list<string>  $abilities  Of an API token. Null: the session of the browser */
function nrCall(string $method, string $reader = 'host', array $input = [], string $path = ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $user = User::query()->findOrFail(test()->c[$reader]->id);
    $abilities === null ? test()->actingAs($user, 'web') : Sanctum::actingAs($user, $abilities);
    $event = test()->event;
    $path = str_starts_with($path, '/') ? $path : '/'.ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]);

    return test()->json($method, $path.($method === 'GET' && $input !== [] ? '?'.http_build_query($input) : ''), $input);
}

function nrTeam(): array
{
    return nrCall('GET', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk()->json('data.team');
}

/** What a member reads about this event: its replay, the event, the list, and their own recordings */
function nrReads(string $reader): array
{
    return [
        nrCall('GET', $reader, path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data'), nrCall('GET', $reader, path: ApiRoutes::COMMUNITY_SPACE_EVENT)->json('data.replay'),
        nrCall('GET', $reader, ['scope' => 'past'], ApiRoutes::COMMUNITY_SPACE_EVENTS)->json('data'), nrCall('GET', $reader, path: '/api/v1/user/recordings')->json('data'),
    ];
}

function nrNames(Replay $film): array
{
    return $film->people()->orderBy('id')->get()->map(static fn ($one): string => (string) array_find_key(test()->c, static fn ($account): bool => $account instanceof User && $account->id === $one->user_id))->sort()->values()->all();
}

/** The words of the lines about films, for the host */
function nrLines(): array
{
    FilmMessages::load($lines = Notification::query()->where('user_id', test()->c['host']->id)->where('kind', KnowiiNotificationKind::EventRecording)->orderBy('id')->get());

    return $lines->map(static fn (Notification $line): string => str_replace(["\u{2068}", "\u{2069}", test()->event->title], ['', '', 'it'], (string) FilmMessages::ofLine($line)))->all();
}

test('the team reads which sessions a newer replay has, and nobody else reads that there can be one', function () {
    $next = nrTeam()['next'];
    expect($next)->toMatchArray(['state' => null, 'can_be_made' => true, 'film' => null, 'people' => null, 'left_out' => [], 'deleted_people' => 0])
        ->and(array_column($next['parts'], 'is_new'))->toBe([false, true])
        ->and($next['parts'][1]['started_at'])->toBe($this->later->started_at->toJSON())
        ->and(nrCall('GET', input: ['scope' => 'past'], path: ApiRoutes::COMMUNITY_SPACE_EVENTS)->json('data.0.replay.team'))->toHaveKey('next', null)
        ->and(nrCall('GET', 'member', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team'))->toBeNull();

    // The files of the first session are deleted, and a person of the replay left: the newer one cannot have them
    $this->first->update(['size_bytes' => 0, 'parts_deleted_at' => now()]);
    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['member']->id), ['replays' => 'leave']);
    expect(nrTeam()['next'])->toMatchArray(['left_out' => [$this->first->started_at->toJSON()], 'deleted_people' => 1, 'can_be_made' => true])
        ->and(nrTeam()['next']['parts'])->toHaveCount(1);
});

test('nobody can ask for a newer replay when the one of now has every session, or while the next one is not over', function (Closure $because) {
    $because($this);
    expect(nrTeam()['next'])->toBeNull();
    nrCall('POST')->assertUnprocessable()->assertJsonPath('message', MakeNextReplay::NOTHING_NEW_MESSAGE);
    expect(Replay::query()->count())->toBe(1);
})->with([
    'the files of the new session are gone' => [static fn ($test) => $test->later->update(['size_bytes' => 0, 'parts_deleted_at' => now()])],
    'they go within a day' => [static fn ($test) => $test->later->update(['ended_at' => now()->subDays(29)->subHour()])],
    'they are not on the disk' => [static fn ($test) => RecordingParts::deleteFolder($test->later->cuid)],
    'nobody said yes to it' => [static fn ($test) => $test->later->update(['size_bytes' => 0])],
    'its files are not checked' => [static fn ($test) => $test->later->update(['parts_checked_at' => null])],
    'the room is open again' => [static fn ($test) => RoomSession::factory()->of($test->event)->create()],
    'the replay is a link' => [static fn ($test) => Replay::query()->update(['source' => 'link', 'url' => 'https://example.com', 'disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null, 'missing_ms' => null, 'recordings' => null])],
]);

test('only the people who run the event can make, publish or delete a newer replay', function (string $method) {
    ($this->ready)();
    $before = Replay::query()->orderBy('id')->get()->toArray();
    $input = $method === 'PATCH' ? ['published' => true] : [];
    nrCall($method, 'member', $input)->assertForbidden();
    nrCall($method, 'outsider', $input)->assertNotFound();
    nrCall($method, 'host', $input, abilities: ['events:read'])->assertForbidden();
    expect(Replay::query()->orderBy('id')->get()->toArray())->toBe($before);
})->with(['POST', 'PATCH', 'DELETE']);

test('a newer film has every session in its order, and until it is published the members read what they read before', function () {
    $third = recordedSession($this->event, 'member');
    $readers = ['member', 'other', 'moderator'];
    $before = array_map(nrReads(...), $readers);
    nrCall('POST')->assertOk()->assertJsonPath('data.team.next.state', 'waiting')->assertJsonPath('data.team.next.can_be_made', false);
    expect(array_map(nrReads(...), $readers))->toEqual($before);
    nrCall('POST', 'owner')->assertUnprocessable()->assertJsonPath('message', MakeNextReplay::ONE_IS_THERE_MESSAGE);
    // A session that is recorded from now on is not in it
    recordedSession($this->event, 'host');
    // Nothing of the third one can be used after all
    RecordingTrack::query()->where('recording_id', $third->id)->delete();
    $next = ($this->stored)();

    expect($next)->is_next->toBeTrue()->published_at->toBeNull()->made_again_at->toBeNull()
        ->and($next->recordings)->toEqual([$this->first->cuid => 0, $this->later->cuid => 11_000, $third->cuid => null])
        ->and(nrNames($next))->toBe(['member', 'other', 'owner'])
        ->and(array_map(nrReads(...), $readers))->toEqual($before)
        ->and(nrLines())->toBe(['The new replay of it is ready'])
        ->and(nrTeam()['next'])->toMatchArray(['state' => 'ready', 'reason' => null, 'can_be_made_again' => true])
        ->and(array_column(nrTeam()['next']['parts'], 'from_ms'))->toBe([0, 11_000, null])
        ->and(nrTeam()['state'])->toBe('ready');
    // Its film is for the team
    $url = nrTeam()['next']['film']['url'];
    expect($url)->not->toBe(nrTeam()['film']['url'])
        ->and(nrCall('GET', path: $url)->baseResponse->getStatusCode())->toBe(200);
    nrCall('GET', 'member', path: $url)->assertNotFound();

    // What only the film of now has is named, also when the newer one could not read it
    $next->update(['recordings' => [...$next->recordings, $this->first->cuid => null]]);
    expect(nrTeam()['next']['left_out'])->toBe([$this->first->started_at->toJSON()]);
    $this->film->update(['recordings' => $next->recordings]);
    expect(nrTeam()['next']['left_out'])->toBe([]);
});

test('the newer film takes the place of the replay and its name, in one step, and nobody is told again', function () {
    $empty = recordedSession($this->event, 'member');
    RecordingTrack::query()->where('recording_id', $empty->id)->delete();
    $next = ($this->ready)();
    $seen = nrTeam()['next']['version'];
    nrCall('PATCH', input: ['published' => true, 'expected_version' => $seen])->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.team.next', null);

    $now = Replay::query()->sole();
    expect($now)->id->toBe($next->id)->cuid->toBe($this->film->cuid)->is_next->toBeFalse()->published_by_id->toBe($this->c['host']->id)->path->toBe($next->path)
        ->and(Storage::disk('replays')->allFiles())->toBe([$next->path])
        ->and(nrCall('GET', 'member', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.film.duration_ms'))->toBe($next->duration_ms)
        ->and(Notification::query()->where('kind', KnowiiNotificationKind::EventReplayYes)->where('user_id', $this->c['moderator']->id)->count())->toBe(1)
        ->and(nrLines())->toBe([])
        // Its recordings stay as long as before
        ->and(Recording::query()->whereNull('parts_deleted_at')->count())->toBe(3)
        ->and(nrTeam()['next'])->toBeNull();

    // It is made again as each other one, and nobody is asked for a newer one because of a part with nothing in it
    nrCall('DELETE', 'other', path: '/api/v1/user/recordings/'.$this->event->cuid)->assertOk();
    expect(($this->stored)())->published_at->not->toBeNull()->recordings->toHaveKey($empty->cuid, null)->and(nrTeam()['next'])->toBeNull();
});

test('a newer film is published as a first one is: ready, over, and with no answer that is missing', function () {
    nrCall('PATCH', input: ['published' => true])->assertUnprocessable()->assertJsonPath('message', MakeNextReplay::NONE_MESSAGE);
    nrCall('POST')->assertOk();
    nrCall('PATCH', input: ['published' => true])->assertBadRequest()->assertSee(SaveReplay::NOT_READY_MESSAGE);
    ($this->stored)();
    nrCall('PATCH')->assertBadRequest();
    nrCall('PATCH', input: ['published' => false])->assertBadRequest();

    $this->event->update(['ends_at' => now()->addHour()]);
    nrCall('PATCH', input: ['published' => true])->assertBadRequest()->assertSee(SaveReplay::TOO_EARLY_MESSAGE);
    $this->event->update(['ends_at' => now()->subHour()]);

    $asked = ReplayRequest::query()->create(['community_id' => $this->event->community_id, 'event_id' => $this->event->id, 'user_id' => $this->c['moderator']->id, 'replay' => '', 'due_at' => now()->subMinute()]);
    nrCall('PATCH', input: ['published' => true])->assertConflict()->assertJsonPath('message', SaveReplay::ANSWER_FIRST_MESSAGE);
    $asked->delete();

    RemovalList::write(RemovalLine::replay($this->film->cuid));
    nrCall('PATCH', input: ['published' => true])->assertConflict()->assertJsonPath('message', SaveReplay::NOT_RESTORED_MESSAGE);
    expect(Replay::query()->count())->toBe(2);
});

test('a change of one of the two replays refuses the publication that a person saw before it', function () {
    ($this->ready)();
    $seen = nrTeam()['next']['version'];
    nrCall('PATCH', 'owner', ['published' => false], ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk();
    foreach (['PATCH' => ['published' => true], 'DELETE' => []] as $method => $input) {
        nrCall($method, input: [...$input, 'expected_version' => $seen])->assertConflict()->assertJsonPath('message', ReplayChange::NEXT_CHANGED_MEANWHILE)->assertJsonPath('data.team.next.state', 'ready');
    }
    expect(Replay::query()->count())->toBe(2);
});

test('a publication that stops in the middle leaves both films as they were', function () {
    $next = ($this->ready)();
    $before = [Replay::query()->orderBy('id')->get()->toArray(), nrReads('member')];
    Replay::updating(static fn () => throw new RuntimeException('stopped'));
    nrCall('PATCH', input: ['published' => true])->assertServerError();
    Replay::flushEventListeners();

    expect([Replay::query()->orderBy('id')->get()->toArray(), nrReads('member')])->toEqual($before)
        ->and(Storage::disk('replays')->allFiles())->toEqualCanonicalizing([$this->film->path, $next->path]);
});

test('"Keep the replay of now" deletes the newer film and nothing else, and it can be made again', function (bool $isReady) {
    $isReady ? ($this->ready)() : nrCall('POST')->assertOk();
    $isReady ?: ($this->minute)();
    $before = [$this->film->fresh()->toArray(), nrReads('member')];
    nrCall('DELETE')->assertNoContent();
    expect(Storage::disk('media-films')->allDirectories())->toBe([]);
    nrCall('DELETE')->assertNoContent();
    ($this->minute)();

    expect([$this->film->fresh()->toArray(), nrReads('member')])->toEqual($before)
        ->and(Replay::query()->count())->toBe(1)
        ->and(Storage::disk('replays')->allFiles())->toBe([$this->film->path])
        ->and(nrLines())->toBe([])
        ->and(nrTeam()['next'])->toMatchArray(['state' => null, 'can_be_made' => true]);

    // "Delete the replay" takes both films and every recording
    ($this->ready)();
    nrCall('DELETE', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertNoContent();
    expect(Replay::query()->count())->toBe(0)->and(Storage::disk('replays')->allFiles())->toBe([])
        ->and(Recording::query()->whereNull('parts_deleted_at')->count())->toBe(0);
})->with(['ready' => true, 'in the making' => false]);

test('a newer film that cannot be made says so to the team, and the same button tries again', function () {
    nrCall('POST')->assertOk();
    $failed = Replay::query()->where('is_next', true)->sole();
    $failed->update(['state' => KnowiiReplayState::Waiting, 'tries' => 2]);
    ($this->minute)();
    $this->films->fails($failed->cuid, KnowiiFilmProblem::Broken);
    ($this->minute)();

    expect(nrTeam()['next'])->toMatchArray(['state' => 'failed', 'reason' => 'broken', 'can_be_made' => true])
        ->and(nrLines())->toBe(['The new replay of it could not be made'])
        ->and(nrCall('GET', 'member', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.state'))->toBe('published');
    nrCall('POST')->assertOk()->assertJsonPath('data.team.next.state', 'waiting');
    expect(Replay::query()->whereKey($failed->id)->exists())->toBeFalse()->and(nrLines())->toBe([])->and(($this->stored)()->is_next)->toBeTrue();

    // A replay that begins again with a new session takes the place of a newer one that failed
    Replay::query()->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'broken', 'disk' => null, 'path' => null, 'published_at' => null]);
    $this->travel(5)->minutes();
    recordedSession($this->event, 'member');
    ($this->minute)();
    expect(Replay::query()->sole())->is_next->toBeFalse()->recordings->toBeNull();
});

test('"Take me out" makes both films again without the person, the one of the members first', function (bool $isWithAccount) {
    $next = ($this->ready)();
    $isWithAccount ? app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['other']->id), ['replays' => 'take_out']) : nrCall('DELETE', 'other', path: '/api/v1/user/recordings/'.$this->event->cuid)->assertOk();
    expect(Storage::disk('replays')->allFiles())->toBe([]);
    // The newer one waits longer, and had no try that failed
    $next->refresh()->update(['waiting_since' => now()->subHour()]);
    $this->film->refresh()->update(['tries' => 1]);

    expect(($this->stored)()->id)->toBe($this->film->id)
        ->and(nrCall('GET', 'member', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.state'))->toBe('published')
        ->and(($this->stored)()->id)->toBe($next->id)
        ->and([nrNames($this->film->refresh()), nrNames($next->refresh())])->toBe([['member'], ['member', 'owner']])
        ->and([$this->film->made_again_at, $next->made_again_at])->each->not->toBeNull()
        ->and($next->published_at)->toBeNull();
})->with(['in the page' => false, 'with the account' => true]);

test('when neither can be made again, the team keeps the one of the members for its days, and the newer one goes at once', function () {
    ($this->ready)();
    RecordingParts::deleteFolder($this->first->cuid);
    nrCall('DELETE', 'other', path: '/api/v1/user/recordings/'.$this->event->cuid)->assertOk();

    expect(nrTeam())->toMatchArray(['state' => 'ready', 'next' => [...nrTeam()['next'], 'state' => 'failed', 'reason' => 'taken_out', 'film' => null]])
        ->and(nrTeam()['goes_at'])->not->toBeNull()
        ->and(Storage::disk('replays')->allFiles())->toBe([$this->film->path])
        ->and(nrLines())->toBe(['A person went out of the replay of it, so it will be deleted', 'The new replay of it is deleted, because a person went out of it. Delete each copy that you downloaded']);

    // They say yes again, and nobody else is in what can be made
    Recording::query()->update(['size_bytes' => 0, 'parts_checked_at' => now(), 'parts_deleted_at' => now()]);
    $this->travel(1)->minutes();
    recordedSession($this->event, 'other');
    $next = ($this->ready)();
    expect(nrCall('GET', 'other', path: '/api/v1/user/recordings')->json('data.0'))->toMatchArray(['in_the_replay' => false, 'kept_by_team' => true, 'in_a_newer_replay' => true, 'is_alone' => true]);
    nrCall('DELETE', 'other', path: '/api/v1/user/recordings/'.$this->event->cuid)->assertOk();
    expect($next->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->toBe(KnowiiFilmProblem::TakenOut)
        ->and(Storage::disk('replays')->allFiles())->toBe([$this->film->path]);
});

test('a person who is only in the newer film reads it in their own list and goes out of it, and on the page of the event they read nothing', function () {
    ($this->ready)();
    $this->c['community']->users()->updateExistingPivot($this->c['host']->id, ['role' => 'member']);
    $later = recordedSession($this->event, 'moderator');
    nrCall('DELETE')->assertNoContent();
    ($this->ready)();

    expect(nrCall('GET', 'moderator', path: '/api/v1/user/recordings')->json('data.0'))->toMatchArray(['in_the_replay' => false, 'in_a_newer_replay' => true, 'replay' => 'published', 'can_be_made_again' => true])
        ->and(nrCall('GET', 'moderator', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.mine.in_a_newer_replay'))->not->toBeTrue();
    expect(OwnRecordings::partsIn($this->c['moderator'], new Collection([$this->event->fresh()])))->not->toContain(true);
    nrCall('DELETE', 'moderator', path: '/api/v1/user/recordings/'.$this->event->cuid)->assertOk()->assertJsonPath('data.in_a_newer_replay', false);
    // The team could download this film too
    expect(Notification::query()->where('dedupe_key', FilmMessages::KEY_OF_OUT.$this->event->id)->pluck('user_id')->all())->toEqualCanonicalizing([$this->c['host']->id, $this->c['owner']->id, $this->c['admin']->id]);
    expect($this->film->refresh()->state)->toBe(KnowiiReplayState::Ready)->and(nrNames(($this->stored)()))->toBe(['member', 'other', 'owner']);
});
