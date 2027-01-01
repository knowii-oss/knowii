<?php

use App\Actions\Events\AskAboutReplay;
use App\Actions\Events\SaveReplay;
use App\Actions\Events\TakePeopleOut;
use App\ApiRoutes;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Events\AsksAboutReplays;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Retention\PrunesExpiredData;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\ConflictException;
use App\Exceptions\RecorderRejectedException;
use App\Http\Controllers\API\EventRoomApiController;
use App\Jobs\CheckRecordingParts;
use App\Jobs\HoldFilmsBack;
use App\Jobs\TellAboutFilms;
use App\Jobs\TellThatAFilmIsGone;
use App\Jobs\WriteRemoval;
use App\Mail\ReplayNotice;
use App\Models\Community;
use App\Models\Event as EventModel;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationSpaceLevel;
use App\Models\Post;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\ReplayRequest;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\FeatureParts;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmMessages;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\ReplayRequests;
use App\Support\NotificationAccess;
use App\Support\Removals\ApplyRemovals;
use App\Support\Removals\RemovalLine;
use App\Support\Removals\RemovalList;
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
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\NewFileWriters;
use Visus\Cuid2\Cuid2;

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
 * The lines of the team about the film itself. The one that says that somebody went out is in YourPartInTheFilmTest
 *
 * @return Builder<Notification>
 */
function tmoAboutFilm(): Builder
{
    return Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->whereNot('dedupe_key', FilmMessages::KEY_OF_OUT.test()->event->id);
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

test('the list has each event of the person, with what they can do there', function () {
    $films = tmoThreeFilms($this);
    $films['gone']->event->update(['host_id' => $this->c['other']->id]);
    $list = tmoCall('GET', ApiRoutes::path(ApiRoutes::USER_RECORDINGS), 'other')->assertOk()->json('data');
    expect(array_column($list, 'can_manage_replay', 'event'))->toEqualCanonicalizing([$this->event->cuid => false, $films['gone']->event->cuid => true, $films['making']->event->cuid => false])
        ->and(array_column($list, 'can_manage_replay', 'event')[$films['gone']->event->cuid])->toBeTrue();
});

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
    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password', 'replays' => 'leave']);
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
    // A yes to the notice of before holds for this session, and the way out is the same (RecordingNotice)
    RecordingPerson::query()->update(['notice_version' => '1-30']);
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
    expect($this->event->fresh()->replayVersion())->not->toBe($seen)->and(FilmMessages::ofLine(tmoAboutFilm()->sole()))->toContain('will be deleted');
    // A second person changes only the names, and the team hears it too. The check of the files sends the same event
    Event::fake([ReplayChanged::class]);
    Queue::fake([CheckRecordingParts::class]);
    tmoSelf('other')->assertOk();
    Event::assertNotDispatched(ReplayChanged::class);
    tmoSelf('member')->assertOk();
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => true, 'expected_version' => $seen])
        ->assertConflict()->assertJsonPath('message', 'The replay changed meanwhile, and nothing was saved. A person went out of it. It cannot be published any more, and it has a last day.');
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
        ->and(FilmMessages::ofLine(tmoAboutFilm()->where('user_id', $this->c['host']->id)->sole()))->toContain('is deleted, because a person went out of it');
});

test('after the last person there is no replay, and nobody reads that one comes', function () {
    $film = ($this->stored)();
    $this->event->update(['replay_notified_at' => now()]);
    $film->people()->where('user_id', '!=', $this->c['other']->id)->delete();
    tmoSelf('other')->assertOk()->assertJsonPath('data.replay', 'deleted')->assertJsonPath('data.in_the_replay', false);

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('empty')->path->toBeNull()
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'member')->json('data.state'))->not->toBe('again')
        ->and(tmoAboutFilm()->pluck('user_id')->all())->toBe([$this->c['host']->id]);
});

test('a person whose account is gone stays in the replay, so they count as somebody who is left', function () {
    $film = ($this->stored)();
    $film->people()->where('user_id', $this->c['member']->id)->update(['user_id' => null]);
    expect(tmoMine('other'))->toMatchArray(['is_alone' => false, 'can_be_made_again' => false]);
    tmoSelf('other')->assertOk()->assertJsonPath('data.replay', 'not_published')->assertJsonPath('data.kept_by_team', true);

    expect($film->refresh())->state->toBe(KnowiiReplayState::Ready)->path->not->toBeNull()->goes_at->not->toBeNull();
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

test('a replay with a file that is gone is deleted with an account that goes out of it, and nobody waits for another one', function () {
    $film = ($this->stored)();
    $file = RecordingTrack::query()->where('user_id', $this->c['member']->id)->sole()->file;
    Storage::disk(RecordingList::DISK)->delete(RecordingList::FOLDER."/{$this->recording->cuid}/{$file}");
    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'take_out']);

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->toBe(KnowiiFilmProblem::TakenOut)->path->toBeNull();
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
    $line = tmoAboutFilm()->sole();
    expect($line->user_id)->toBe($this->c['host']->id)->and(FilmMessages::ofLine($line))->toBe("The film of \u{2068}{$this->event->title}\u{2069} is ready, and it waits for you to publish it");
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['published' => true])->assertOk();
    expect(tmoWatches())->toBeTrue()->and($reads())->toBe('published');
})->with(['one person' => false, 'and another one before the film is stored' => true]);

// What the team reads
// ---------------------------------------------------------------------------------------------------------------------
test('a replay that fails after somebody went out tells the team, and one that cannot be made again is never called ready', function () {
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    expect(tmoAboutFilm()->count())->toBe(0);
    ($this->minute)();
    $film->refresh()->update(['tries' => FilmMaking::TRIES - 1]);
    FilmMaking::failed($film);
    expect(tmoAboutFilm()->pluck('user_id')->all())->toBe([$this->c['host']->id])
        ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team'))->toMatchArray(['state' => 'failed', 'can_try_again' => true]);
    // The film comes back by itself after another try
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['state' => 'waiting', 'expected_version' => $this->event->fresh()->replayVersion()])->assertOk();
    ($this->made)();
    app(FinishesFilms::class)->finish();
    expect(tmoWatches())->toBeTrue();

    // The message about a new film can run after the person went out
    Notification::query()->delete();
    FilmsThatGo::begin($film->refresh(), now());
    FilmMessages::tell($film->id);
    expect(FilmMessages::ofLine(Notification::query()->sole()))->not->toContain('ready');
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
    foreach (['host', 'owner', 'admin'] as $reader) {
        expect($mine($reader))->toBeNull();
    }
    // Without a yes there is one thing to do here: to say that they did not agree
    expect($mine('moderator'))->toMatchArray(['agreed_at' => null, 'in_the_replay' => false, 'can_ask' => true]);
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
    // Nobody knows who is in this one. A person who went out can still be in it, and tells the host there
    foreach (['other' => true, 'member' => false] as $reader => $canAsk) {
        expect(tmoMine($reader))->toMatchArray(['replay' => 'other', 'in_the_replay' => false, 'kept_by_team' => false, 'can_ask' => $canAsk])
            ->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), $reader)->json('data'))->toMatchArray(['state' => 'published', 'mine' => $canAsk ? tmoMine($reader) : null]);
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
    // Whoever went out is not somebody else in it, also when the film of the team still shows them
    expect(tmoMine('member')['is_alone'])->toBeTrue();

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
    // The line for a restore ends this yes too, and the job writes it although the yes is in the database by now
    $line = array_last(RemovalList::read()[0]);
    expect($line->at->gte(RecordingPerson::query()->where('user_id', $this->c['member']->id)->whereNull('taken_out_at')->sole()->agreed_at))->toBeTrue();
    Storage::disk(RemovalList::DISK)->delete($line->name());
    (new WriteRemoval($line))->handle();
    expect(Storage::disk(RemovalList::DISK)->exists($line->name()))->toBeTrue();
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
        // Without Reverb, the tests write each broadcast in the log: the person hears it on their own channel
        if (! str_starts_with($line->message, 'Broadcasting [')) {
            $lines[] = $line->message.' '.json_encode($line->context);
        }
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
            'their account is deleted' => fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password', 'replays' => 'leave']),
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
        $deadlocks = static fn (): mixed => DB::table('pg_stat_database')->whereRaw('datname = current_database()')->value('deadlocks');
        $before = $deadlocks();
        $isOutFirst ? NewFileWriters::together($out, $standsAt, $act) : NewFileWriters::together($act, $standsAt, $out);
        // Each of the two goes through at its first attempt: the database had to stop none of them
        $what === 'they become the owner' ? expect($deadlocks())->toBe($before, 'the database stopped one of the two') : null;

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
    // The change of the owner has the community, and the press has the account: none of them waits for the other without an end
    ['they become the owner', '/^select \* from "users" .* for (no key )?update$/', false],
    ['somebody publishes it', '/^update "replays"/', true],
    ['somebody publishes it', '/^update "replays"/', false],
]);

/**
 * The act runs in a process that stops by force before its statement or commit number 1, 2, 3 ..., each time from the start, until it comes to its end
 *
 * @param  Closure(int): void  $after  What holds after each stop, and the way back
 * @return int How many times it was stopped
 */
function tmoKilledAtEachStep(Closure $act, Closure $after): int
{
    for ($step = 1; ; $step++) {
        $now = 0;
        $next = static function () use (&$now, $step): void {
            ++$now === $step ? posix_kill(getmypid(), SIGKILL) : null;
        };
        $signal = NewFileWriters::end(NewFileWriters::process($act, static function () use ($next): void {
            DB::beforeExecuting($next);
            Event::listen(TransactionCommitting::class, $next);
        }));
        if ($signal !== SIGKILL) {
            expect($signal)->toBe(SIGTERM);

            return $step - 1;
        }
        $after($step);
    }
}

test('stopped by force at any step, the person is wholly in or wholly out, and what is left is done within a minute', function (bool $canBeMadeAgain) {
    withoutTestTransaction(function () use ($canBeMadeAgain): void {
        tmoSetUp($this);
        $film = ($this->stored)();
        [$row, $bytes] = [$film->only(['disk', 'path', 'size_bytes', 'duration_ms', 'published_at', 'recordings']), Storage::disk('replays')->get($film->path)];
        $canBeMadeAgain ? null : $this->recording->update(['ended_at' => now()->subDays(29)->subHour()]);
        $out = function (): void {
            // The line for a restore waits in the database, as on a server
            config()->set('queue.default', 'database');
            app(TakesPeopleOut::class)->takeOutOneself($this->c['other']->fresh(), $this->event->cuid);
        };
        $states = ['in' => 0, 'out' => 0];
        DB::table('jobs')->delete();
        $steps = tmoKilledAtEachStep($out, function (int $step) use ($film, $row, $bytes, &$states): void {
            $isOut = RecordingPerson::query()->whereNotNull('taken_out_at')->exists();
            $states[$isOut ? 'out' : 'in']++;
            expect(tmoWatches())->toBe(! $isOut, "step {$step}")->and(tmoCounts())->toBe(! $isOut, "step {$step}")
                ->and(DB::table('jobs')->where('payload', 'like', '%WriteRemoval%')->count())->toBe($isOut ? 1 : 0, "step {$step}");
            DB::table('jobs')->delete();
            if ($isOut) {
                tmoNeverComesBack('other');
                // As it was before, for the next step
                RecordingPerson::query()->update(['taken_out_at' => null]);
                Storage::disk('replays')->put($row['path'], $bytes);
                recordingFiles($this->recording, [['member', 1], ['other', 1]]);
                RecordingParts::check($this->recording->refresh());
                $film->refresh()->update([...$row, 'state' => 'ready', 'taken_out_at' => null, 'goes_at' => null, 'goes_told' => 0, 'tries' => 0, 'waiting_since' => null]);
                $film->people()->firstOrCreate(['user_id' => $this->c['other']->id]);
            }
        });
        expect($steps)->toBeGreaterThan(20)->and($states['in'])->toBeGreaterThan(10)->and($states['out'])->toBeGreaterThan(0)->and(tmoCounts())->toBeFalse();
        DB::table('jobs')->delete();
        tmoNeverComesBack('other');
    });
})->with(['a film that is made again' => true, 'a film that cannot be made again' => false]);

// The last day of a film that cannot be made again
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A stored film that `other` went out of, whose recording is gone
 */
function tmoGoing(object $test, bool $isPublished = true): Replay
{
    $film = ($test->stored)($isPublished);
    $test->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    tmoSelf('other')->assertOk();

    return $film->refresh();
}

/**
 * The emails about the end of a replay, as "reader: which one"
 *
 * @return list<string>
 */
function tmoMails(): array
{
    $name = static fn (ReplayNotice $mail): string => (string) array_find_key(test()->c, static fn (object $one): bool => $one instanceof User && $one->is($mail->reader));

    return Mail::queued(ReplayNotice::class)->map(static fn (ReplayNotice $mail): string => $name($mail).': '.$mail->about)->values()->all();
}

/**
 * The lines of this person about a replay, in the words of the bell, without the one that somebody went out (YourPartInTheFilmTest)
 *
 * @return list<array{kind: string, message: string, goes_at: ?string}>
 */
function tmoLines(string $reader): array
{
    $lines = array_filter(tmoCall('GET', ApiRoutes::path(ApiRoutes::NOTIFICATIONS), $reader)->assertOk()->json('data'), static fn (array $line): bool => in_array($line['kind'], ['event_recording', 'replay_gone'], true) && preg_match('/^A person went out of the replay of .+\. Delete each copy/u', $line['message']) !== 1);

    return array_values(array_map(static fn (array $line): array => ['kind' => $line['kind'], 'message' => str_replace(test()->event->title, 'X', strtr($line['message'], ["\u{2068}" => '', "\u{2069}" => ''])), 'goes_at' => $line['goes_at']], $lines));
}

test('a film that cannot be made again goes after seven days, by itself, and everybody reads the same day', function () {
    Mail::fake();
    $this->event->update(['replay_notified_at' => now()]);
    $film = tmoGoing($this);
    $end = $film->taken_out_at->copy()->addDays(7);
    $team = static fn (): array => tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host')->json('data.team');
    expect($team()['goes_at'])->toBe($end->toJSON())->and(tmoMine('other'))->toMatchArray(['kept_by_team' => true, 'goes_at' => $end->toJSON(), 'replay' => 'not_published'])
        // Who is still in it has no day, and no member reads one
        ->and(tmoMine('member')['goes_at'])->toBeNull()->and(tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'moderator')->getContent())->not->toContain('goes_at');

    // A second person moves nothing
    $this->travelTo($end->copy()->subDays(3));
    tmoSelf('member')->assertOk();
    expect($team()['goes_at'])->toBe($end->toJSON());

    $this->travelTo($end->copy()->subSecond());
    expect(app(PrunesExpiredData::class)->prune(true)['replays_taken_out'])->toBe(0)->and(tmoWatches('host'))->toBeTrue();
    $this->travelTo($end);
    // Nobody gets it from this moment on, also when no minute came yet
    expect(app(PrunesExpiredData::class)->prune(true)['replays_taken_out'])->toBe(1)->and(tmoWatches('host'))->toBeFalse()->and($team()['film'])->toBeNull()->and($film->refresh()->path)->not->toBeNull();
    $path = $film->path;
    expect(app(PrunesExpiredData::class)->prune()['replays_taken_out'])->toBe(1);

    foreach ([0, 1, 40] as $days) {
        $this->travel($days)->days();
        ($this->minute)();
        expect($team())->toMatchArray(['state' => 'failed', 'reason' => 'taken_out', 'goes_at' => null, 'taken_out_at' => null, 'can_try_again' => false, 'film' => null, 'people' => null])
            ->and(tmoMine('other'))->toMatchArray(['kept_by_team' => false, 'goes_at' => null, 'replay' => 'deleted'])->and(tmoWatches('host'))->toBeFalse()
            ->and(ReplayPerson::query()->count())->toBe(0);
    }
    $this->artisan('storage:settle')->assertSuccessful();
    expect(Storage::disk('replays')->exists($path))->toBeFalse();
});

test('the team hears the day at once and two days before it, and whoever went out hears the end: each one time', function () {
    Mail::fake();
    $film = tmoGoing($this);
    $end = $film->goes_at->toJSON();
    $goes = [['kind' => 'event_recording', 'message' => 'A person went out of the replay of X, so it will be deleted', 'goes_at' => $end]];
    $again = function () use ($film): void {
        // The job of the first moment runs once more, and the minutes go on
        FilmMessages::tell($film->id);
        ($this->minute)();
        ($this->minute)();
    };
    $again();
    expect(tmoLines('host'))->toBe($goes)->and(tmoLines('owner'))->toBe([])->and(tmoLines('other'))->toBe([])->and(tmoMails())->toBe(['host: goes']);
    $first = tmoAboutFilm()->sole()->id;

    // Read or not, the second one is news again
    Notification::query()->update(['read_at' => now()]);
    $this->travelTo($film->goes_at->copy()->subDays(2)->subMinutes(2));
    ($this->minute)();
    expect(tmoMails())->toBe(['host: goes']);
    $again();
    expect(tmoLines('host'))->toBe($goes)->and(tmoAboutFilm()->sole()->id)->not->toBe($first)
        ->and(tmoMails())->toBe(['host: goes', 'host: goes_soon']);

    // They left the community meanwhile
    app(RemovesCommunityMembers::class)->remove($this->c['owner']->fresh(), $this->c['community']->fresh(), $this->c['other']->cuid);
    $this->travelTo($film->goes_at);
    ($this->minute)();
    ($this->minute)();
    // The team knew the day: its line goes with the film, and there is no third one
    expect(tmoLines('host'))->toBe([])
        ->and(tmoLines('other'))->toBe([['kind' => 'replay_gone', 'message' => 'The replay of X that you were in is deleted', 'goes_at' => null]])
        ->and(tmoMails())->toBe(['host: goes', 'host: goes_soon', 'other: gone']);
    // The access rule asks nothing of this line
    NotificationAccess::prune(Notification::query());
    TellThatAFilmIsGone::dispatch($this->event->id, [$this->c['other']->id], substr(hash('sha256', $film->path), 0, 16));
    expect(tmoLines('other'))->toHaveCount(1)->and(tmoMails())->toHaveCount(3);
});

test('a server that was away for days tells the day once, and a message that was lost comes with the next minute', function () {
    Mail::fake();
    Queue::fake([TellAboutFilms::class]);
    $film = tmoGoing($this);
    expect(tmoLines('host'))->toBe([]);
    ($this->minute)();
    expect(tmoMails())->toBe(['host: goes']);

    $film->refresh()->update(['goes_told' => 0]);
    $this->travelTo($film->goes_at->copy()->subDay());
    ($this->minute)();
    ($this->minute)();
    expect(tmoMails())->toBe(['host: goes', 'host: goes_soon']);
    // Too late to say a day
    $film->refresh()->update(['goes_told' => 0]);
    $this->travelTo($film->goes_at);
    FilmMessages::tell($film->id);
    expect(tmoMails())->toHaveCount(2);
});

test('no line of a member says that the film has a last day', function () {
    tmoGoing($this);
    foreach (['member' => 'event_changed', 'moderator' => 'event_replay', 'other' => 'replay_gone'] as $who => $kind) {
        Notification::factory()->create(['user_id' => $this->c[$who]->id, 'kind' => $kind, 'comment_id' => null, 'actor_id' => null, 'event_id' => $this->event->id, 'event_change' => $kind === 'event_changed' ? 'moved' : null,
            'community_id' => $this->c['community']->id, 'space_id' => $kind === 'replay_gone' ? null : $this->event->space_id]);
        $line = collect(tmoCall('GET', ApiRoutes::path(ApiRoutes::NOTIFICATIONS), $who)->assertOk()->json('data'))->where('kind', $kind)->sole();
        expect($line['goes_at'])->toBeNull($kind);
    }
});

test('the end is told in the card of a long absence too, with no end time of an event that the person may not see any more', function () {
    $film = tmoGoing($this);
    $this->travelTo($film->goes_at);
    ($this->minute)();
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);
    $line = collect(tmoCall('GET', $path.'?since='.now()->subDays(8)->toDateString(), 'other')->assertOk()->json('data.lines'))->sole();
    expect($line)->toMatchArray(['event_ends_at' => null, 'excerpt' => ''])->and($line['message'])->toContain('that you were in is deleted');
});

test('a second film of the same event that goes takes the place of the line about the first one, and has its own email', function () {
    Mail::fake();
    foreach (['first', 'second', 'second'] as $film) {
        $this->travel(1)->days();
        FilmMessages::tellGone($this->event->id, $this->c['other']->id, $film);
    }
    $line = Notification::query()->where('kind', KnowiiNotificationKind::ReplayGone)->sole();
    expect($line->dedupe_key)->toBe('replay_gone:second:'.$this->event->id)->and($line->created_at->toJSON())->toBe(now()->subDay()->startOfSecond()->toJSON())
        ->and(tmoMails())->toBe(['other: gone', 'other: gone']);
});

test('seven days are seven times 24 hours over a change of the clocks, and a clock that goes back tells nothing twice', function () {
    Mail::fake();
    foreach (['2026-10-22T10:00:00Z' => '2026-10-29T11:00:00+01:00', '2027-03-25T10:00:00Z' => '2027-04-01T12:00:00+02:00'] as $out => $end) {
        $this->travelTo(new DateTimeImmutable($out));
        $film = Replay::factory()->film()->create();
        FilmsThatGo::begin($film, now());
        expect($film->refresh()->goes_at->copy()->setTimezone('Europe/Brussels')->toIso8601String())->toBe($end);
        $film->delete();
    }
    $this->travelTo(new DateTimeImmutable('2026-11-10T09:00:00Z'));
    $film = tmoGoing($this);
    foreach ([$film->goes_at->copy()->subDay(), $film->taken_out_at->copy()->addHour(), $film->goes_at->copy()->subDay()] as $now) {
        $this->travelTo($now);
        ($this->minute)();
        expect($film->refresh()->path)->not->toBeNull()->and(tmoMails())->toBe(['host: goes', 'host: goes_soon']);
    }
});

test('nobody hears that a film is deleted while it is still there, whoever else goes out of it', function () {
    Mail::fake();
    $film = tmoGoing($this);
    tmoSelf('member')->assertOk();
    ($this->minute)();
    expect($film->refresh()->path)->not->toBeNull()->and(tmoLines('other'))->toBe([])->and(tmoLines('member'))->toBe([])->and(tmoMails())->toBe(['host: goes']);
    $this->travelTo($film->goes_at);
    ($this->minute)();
    expect(tmoLines('other'))->toHaveCount(1)->and(tmoLines('member'))->toHaveCount(1)->and(tmoMails())->toEqualCanonicalizing(['host: goes', 'other: gone', 'member: gone']);
});

test('without a confirmed address there is the line, and no email waits', function () {
    Mail::fake();
    $this->c['host']->forceFill(['email_verified_at' => null])->save();
    $this->c['other']->forceFill(['email_verified_at' => null])->save();
    $film = ($this->stored)();
    $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    app(TakesPeopleOut::class)->takeOut($this->c['owner']->fresh(), $this->event->fresh(), $this->c['other']->cuid);
    $this->travelTo($film->refresh()->goes_at);
    ($this->minute)();
    expect(Notification::query()->where('user_id', $this->c['other']->id)->where('kind', KnowiiNotificationKind::ReplayGone)->exists())->toBeTrue()->and(tmoMails())->toBe([]);
});

test('a film whose end fails does not hold the end of the others, and goes with the next minute', function () {
    $first = tmoGoing($this);
    $event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $second = Replay::factory()->of($event)->film()->create(['source' => KnowiiReplaySource::Recording, 'recordings' => [], 'published_at' => null, 'taken_out_at' => now(), 'goes_at' => $first->goes_at->copy()->addMinute()]);
    $this->travelTo($second->goes_at);
    $isBroken = false;
    DB::beforeExecuting(static function (string $query, array $bindings) use (&$isBroken, $first): void {
        if (! $isBroken && str_contains($query, 'from "events"') && str_contains($query, 'for update') && in_array($first->event_id, $bindings, true)) {
            $isBroken = true;
            throw new RuntimeException('This one cannot go now');
        }
    });
    expect(FilmsThatGo::prune(false))->toBe(1)->and($isBroken)->toBeTrue()->and($first->refresh()->path)->not->toBeNull()->and($second->refresh()->path)->toBeNull();
    expect(FilmsThatGo::prune(false))->toBe(1)->and($first->refresh()->path)->toBeNull();
});

test('a server that was away for the whole time says at least that the film is gone, and only then', function (bool $isAway) {
    Mail::fake();
    Queue::fake([TellAboutFilms::class]);
    $film = tmoGoing($this);
    $isAway ? null : ($this->minute)();
    $before = Queue::pushed(TellAboutFilms::class)->count();
    $this->travelTo($film->goes_at->copy()->addDays(2));
    ($this->minute)();
    $jobs = Queue::pushed(TellAboutFilms::class)->slice($before);
    expect($film->refresh()->path)->toBeNull()->and($jobs)->toHaveCount($isAway ? 1 : 0);
    $jobs->each(static fn (TellAboutFilms $job) => app()->call([$job, 'handle']));
    expect(tmoLines('host'))->toBe($isAway ? [['kind' => 'event_recording', 'message' => 'The replay of X is deleted, because a person went out of it. Delete each copy that you downloaded', 'goes_at' => null]] : [])
        // No email says a day that is over
        ->and(tmoMails())->toBe($isAway ? ['other: gone'] : ['host: goes', 'other: gone']);
})->with(['away' => true, 'there' => false]);

test('a film that somebody went out of before this version gets its seven days from the update on, and the way back works', function () {
    $film = tmoGoing($this);
    $migration = require database_path('migrations/2027_01_18_100000_say_when_a_replay_goes.php');
    $migration->down();
    expect(DB::table('replays')->value('taken_out_at'))->not->toBeNull();
    Mail::fake();
    $this->travel(3)->days();
    $now = now();
    $migration->up();
    expect($film->refresh()->goes_at->toJSON())->toBe($now->copy()->addDays(7)->startOfSecond()->toJSON())->and($film->goes_told)->toBe(0);
    // The team hears its day with the next minute
    ($this->minute)();
    expect(tmoMails())->toBe(['host: goes']);
    // Back again, also with a film that is gone by then
    $this->travelTo($film->goes_at);
    ($this->minute)();
    $migration->down();
    expect(DB::table('replays')->sole()->failed_reason)->toBe('expired');
    $migration->up();
});

test('who muted the space gets the emails about the last day, and no line', function () {
    Mail::fake();
    NotificationSpaceLevel::query()->create(['user_id' => $this->c['host']->id, 'space_id' => $this->event->space_id, 'level' => 'none']);
    $film = tmoGoing($this);
    ($this->minute)();
    $this->travelTo($film->goes_at->copy()->subDay());
    ($this->minute)();
    ($this->minute)();
    expect(tmoLines('host'))->toBe([])->and(tmoMails())->toBe(['host: goes', 'host: goes_soon']);
});

test('an error of the films that are made does not hold the last day back', function () {
    Mail::fake();
    $film = tmoGoing($this);
    $this->travelTo($film->goes_at);
    $isBroken = false;
    DB::beforeExecuting(static function (string $query) use (&$isBroken): void {
        // The first step of the films that are made
        if (! $isBroken && str_starts_with($query, 'select distinct') && str_contains($query, '"recordings"')) {
            $isBroken = true;
            throw new RuntimeException('The database refuses this one');
        }
    });
    ($this->minute)();
    expect($isBroken)->toBeTrue()->and($film->refresh()->path)->toBeNull()->and(tmoMails())->toContain('other: gone');
});

test('the email offers a link only where one can be added, and says only what is so', function (array $event, bool $canAddLink) {
    tmoGoing($this, isPublished: false);
    $this->event->update($event);
    $text = html_entity_decode(new ReplayNotice($this->c['host']->fresh(), $this->event->fresh(), ReplayNotice::GOES)->render());
    expect(str_contains($text, 'add your new film as a link'))->toBe($canAddLink)->and($text)->toContain('cut the person out with another tool')
        // The members never had this one
        ->toContain('The members cannot watch it.')->not->toContain('any more');
})->with([
    'over' => [[], true],
    'cancelled' => [['state' => 'cancelled'], false],
    'moved to a later day' => [['starts_at' => '2026-12-10 10:00:00', 'ends_at' => '2026-12-10 11:00:00'], false],
]);

test('the emails say the day in the zone of the reader, what to do, and never who went out or did not agree', function (string $about, array $words, array $film = [], array $event = []) {
    if (str_starts_with($about, 'asked')) {
        ($this->stored)();
        tmoAsk(input: ['sentence' => 'My secret'])->assertOk();
        ReplayRequest::query()->update(['due_at' => '2027-01-07 23:30:00']);
        // The one of somebody whose day is over says nothing about this one
        tmoSecondAsks($this);
        ReplayRequest::query()->latest('id')->first()->update(['due_at' => now()->subDay()]);
        Replay::query()->update($film);
        $this->event->update($event);
    } else {
        tmoGoing($this)->update(['goes_at' => '2027-01-07 23:30:00']);
    }
    $reader = $this->c[$about === 'gone' ? 'other' : 'host']->fresh();
    $reader->forceFill(['time_zone' => 'Europe/Brussels'])->save();
    $mail = new ReplayNotice($reader, $this->event->fresh(), $about);
    $text = html_entity_decode($mail->render()).$mail->subject;
    foreach ($words as $word) {
        expect($text)->toContain($word);
    }
    expect($text)->not->toContain($this->c['other']->name)->not->toContain($this->c['other']->username)->not->toContain($this->c['moderator']->name)->not->toContain('My secret')->and($mail->refusal($reader))->toBeNull();

    // Another host runs the event by now
    $this->event->update(['host_id' => $this->c['member']->id]);
    expect(new ReplayNotice($reader, $this->event->fresh(), $about)->refusal($reader))->toBe($about === 'gone' ? null : ReplayNotice::OVER);
    $this->event->update(['host_id' => $this->c['host']->id]);
    // Nothing to do any more
    app(RemovesReplays::class)->remove($this->c['host']->fresh(), $this->event->fresh());
    expect($mail->refusal($reader))->toBe($about === 'gone' ? null : ReplayNotice::OVER);
})->with([
    ['goes', ['will be deleted on 8 January 2027', '8 January 2027 at 00:30 (Europe/Brussels).', 'add your new film as a link', 'It comes once more, two days before the end.']],
    ['goes_soon', ['Reminder: the replay of', '8 January 2027', 'It is the last one about this replay.']],
    ['asked', ['Answer by 8 January 2027', 'from 8 January 2027 at 00:30 (Europe/Brussels) on.', 'We do not delete it', 'it comes once more']],
    ['asked', ['Members cannot watch it now. From 8 January 2027 on,'], ['published_at' => null]],
    ['asked', ['Members cannot watch it, because another person went out of it.'], ['published_at' => null, 'taken_out_at' => '2026-11-10 09:00:00', 'goes_at' => '2026-11-17 09:00:00']],
    ['asked', ['change the link to a video without them, and then say so in your answer', 'or remove the replay'], ['source' => 'link', 'url' => 'https://example.com/cut', 'disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null, 'recordings' => null]],
    ['asked', ['Members cannot watch it now. From 8 January 2027 on,', 'remove the replay: you can change its link only when the event is published and over.'], ['source' => 'link', 'url' => 'https://example.com/cut', 'disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null, 'recordings' => null], ['state' => 'cancelled']],
    ['asked_soon', ['Reminder: answer by 8 January 2027', 'We do not delete it', 'You got this email because you run this event. Everybody who runs it gets this one.']],
    ['gone', ['that you were in is deleted', 'until you went out or the people who run the event took you out', 'we cannot delete that copy', 'You do not have to do anything.', '#recordings']],
]);

test('a link takes the place of the film, before its last day and after it', function (bool $isOver) {
    Mail::fake();
    $film = tmoGoing($this);
    $path = $film->path;
    $seen = $this->event->fresh()->replayVersion();
    if ($isOver) {
        $this->travelTo($film->goes_at);
        ($this->minute)();
        // The page of before reads which one won
        tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['url' => 'https://example.com/cut', 'expected_version' => $seen])
            ->assertConflict()->assertJsonPath('message', 'The replay changed meanwhile, and nothing was saved. It is deleted now, because a person went out of it.');
        $seen = $this->event->fresh()->replayVersion();
    }
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['url' => 'https://example.com/cut', 'expected_version' => $seen])
        ->assertOk()->assertJsonPath('data.url', 'https://example.com/cut')->assertJsonPath('data.team.goes_at', null)->assertJsonPath('data.team.film', null);

    $this->travel(8)->days();
    ($this->minute)();
    expect($film->refresh())->source->toBe(KnowiiReplaySource::Link)->state->toBe(KnowiiReplayState::Ready)->published_at->not->toBeNull()->recordings->toBeNull()->path->toBeNull()
        ->and(ReplayPerson::query()->count())->toBe(0)->and(tmoLines('other'))->toHaveCount(1)->and(tmoLines('host'))->toBe([])->and(tmoMine('other'))->toMatchArray(['kept_by_team' => false, 'replay' => 'other'])
        ->and(array_count_values(tmoMails())['other: gone'])->toBe(1)
        // The card "Catch up" says which line it is: it leads to their list of recordings
        ->and(tmoCall('GET', "/api/v1/communities/{$this->c['community']->cuid}/catch-up?since=".now()->subDay()->toDateString(), 'other')->assertOk()->json('data.lines.0'))
        ->toMatchArray(['notification_kind' => 'replay_gone', 'event_starts_at' => null, 'event_ends_at' => null]);
    // The line stays with the person when they leave the community
    app(RemovesCommunityMembers::class)->remove($this->c['owner']->fresh(), $this->c['community']->fresh(), $this->c['other']->cuid);
    expect(tmoLines('other'))->toHaveCount(1);
    // The title and the date of the event, and nothing else of a place that they do not see any more
    $this->event->update(['body_html' => '<p>For the team alone</p>']);
    tmoCall('GET', ApiRoutes::path(ApiRoutes::NOTIFICATIONS), 'other')->assertOk()->assertJsonPath('data.0.kind', 'replay_gone')->assertJsonPath('data.0.excerpt', '')->assertJsonPath('data.0.event_ends_at', null)->assertDontSee('For the team alone');
    $this->artisan('storage:settle')->assertSuccessful();
    expect(Storage::disk('replays')->exists($path))->toBeFalse();
})->with(['before' => false, 'after' => true]);

test('a link never takes the place of a film that nobody went out of', function () {
    ($this->stored)();
    tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), 'host', input: ['url' => 'https://example.com/cut'])->assertUnprocessable()->assertJsonPath('message', SaveReplay::REMOVE_FIRST_MESSAGE);
});

test('the exports say the last day, and the film is not in the one of the community', function () {
    $film = tmoGoing($this);
    $end = $film->goes_at->toIso8601String();
    $read = static function (string $archive, string $file): array {
        $zip = new ZipArchive;
        $zip->open($archive);
        $names = array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1));

        return [json_decode((string) $zip->getFromName($file), true), array_filter($names, static fn (string $name): bool => str_contains($name, '.mp4'))];
    };
    [$mine] = $read(app(ExportsUsers::class)->export($this->c['other']->fresh()), 'activity.json');
    [$theirs] = $read(app(ExportsUsers::class)->export($this->c['member']->fresh()), 'activity.json');
    [$events, $films] = $read(app(ExportsCommunities::class)->export($this->c['community']->fresh(), withFilms: true), 'events.json');

    expect($mine['recordings'][0])->toMatchArray(['in_the_replay' => false, 'replay_deleted_at_the_latest' => $end])
        ->and($theirs['recordings'][0])->toMatchArray(['in_the_replay' => true, 'replay_deleted_at_the_latest' => null])
        ->and($events['events'][0])->toMatchArray(['replay_file' => null, 'replay_deleted_at_the_latest' => $end])->and($films)->toBe([]);
});

test('an act of the team in the last second wins or loses, and never half of it', function (string $what, string $standsAt, bool $isEndFirst) {
    withoutTestTransaction(function () use ($what, $standsAt, $isEndFirst): void {
        tmoSetUp($this);
        $film = tmoGoing($this);
        $seen = $this->event->fresh()->replayVersion();
        $this->travelTo($film->goes_at);
        $host = $this->c['host']->fresh();
        $end = static fn () => FilmsThatGo::prune(false);
        // The page of before: it is refused when the end was first
        $loses = static fn (Closure $act): Closure => static fn () => $isEndFirst ? expect($act)->toThrow(ConflictException::class, 'It is deleted now') : $act();
        $act = match ($what) {
            'a link' => $loses(fn () => app(SavesReplays::class)->save($host, $this->event->fresh(), ['url' => 'https://example.com/cut', 'expected_version' => $seen])),
            'a delete' => $loses(fn () => app(RemovesReplays::class)->remove($host, $this->event->fresh(), ['expected_version' => $seen])),
            'another person goes out' => fn () => app(TakesPeopleOut::class)->takeOutOneself($this->c['member']->fresh(), $this->event->cuid),
            'the end' => $end,
        };
        $isEndFirst ? NewFileWriters::together($end, $standsAt, $act) : NewFileWriters::together($act, $standsAt, $end);

        $now = Replay::query()->first();
        expect($now?->state)->toBe(match (true) {
            $isEndFirst, $what === 'another person goes out' => KnowiiReplayState::Failed,
            $what === 'a link' => KnowiiReplayState::Ready,
            default => null,
        })->and($now?->path)->toBeNull()->and(Notification::query()->where('kind', KnowiiNotificationKind::ReplayGone)->where('user_id', $this->c['other']->id)->count())->toBe(1);
    });
})->with([
    ['a link', '/^update "replays"/', true],
    ['a link', '/^update "replays"/', false],
    ['a delete', '/^update "replays"/', true],
    ['a delete', '/^delete from "replays"/', false],
    ['another person goes out', '/^update "replays"/', true],
    ['another person goes out', '/^UPDATE recording_people/', false],
    ['the end', '/^update "replays"/', true],
]);

test('stopped by force at any step, the film is there or gone, with one message about it', function () {
    withoutTestTransaction(function (): void {
        // The messages wait in the database, as on a server
        config()->set('queue.default', 'database');
        tmoSetUp($this);
        $film = tmoGoing($this);
        $row = $film->only(['disk', 'path', 'size_bytes', 'duration_ms', 'recordings', 'taken_out_at', 'goes_at']);
        // The message to the team: counted, written and sent, or nothing of it
        $team = fn (): array => [$film->refresh()->goes_told, Notification::query()->where('user_id', $this->c['host']->id)->count(), MailDelivery::query()->where('user_id', $this->c['host']->id)->count()];
        tmoKilledAtEachStep(static fn () => FilmMessages::tell($film->id), static fn (int $step) => expect($team())->toBeIn([[0, 0, 0], [1, 1, 1]], "step {$step}"));
        expect($team())->toBe([1, 1, 1]);
        $this->travelTo($film->goes_at);
        $waiting = static fn (): int => DB::table('jobs')->where('payload', 'like', '%TellThatAFilmIsGone%')->count();
        $ends = 0;
        $steps = tmoKilledAtEachStep(static fn () => FilmsThatGo::prune(false), function (int $step) use ($film, $row, $waiting, &$ends): void {
            $isGone = $film->refresh()->path === null;
            expect([$film->state->value, $film->goes_at === null, $waiting()])->toBe($isGone ? ['failed', true, 1] : ['ready', false, 0], "step {$step}");
            if ($isGone) {
                $ends++;
                expect(FilmsThatGo::prune(false))->toBe(0)->and($waiting())->toBe(1);
                DB::table('jobs')->delete();
                $film->update([...$row, 'state' => 'ready', 'failed_reason' => null]);
                $film->people()->createMany([['user_id' => $this->c['member']->id], ['user_id' => $this->c['other']->id]]);
            }
        });
        expect($steps)->toBeGreaterThan(10)->and($ends)->toBeGreaterThan(0)->and($film->refresh()->path)->toBeNull()->and($waiting())->toBe(1);
        // The message itself: a stop leaves no line without its email, and a second run writes nothing twice
        $told = fn (): array => [Notification::query()->where('user_id', $this->c['other']->id)->count(), MailDelivery::query()->where('user_id', $this->c['other']->id)->count()];
        $tell = fn () => FilmMessages::tellGone($this->event->id, $this->c['other']->id, 'the-film');
        tmoKilledAtEachStep($tell, static fn (int $step) => expect($told())->toBeIn([[0, 0], [1, 1]], "step {$step}"));
        $tell();
        expect($told())->toBe([1, 1]);
    });
});

// The account goes
// ---------------------------------------------------------------------------------------------------------------------

/**
 * `other` is in three replays: one can be made again, one cannot, and one is made at this moment
 *
 * @return array{again: Replay, gone: Replay, making: Replay}
 */
function tmoThreeFilms(object $test): array
{
    $of = static fn (): EventModel => EventModel::factory()->inSpace($test->space)->hostedBy($test->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $again = ($test->stored)();
    $second = $of();
    $gone = Replay::factory()->of($second)->film()->create(['source' => KnowiiReplaySource::Recording, 'recordings' => [recordedSession($second, 'member', 'other')->cuid => 0], 'published_at' => now()]);
    $gone->people()->createMany([['user_id' => $test->c['member']->id], ['user_id' => $test->c['other']->id]]);
    Recording::query()->where('event_id', $second->id)->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    $third = $of();
    recordedSession($third, 'member', 'other');
    ($test->minute)();
    $making = Replay::query()->where('event_id', $third->id)->sole();
    expect($making->state)->toBe(KnowiiReplayState::Making)->and($again->refresh()->published_at)->not->toBeNull();

    return ['again' => $again, 'gone' => $gone, 'making' => $making];
}

/**
 * @param  array<string, mixed>  $input
 */
function tmoLeaves(array $input = [], string $path = '/api/v1/user'): TestResponse
{
    return tmoCall('DELETE', $path, 'other', input: ['password' => 'password', 'code' => 'one', ...$input]);
}

/**
 * The minutes and the film maker go on until nothing waits
 *
 * @param  array<string, Replay>  $films
 * @return array<string, list<?int>> Who is in each stored film
 */
function tmoMakesTheRest(array $films): array
{
    for ($minutes = 0; $minutes < 8 && ($minutes === 0 || Replay::query()->whereIn('state', [KnowiiReplayState::Waiting, KnowiiReplayState::Making])->exists()); $minutes++) {
        (test()->minute)();
        Replay::query()->where('state', KnowiiReplayState::Making)->get()->each(static fn (Replay $film) => test()->films->done($film->cuid));
        app(FinishesFilms::class)->finish();
    }

    return array_map(static fn (Replay $film): array => $film->refresh()->path === null ? [] : $film->people()->pluck('user_id')->all(), $films);
}

test('an account in a replay goes only after an answer, and no answer deletes nothing', function (string $path) {
    $films = tmoThreeFilms($this);
    $this->c['other']->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['one', 'two'])), 'two_factor_confirmed_at' => now()])->save();
    $before = Replay::query()->orderBy('id')->get()->toJson();
    tmoLeaves(path: $path)->assertStatus(400)->assertJsonPath('errors.replays.0', AccountDeletion::REPLAYS_NOT_ANSWERED);
    // Another film came since they read the list
    tmoLeaves(['replays' => 'leave', 'replay_events' => [$films['again']->event->cuid]], $path)->assertJsonPath('errors.replays.0', AccountDeletion::OTHER_REPLAYS);
    // The same for a caller that is no page
    expect(fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh()))->toThrow(ValidationException::class, AccountDeletion::REPLAYS_NOT_ANSWERED);
    expect(fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'maybe']))->toThrow(ValidationException::class);
    expect(Replay::query()->orderBy('id')->get()->toJson())->toBe($before)
        // No code is used up
        ->and($this->c['other']->fresh()?->recoveryCodes())->toBe(['one', 'two']);

    tmoLeaves(['replays' => 'leave', 'replay_events' => [$films['again']->event->cuid, $films['gone']->event->cuid]], $path)->assertStatus($path === '/user' ? 302 : 204);
    expect($this->c['other']->fresh())->toBeNull()->and($films['again']->refresh())->path->not->toBeNull()->published_at->not->toBeNull()
        ->and($films['gone']->refresh())->path->not->toBeNull()->published_at->not->toBeNull()
        // The one without a film yet goes on without them in both cases
        ->and(tmoMakesTheRest($films)['making'])->toBe([$this->c['member']->id]);
})->with(['the API' => '/api/v1/user', 'the page' => '/user']);

test('nobody is asked about a replay that they are not in, or that goes with their own community', function (Closure $setUp, string $who) {
    $setUp($this);
    expect(OwnRecordings::filmsWith($this->c[$who]->fresh()))->toBeEmpty();
    app(DeletesAccounts::class)->delete($this->c[$who]->fresh());
    expect($this->c[$who]->fresh())->toBeNull();
})->with([
    'they went out, and the film has its seven days' => [static fn ($test) => tmoGoing($test), 'other'],
    'it is made again without them' => [static function ($test): void {
        ($test->stored)();
        tmoSelf('other')->assertOk();
    }, 'other'],
    'their own community' => [static fn ($test) => ($test->stored)()->people()->create(['user_id' => $test->c['owner']->id]), 'owner'],
]);

test('after "Take me out" the seven days of another person go on, and a film with the deleted person in it goes at once', function (bool $isOutBefore) {
    Mail::fake();
    $film = tmoGoing($this);
    $end = $film->goes_at;
    if ($isOutBefore) {
        app(DeletesAccounts::class)->delete($this->c['other']->fresh());
        expect($film->refresh()->goes_at->equalTo($end))->toBeTrue()->and($film->path)->not->toBeNull();
        $this->travelTo($end);
        ($this->minute)();
        expect($film->refresh()->failed_reason)->toBe(KnowiiFilmProblem::TakenOut);

        return;
    }
    app(DeletesAccounts::class)->delete($this->c['member']->fresh(), ['replays' => 'take_out']);
    expect($film->refresh())->failed_reason->toBe(KnowiiFilmProblem::TakenOut)->path->toBeNull()
        ->and(tmoLines('host'))->toBe([['kind' => 'event_recording', 'message' => 'The replay of X is deleted, because a person went out of it. Delete each copy that you downloaded', 'goes_at' => null]])
        ->and(tmoLines('other'))->toHaveCount(1)->and(tmoMails())->toBe(['host: goes', 'other: gone']);
})->with(['they went out before' => true, 'they are still in it' => false]);

test('whoever stays in a replay with a deleted account is not lost when another person goes out', function () {
    $film = ($this->stored)();
    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'leave']);
    ($this->minute)();
    // Their files are gone, so no later film could have them
    expect(tmoMine('member'))->toMatchArray(['in_the_replay' => true, 'can_be_made_again' => false, 'is_alone' => false]);
    tmoSelf('member')->assertOk();
    ($this->minute)();
    expect($film->refresh())->path->not->toBeNull()->goes_at->not->toBeNull()->and($film->people()->whereNull('user_id')->count())->toBe(1);
});

test('the page of the account names each replay with what going out does', function () {
    tmoThreeFilms($this);
    $props = static fn (string $reader): array => tmoCall('GET', '/user/profile', $reader)->baseResponse->getOriginalContent()->getData()['page']['props'];
    expect(array_map(static fn (array $one): array => [$one['can_be_made_again'], $one['is_alone']], $props('other')['ownReplays']))->toEqualCanonicalizing([[true, false], [false, false]])
        ->and($props('host')['ownReplays'])->toBe([])->and($props('other')['accountDeletion']['replays'])->toBeNull();
});

test('the page of the account says how many requests have no answer, whatever page of the list they are on', function () {
    $count = static fn (): int => tmoCall('GET', '/user/profile', 'moderator')->baseResponse->getOriginalContent()->getData()['page']['props']['openReplayRequests'];
    expect($count())->toBe(0);
    ($this->stored)();
    tmoAsk()->assertOk();
    tmoSecondAsks($this);
    expect($count())->toBe(1);
    tmoAnswer('host', request: ReplayRequest::query()->oldest('id')->firstOrFail()->cuid)->assertOk();
    expect($count())->toBe(0);
});

test('a film that is stored at the moment of the deletion has the person in no copy', function (bool $isStoredFirst, string $standsAt) {
    withoutTestTransaction(function () use ($isStoredFirst, $standsAt): void {
        tmoSetUp($this);
        $film = ($this->made)();
        $store = static fn () => app(FinishesFilms::class)->finish();
        $delete = fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'take_out', 'replay_events' => $isStoredFirst ? [$this->event->cuid] : []]);
        $isStoredFirst ? NewFileWriters::together($store, $standsAt, $delete) : NewFileWriters::together($delete, $standsAt, $store);

        expect($this->c['other']->fresh())->toBeNull()->and($film->refresh()->path)->toBeNull()->and(tmoMakesTheRest(['film' => $film]))->toBe(['film' => [$this->c['member']->id]]);
        $this->artisan('storage:settle')->assertSuccessful();
        expect(Storage::disk('replays')->allFiles())->toBe([$film->path]);
    });
})->with([[true, '/^insert into "replay_people"/'], [false, '/^delete from "users"/']]);

test('an event or a community that is deleted at that moment does not hold the account back', function (string $what, string $standsAt) {
    withoutTestTransaction(function () use ($what, $standsAt): void {
        tmoSetUp($this);
        $films = tmoThreeFilms($this);
        $second = Community::factory()->create(['owner_id' => $this->c['owner']->id]);
        $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $second->id]))->create(['type' => 'events', 'visibility' => 'members']);
        $there = EventModel::factory()->inSpace($space)->hostedBy($this->c['owner'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
        Replay::factory()->of($there)->film()->create(['source' => KnowiiReplaySource::Recording, 'recordings' => [], 'published_at' => now()])->people()->create(['user_id' => $this->c['other']->id]);
        $gone = fn () => $what === 'the event' ? DB::table('events')->where('id', $films['gone']->event_id)->delete() : DB::table('communities')->where('id', $second->id)->delete();
        // The deletion is at its first film, and has read the list with the others
        NewFileWriters::together(fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'take_out']), $standsAt, $gone, isLocked: false);

        expect($this->c['other']->fresh())->toBeNull()->and(ReplayPerson::query()->where('user_id', $this->c['other']->id)->exists())->toBeFalse()
            ->and(Replay::query()->whereNotNull('path')->whereHas('people', static fn ($people) => $people->whereNull('user_id'))->exists())->toBeFalse();
    });
})->with([['the event', '/^UPDATE recording_people/'], ['the community', '/^UPDATE recording_people/']]);

test('two people of the same films who delete their account at once are out, or stay as they said', function (string $one, string $two, array $stay) {
    withoutTestTransaction(function () use ($one, $two, $stay): void {
        tmoSetUp($this);
        $films = tmoThreeFilms($this);
        $go = fn (string $who, string $how): Closure => fn () => app(DeletesAccounts::class)->delete($this->c[$who]->fresh(), ['replays' => $how]);
        // The jobs wait in the database, as on a server: the two processes share the folder of the film maker
        config()->set('queue.default', 'database');
        NewFileWriters::together($go('other', $one), '/^delete from "users"/', $go('member', $two));
        config()->set('queue.default', 'sync');
        expect(User::query()->whereKey([$this->c['other']->id, $this->c['member']->id])->exists())->toBeFalse()
            ->and(tmoMakesTheRest($films))->toBe([...$stay, 'making' => []]);
    });
})->with([
    ['take_out', 'take_out', ['again' => [], 'gone' => []]],
    ['take_out', 'leave', ['again' => [], 'gone' => []]],
    ['leave', 'take_out', ['again' => [], 'gone' => []]],
    ['leave', 'leave', ['again' => [null, null], 'gone' => [null, null]]],
]);

test('stopped by force at any step, the account and its three replays are as before, or the person is out of each one', function () {
    withoutTestTransaction(function (): void {
        $setUp = function (): void {
            // The messages wait in the database, as on a server
            config()->set('queue.default', 'database');
            foreach (['communities', 'users', 'jobs', 'loose_files'] as $table) {
                DB::table($table)->delete();
            }
            tmoSetUp($this);
            $this->three = tmoThreeFilms($this);
            $this->rows = DB::table('replays')->orderBy('id')->get()->all();
            DB::table('jobs')->delete();
        };
        $isOut = function (string $when): void {
            // The jobs of the stopped process are lost: the minutes alone do what is left
            config()->set('queue.default', 'sync');
            [$other, $member] = [$this->c['other']->id, $this->c['member']->id];
            expect(ReplayPerson::query()->where('user_id', $other)->exists())->toBeFalse($when)
                ->and($this->three['again']->refresh())->path->toBeNull()->published_at->not->toBeNull()
                ->and($this->three['gone']->refresh())->path->toBeNull()->failed_reason->toBe(KnowiiFilmProblem::TakenOut)
                // The team hears that one is gone, whatever stopped
                ->and(DB::table('jobs')->where('payload', 'like', '%TellAboutFilms%')->count())->toBe(1, $when)
                // And it stays so after a restore
                ->and(DB::table('jobs')->where('payload', 'like', '%WriteRemoval%')->count())->toBe(1, $when)
                ->and(tmoMakesTheRest($this->three))->toBe(['again' => [$member], 'gone' => [], 'making' => [$member]], $when)
                ->and($this->three['again']->published_at)->not->toBeNull()->and(DB::table('recording_tracks')->where('user_id', $other)->exists())->toBeFalse($when);
        };
        $setUp();
        $ends = 0;
        $steps = tmoKilledAtEachStep(fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'take_out']), function (int $step) use ($setUp, $isOut, &$ends): void {
            if ($this->c['other']->fresh() !== null) {
                expect(DB::table('replays')->orderBy('id')->get()->all())->toEqual($this->rows, "step {$step}")->and(DB::table('jobs')->where('payload', 'like', '%TellAboutFilms%')->orWhere('payload', 'like', '%WriteRemoval%')->count())->toBe(0);

                return;
            }
            $ends++;
            $isOut("step {$step}");
            $setUp();
        });
        expect($steps)->toBeGreaterThan(40)->and($ends)->toBeGreaterThan(0);
        $isOut('to its end');
    });
});

// "I did not agree" (point 11): `moderator` can watch the replay and never said yes
// ---------------------------------------------------------------------------------------------------------------------

const TMO_NOT_IN_IT = ['answer' => 'not_in_it', 'reason' => 'It is Grace who speaks there'];

function tmoAsk(?string $reader = 'moderator', array $input = [], ?array $abilities = null, ?string $event = null): TestResponse
{
    return tmoCall('POST', ApiRoutes::path(ApiRoutes::USER_RECORDING_REQUESTS, [ApiRoutes::PARAM_EVENT => $event ?? test()->event->cuid]), $reader, $abilities, $input);
}

// Without a request, the last one
function tmoAnswer(?string $reader, array $input = TMO_NOT_IN_IT, ?string $request = null, ?array $abilities = null): TestResponse
{
    return tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_REQUEST, [ApiRoutes::PARAM_REPLAY_REQUEST => $request ?? ReplayRequest::query()->latest('id')->firstOrFail()->cuid]), $reader, $abilities, $input);
}

function tmoReplay(string $reader = 'moderator', ?array $abilities = null): array
{
    return tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), $reader, $abilities)->assertOk()->json('data');
}

function tmoSave(array $input, string $reader = 'host', ?array $abilities = null): TestResponse
{
    return tmoCall('PATCH', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), $reader, $abilities, $input);
}

function tmoSecondAsks(object $test): void
{
    $test->c['community']->users()->attach($test->c['second'] = User::factory()->withUserProfile()->create(), ['role' => 'member']);
    tmoAsk('second')->assertOk();
}

function tmoComesBack(object $test): void
{
    ($test->made)();
    expect(app(FinishesFilms::class)->finish())->toBe(1);
}

// The lines and the emails about the people who did not agree, as "reader: words" and "reader: which one"
function tmoTold(): array
{
    $lines = array_merge(...array_map(static fn (string $reader): array => array_map(static fn (array $line): string => $reader.': '.$line['message'].' '.$line['goes_at'], tmoLines($reader)), ['host', 'owner', 'admin', 'member']));

    return [$lines, tmoMails()];
}

test('a member who is in the replay without a yes tells the host, the replay stays online, and only the team reads who it was', function () {
    ($this->stored)();
    Event::fake([SpaceContentChanged::class, ReplayChanged::class]);
    expect(tmoReplay()['mine'])->toMatchArray(['agreed_at' => null, 'in_the_replay' => false, 'replay' => 'published', 'can_ask' => true, 'request' => null]);
    $due = now()->addDays(7)->toJSON();
    tmoAsk(input: ['at_ms' => 760_000, 'sentence' => 'I walk behind Zoltan'])->assertOk()->assertJsonPath('data.can_ask', false)
        ->assertJsonPath('data.request', ['sent_at' => now()->toJSON(), 'due_at' => $due, 'answer' => null, 'reason' => null]);
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    Event::assertNotDispatched(SpaceContentChanged::class);

    // Once more changes nothing: neither the day nor the words
    $this->travel(3)->days();
    tmoAsk(input: ['sentence' => 'Again'])->assertOk()->assertJsonPath('data.request.due_at', $due);
    $request = ReplayRequest::query()->sole();
    expect(tmoReplay())->toMatchArray(['state' => 'published', 'team' => null]);
    foreach (['host', 'owner', 'admin'] as $reader) {
        expect(tmoReplay($reader)['team'])->toMatchArray(['requests' => [[
            'cuid' => $request->cuid, 'name' => $this->c['moderator']->name, 'username' => $this->c['moderator']->username, 'at_ms' => 760_000, 'sentence' => 'I walk behind Zoltan',
            'sent_at' => $request->created_at->toJSON(), 'due_at' => $due, 'is_changed' => false, 'asked_before' => false,
        ]]]);
    }
    // A token that changes the replay and cannot read, and each other member
    expect(tmoReplay('host', ['events:read'])['team']['requests'])->toHaveCount(1)->and(tmoSave(['published' => true], 'host', ['events:write'])->assertOk()->json('data.team.requests'))->toBeNull();
    foreach (['member', 'other'] as $reader) {
        expect(json_encode(tmoReplay($reader)))->not->toContain($this->c['moderator']->name)->not->toContain('Zoltan')->not->toContain($request->cuid);
    }
    // Their own list has it too, also after they left. It is no yes: nothing is there to take out
    $this->c['community']->users()->detach($this->c['moderator']);
    expect(tmoMine('moderator'))->toMatchArray(['event' => $this->event->cuid, 'agreed_at' => null, 'files_deleted' => true])->and(tmoMine('moderator')['request']['due_at'])->toBe($due);
    tmoSelf('moderator')->assertNotFound();
});

test('only somebody who can watch the replay without being in its list can ask, or who went out of it', function (?string $who, Closure $setUp, int $status) {
    $setUp($this, ($this->stored)());
    $answer = tmoAsk($who);
    expect($answer->status())->toBe($status)->and(ReplayRequest::query()->count())->toBe($status === 200 ? 1 : 0);
    // Nobody learns that there is a replay, or an event
    $status === 409 ? $answer->assertJsonPath('message', AskAboutReplay::NOTHING_TO_ASK_MESSAGE) : null;
    $status === 404 ? expect($answer->getContent())->toBe(tmoAsk($who, event: 'cn0such0event0000000')->assertNotFound()->getContent()) : null;
})->with([
    'the film of a file, where nobody was asked' => ['moderator', static fn ($test, $film) => [$film->delete(), Replay::factory()->of($test->event)->film(KnowiiReplaySource::File)->create()], 200],
    'in it with a yes' => ['other', static fn () => null, 409],
    'the host' => ['host', static fn () => null, 409],
    'an admin' => ['admin', static fn () => null, 409],
    'no member' => ['outsider', static fn () => null, 404],
    'nobody' => [null, static fn () => null, 401],
    'an event that they cannot see' => ['moderator', static fn ($test) => $test->event->update(['state' => 'draft']), 404],
    'no replay' => ['moderator', static fn ($test, $film) => $film->delete(), 409],
    'a film that is not published' => ['moderator', static fn ($test, $film) => $film->update(['published_at' => null]), 409],
    'a film that somebody went out of, with its last day' => ['moderator', static fn ($test, $film) => FilmsThatGo::begin($film, now()), 409],
    'a link, about which this server knows nothing' => ['moderator', static fn ($test, $film) => [$film->delete(), Replay::factory()->of($test->event)->create()], 409],
    'they went out and left, and the film is made again' => ['other', static fn ($test) => [tmoSelf('other'), $test->c['community']->users()->detach($test->c['other'])], 200],
    'they went out, and their film has its last day' => ['other', static fn ($test) => [$test->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]), tmoSelf('other')], 409],
    'they went out and left, and a link took the place of the film' => ['other', static fn ($test) => [
        $test->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]), tmoSelf('other'), tmoSave(['url' => 'https://example.com/cut'])->assertOk(), $test->c['community']->users()->detach($test->c['other']),
    ], 200],
]);

test('what somebody can do to hurt has a limit', function () {
    tmoAsk(input: ['sentence' => str_repeat('a', 301)])->assertStatus(400)->assertJsonStructure(['errors' => ['sentence']]);
    tmoAsk(input: ['at_ms' => -1])->assertStatus(400);
    tmoAsk(input: ['at_ms' => 360_000_000])->assertStatus(400)->assertJsonStructure(['errors' => ['at_ms']]);
    $another = fn (): string => tap(EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create(), static fn (EventModel $event) => Replay::factory()->of($event)->film(KnowiiReplaySource::File)->create())->cuid;
    foreach (range(1, 5) as $ignored) {
        tmoAsk(event: $another())->assertOk();
    }
    // Five replays at most wait for an answer to one person, until the day of one of them
    $sixth = $another();
    $this->travelTo(ReplayRequest::query()->oldest('id')->firstOrFail()->due_at->subSecond());
    tmoAsk(event: $sixth)->assertConflict()->assertJsonPath('message', AskAboutReplay::TOO_MANY_OPEN_MESSAGE);
    // Nobody answers. This person is heard about the sixth replay too, and the five stay offline until an answer
    $this->travel(1)->seconds();
    ($this->minute)();
    tmoAsk(event: $sixth)->assertOk();
    $this->travel(7)->days();
    ($this->minute)();
    expect(Replay::query()->whereNotNull('published_at')->count())->toBe(0)->and(ReplayRequest::query()->whereNull('answered_at')->count())->toBe(6);
    ReplayRequest::query()->update(['answered_at' => now(), 'answer' => 'gone', 'created_at' => now()]);
    foreach (range(1, 4) as $ignored) {
        tmoAsk(event: $another())->assertOk();
        ReplayRequest::query()->whereNull('answered_at')->update(['answered_at' => now(), 'answer' => 'gone']);
    }
    tmoAsk(event: $another())->assertConflict()->assertJsonPath('message', AskAboutReplay::TOO_MANY_TODAY_MESSAGE);
    $this->travel(1)->days();
    tmoAsk(event: $another())->assertOk();
});

test('each person of the team can answer, and nobody else', function () {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    foreach (['moderator' => 403, 'member' => 403, 'outsider' => 404] as $reader => $status) {
        tmoAnswer($reader)->assertStatus($status);
    }
    tmoAnswer(null)->assertUnauthorized();
    tmoAnswer('host', abilities: ['events:read', 'user:write'])->assertForbidden();
    tmoAsk(abilities: ['user:read', 'events:write'])->assertForbidden();
    tmoAnswer('host', request: 'cn0such0request0000')->assertNotFound();
    $out = static fn (string $who): array => ['answer' => 'taken_out', 'person' => test()->c[$who]->cuid];
    foreach ([[], ['answer' => 'gone'], ['answer' => 'not_in_it'], ['answer' => 'taken_out'], [...TMO_NOT_IN_IT, 'person' => 'x'], [...TMO_NOT_IN_IT, 'reason' => str_repeat('a', 301)], [...$out('member'), 'reason' => 'x']] as $input) {
        tmoAnswer('host', $input)->assertStatus(400);
    }
    tmoAnswer('host', $out('admin'))->assertNotFound();
    expect(ReplayRequest::query()->sole()->answered_at)->toBeNull();

    tmoAnswer('admin', abilities: ['events:write'])->assertOk();
    // The second of two people reads what is there now
    tmoAnswer('owner')->assertConflict()->assertJsonPath('message', AskAboutReplay::ANSWERED_MEANWHILE_MESSAGE)->assertJsonPath('data.team.requests', []);
    tmoAnswer('host', $out('member'))->assertConflict();
    expect(tmoReplay()['state'])->toBe('published')->and($film->people()->count())->toBe(2);
});

test('"not in it" gives the person a reason, and they cannot ask again about the same film', function () {
    ($this->stored)();
    tmoAsk(input: ['at_ms' => 1000, 'sentence' => 'I am the one with the hat'])->assertOk();
    tmoAnswer('host')->assertOk()->assertJsonPath('data.team.requests', []);
    $mine = tmoReplay()['mine'];
    expect($mine['can_ask'])->toBeFalse()->and($mine['request'])->toMatchArray(TMO_NOT_IN_IT)
        ->and(ReplayRequest::query()->sole()->only(['at_ms', 'sentence']))->toBe(['at_ms' => null, 'sentence' => null]);
    tmoAsk()->assertConflict();

    // Somebody else goes out: this is another film
    tmoSelf('other')->assertOk();
    tmoComesBack($this);
    tmoAsk()->assertOk()->assertJsonPath('data.request.answer', null);
});

test('to take somebody out answers the request in the same step', function () {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    tmoSecondAsks($this);
    tmoAnswer('host', ['answer' => 'taken_out', 'person' => $this->c['other']->cuid], ReplayRequest::query()->oldest('id')->first()->cuid)->assertOk()
        ->assertJsonPath('data.state', 'again')->assertJsonPath('data.team.requests.0.name', $this->c['second']->name)->assertJsonCount(1, 'data.team.requests');
    expect(tmoReplay()['mine'])->toMatchArray(['can_ask' => true])->and(tmoReplay()['mine']['request']['answer'])->toBe('taken_out');
    tmoComesBack($this);
    // The other person waits still
    expect(tmoReplay('second'))->toMatchArray(['state' => 'published'])->and(tmoReplay('second')['mine']['request']['answer'])->toBeNull()
        ->and($film->people()->pluck('user_id')->all())->toBe([$this->c['member']->id]);
});

test('a replay that is gone or replaced ends each request by itself, and a new link can be asked about', function (Closure $end, bool $isLink) {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    $end($this, $film);
    $mine = tmoReplay()['mine'];
    expect($mine['request']['answer'])->toBe('gone')->and($mine['can_ask'])->toBe($isLink)->and(Notification::query()->where('dedupe_key', 'like', FilmMessages::KEY_OF_REQUESTS.'%')->count())->toBe(0);
    if ($isLink) {
        // The people who run the event read that it is not the first time
        tmoAsk()->assertOk();
        expect(tmoReplay('host')['team']['requests'])->toHaveCount(1)->{0}->toMatchArray(['asked_before' => true, 'is_changed' => false]);
    }
})->with([
    'the team deletes it' => [static fn ($test) => app(RemovesReplays::class)->remove($test->c['host']->fresh(), $test->event->fresh()), false],
    'a link takes its place' => [static fn ($test, $film) => [FilmsThatGo::begin($film, now()), tmoSave(['url' => 'https://example.com/cut'])->assertOk()], true],
    'its last day is over' => [static fn ($test, $film) => [FilmsThatGo::begin($film, now()), $test->travel(7)->days(), ($test->minute)()], false],
    'the next film never comes' => [static fn ($test) => [tmoSelf('other'), $test->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]), ($test->minute)(), ($test->minute)()], false],
]);

test('another link in the place of a link is no answer: the request keeps its day, and the replay waits for the answer', function () {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    FilmsThatGo::begin($film, now());
    tmoSave(['url' => 'https://example.com/cut'])->assertOk()->assertJsonCount(0, 'data.team.requests');
    tmoAsk()->assertOk();
    $due = ReplayRequest::query()->whereNull('answered_at')->sole()->due_at;
    foreach (['https://example.com/cut?1', 'https://example.com/another'] as $url) {
        $this->travel(2)->days();
        tmoSave(['url' => $url])->assertOk()->assertJsonCount(1, 'data.team.requests')->assertJsonPath('data.team.requests.0.is_changed', true)->assertJsonPath('data.team.requests.0.due_at', $due->toJSON())->assertJsonPath('data.state', 'published');
        expect(tmoReplay()['mine'])->toMatchArray(['can_ask' => false])->and(tmoReplay()['mine']['request']['answer'])->toBeNull();
    }
    // A link goes from the members with the day itself too, before the minute takes it offline
    $this->travelTo($due->subSecond());
    expect(tmoReplay('member'))->toMatchArray(['state' => 'published', 'url' => 'https://example.com/another']);
    $this->travel(1)->seconds();
    expect(tmoReplay('member'))->toMatchArray(['state' => 'absent', 'url' => null, 'published_at' => null])->and(tmoReplay('host')['team']['url'])->toBe('https://example.com/another')
        ->and(Replay::query()->sole()->published_at)->not->toBeNull();
    ($this->minute)();
    expect(Replay::query()->sole()->published_at)->toBeNull();
    // After the day too: a link can come, and nobody publishes one before the answer
    tmoSave(['url' => 'https://example.com/without', 'published' => true])->assertConflict()->assertJsonPath('message', SaveReplay::ANSWER_FIRST_MESSAGE);
    tmoSave(['url' => 'https://example.com/without'])->assertOk()->assertJsonPath('data.state', 'absent')->assertJsonCount(1, 'data.team.requests');
    tmoAnswer('host')->assertOk();
    tmoSave(['published' => true])->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.url', 'https://example.com/without');
    // The answer is about this link, and about no other one
    expect(tmoReplay()['mine']['can_ask'])->toBeFalse();
    tmoSave(['url' => 'https://example.com/third'])->assertOk();
    expect(tmoReplay()['mine']['can_ask'])->toBeTrue();
});

test('the people who run the event read whether the replay is another one since then, and who asked before', function () {
    ($this->stored)();
    tmoAsk()->assertOk();
    tmoSecondAsks($this);
    $requests = static fn (): array => array_map(static fn (array $one): array => [$one['username'], $one['is_changed'], $one['asked_before']], tmoReplay('host')['team']['requests']);
    [$first, $second] = [$this->c['moderator']->username, $this->c['second']->username];
    expect($requests())->toBe([[$first, false, false], [$second, false, false]]);
    // `first` has an answer, and the film is made again without `other`
    tmoAnswer('host', ['answer' => 'taken_out', 'person' => $this->c['other']->cuid], ReplayRequest::query()->oldest('id')->firstOrFail()->cuid)->assertOk();
    // Nothing else is there yet
    expect($requests())->toBe([[$second, false, false]]);
    ($this->stored)();
    tmoAsk()->assertOk();
    expect($requests())->toEqualCanonicalizing([[$first, false, true], [$second, true, false]]);
});

test('from the day itself no member watches it, also when the minute is late, and an error of another film does not hold it back', function () {
    ($this->stored)();
    tmoAsk()->assertOk();
    $request = ReplayRequest::query()->sole();
    $this->travelTo($request->due_at->subSecond());
    expect(tmoWatches('member'))->toBeTrue();
    $this->travel(1)->seconds();
    // The line of the host says it too. The team looks at the film to answer
    expect(tmoLines('host')[0])->toMatchArray(['message' => 'Somebody did not agree to be in the replay of X. It is offline now, and they wait for your answer', 'goes_at' => null])
        ->and(tmoWatches('member'))->toBeFalse()->and(tmoWatches('moderator'))->toBeFalse()->and(tmoWatches('host'))->toBeTrue();
    // The steps of the films that are made, and the ones of the recordings before them
    $failed = [];
    DB::beforeExecuting(static function (string $query) use (&$failed): void {
        $step = match (true) {
            str_starts_with($query, 'select distinct') && str_contains($query, '"recordings"') => 'begin',
            str_contains($query, '"recordings"."room_session_id"') && str_contains($query, '"ended_at" is not null') => 'end',
            str_contains($query, '"recordings"."room_session_id"') && str_contains($query, '"ended_at" is null') => 'ask',
            default => null,
        };
        if ($step !== null) {
            $failed[$step] = true;
            throw new RuntimeException('This step fails');
        }
    });
    ($this->minute)();
    expect(array_keys($failed))->toBe(['end', 'ask', 'begin'])
        ->and(tmoReplay())->toMatchArray(['state' => 'absent', 'film' => null])->and(Replay::query()->sole()->published_at)->toBeNull();
});

test('an answer after the day publishes nothing by itself, also when the minute is late', function (array $answer, string $state) {
    ($this->stored)();
    tmoAsk()->assertOk();
    $this->travelTo(ReplayRequest::query()->sole()->due_at);
    Event::fake([SpaceContentChanged::class]);
    tmoAnswer('host', [...$answer, ...isset($answer['person']) ? ['person' => $this->c['other']->cuid] : []])->assertOk()->assertJsonPath('data.state', 'absent')->assertJsonPath('data.team.state', $state)->assertJsonPath('data.team.requests', []);
    // The pages that are open still showed it
    Event::assertDispatched(SpaceContentChanged::class);
    expect(Replay::query()->sole()->published_at)->toBeNull()->and(tmoWatches('member'))->toBeFalse();
    $answer === TMO_NOT_IN_IT ? null : ($this->stored)(false);
    tmoSave(['published' => true])->assertOk()->assertJsonPath('data.state', 'published');
    expect(tmoWatches('member'))->toBeTrue();
})->with(['not in it' => [TMO_NOT_IN_IT, 'ready'], 'somebody is taken out' => [['answer' => 'taken_out', 'person' => ''], 'waiting']]);

test('a link that takes the place of the film after the day of a request is there at once, and the members are told', function () {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    $this->event->update(['replay_notified_at' => null]);
    $this->travel(3)->days();
    FilmsThatGo::begin($film, now());
    $this->travelTo(ReplayRequest::query()->sole()->due_at);
    tmoSave(['url' => 'https://example.com/cut'])->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.url', 'https://example.com/cut')
        ->assertJsonPath('data.team.requests', [])->assertJsonPath('data.team.members_told', true);
});

test('whoever asks a second time gets the request that is open, also after an answer to another one', function () {
    ($this->stored)();
    tmoAsk()->assertOk();
    ReplayRequest::query()->update(['answered_at' => now(), 'answer' => 'gone']);
    $first = tmoAsk(input: ['sentence' => 'I wear a hat'])->assertOk()->json('data.request');
    expect(tmoAsk(input: ['sentence' => 'Another one'])->assertOk()->json('data.request'))->toBe($first)->and(ReplayRequest::query()->whereNull('answered_at')->sole()->sentence)->toBe('I wear a hat');
});

test('a film that was never recorded here has its day too: the minute does not wait for a recording', function () {
    $this->recording->delete();
    RoomSession::query()->delete();
    Replay::query()->delete();
    config()->set('features.off', ['recordings', 'rooms']);
    Storage::disk(RecordingList::DISK)->deleteDirectory(RecordingList::FOLDER);
    Replay::factory()->of($this->event)->film(KnowiiReplaySource::File)->create();
    expect(Recordings::exist() || Recording::query()->exists() || RecordingParts::areThere())->toBeFalse();
    tmoAsk()->assertOk();
    $this->travelTo(ReplayRequest::query()->sole()->due_at);
    ($this->minute)();
    expect(tmoReplay('host')['published_at'])->toBeNull();
    // What the person asked stays personal data without the film, so the privacy policy still says it
    Replay::query()->delete();
    $holds = static fn (): bool => FeatureParts::of(KnowiiFeature::Recordings)->holdsPersonalData();
    expect($holds())->toBeTrue()->and(ReplayRequest::query()->delete())->toBe(1)->and($holds())->toBeFalse();
});

test('without an answer the replay goes offline on its day, and stays there until an answer', function () {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    $request = ReplayRequest::query()->sole();
    $this->travel(1)->days();
    tmoSecondAsks($this);
    $prune = static fn (bool $isDryRun): int => app(PrunesExpiredData::class)->prune($isDryRun)['replays_not_answered'];
    $this->travelTo($request->due_at->subSecond());
    expect($prune(false))->toBe(0)->and(tmoReplay()['state'])->toBe('published');
    $this->travel(1)->seconds();
    expect($prune(true))->toBe(1)->and(Replay::query()->sole()->published_at)->not->toBeNull()->and($prune(false))->toBe(1)->and($prune(false))->toBe(0);
    foreach ([0, 1, 40] as $days) {
        $this->travel($days)->days();
        ($this->minute)();
        expect(tmoReplay())->toMatchArray(['film' => null, 'published_at' => null])->and(tmoReplay()['mine'])->toMatchArray(['replay' => 'not_published', 'can_ask' => false])
            ->and(tmoReplay('host')['team']['state'])->toBe('ready')->and(Storage::disk($film->disk)->exists($film->path))->toBeTrue();
    }
    foreach ([[], ['expected_version' => $this->event->fresh()->replayVersion()]] as $input) {
        tmoSave(['published' => true, ...$input], 'owner')->assertConflict()->assertJsonPath('message', SaveReplay::ANSWER_FIRST_MESSAGE);
    }

    // The last answer opens the way, and somebody of the team publishes it
    tmoAnswer('owner')->assertOk();
    tmoSave(['published' => true])->assertConflict();
    tmoAnswer('host', request: $request->cuid)->assertOk()->assertJsonPath('data.published_at', null);
    tmoSave(['published' => true])->assertOk()->assertJsonPath('data.state', 'published');
});

test('the day of one person and the last day of another end on their own dates: the film takes longer than the days', function (bool $isInTime) {
    // `other` goes out: the film is made again. In this time `moderator` says that they did not agree
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    expect(tmoReplay()['state'])->toBe('again')->and(tmoReplay()['mine']['can_ask'])->toBeTrue();
    tmoAsk()->assertOk();
    $isInTime ? null : ($this->made)();
    $this->travelTo(ReplayRequest::query()->sole()->due_at);
    $isInTime ? ($this->minute)() : app(FinishesFilms::class)->finish();
    expect($film->refresh()->published_at)->toBeNull();
    // The film comes after the day: nobody watches it before the answer, and then somebody of the team publishes it
    $isInTime ? tmoComesBack($this) : null;
    expect(tmoReplay()['film'])->toBeNull()->and($film->refresh()->state)->toBe(KnowiiReplayState::Ready);
    tmoSave(['published' => true])->assertConflict();
    tmoAnswer('host')->assertOk();
    expect(tmoReplay()['film'])->toBeNull();
    tmoSave(['published' => true])->assertOk()->assertJsonPath('data.state', 'published');
})->with(['the minute comes first' => true, 'the film comes first' => false]);

test('the day of one person and the last day of another end on their own dates: the film goes three days after it', function () {
    $film = ($this->stored)();
    tmoSelf('other')->assertOk();
    tmoAsk()->assertOk();
    $due = ReplayRequest::query()->sole()->due_at;
    // The film is back, and the request is still there with its day. Then `member` goes out, and there is no recording any more
    tmoComesBack($this);
    expect(tmoReplay()['state'])->toBe('published')->and(tmoReplay()['mine']['request'])->toMatchArray(['due_at' => $due->toJSON(), 'answer' => null]);
    $this->travel(3)->days();
    $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    tmoSelf('member')->assertOk();
    $goes = $film->refresh()->goes_at;
    $this->travelTo($due);
    ($this->minute)();
    expect($goes->gt($due))->toBeTrue()->and(tmoReplay('host')['team'])->toMatchArray(['goes_at' => $goes->toJSON()])->and($film->refresh()->path)->not->toBeNull();
    $this->travelTo($goes);
    ($this->minute)();
    expect($film->refresh()->path)->toBeNull()->and(tmoReplay()['mine']['request']['answer'])->toBe('gone');
});

test('the host hears it at once, and everybody who runs the event two days before its day: each one time', function () {
    Mail::fake();
    ($this->stored)();
    tmoAsk()->assertOk();
    $request = ReplayRequest::query()->sole();
    $words = ': Somebody did not agree to be in the replay of X. Without your answer, it goes offline '.$request->due_at->toJSON();
    // A change of the film is no answer: the line stays, with the same day
    foreach ([static fn () => null, static fn () => tmoSelf('other')->assertOk(), fn () => tmoComesBack($this)] as $change) {
        $change();
        expect(tmoTold())->toBe([['host'.$words], ['host: asked']]);
    }

    Notification::query()->update(['read_at' => now()]);
    $this->travelTo($request->due_at->subDays(2)->subMinutes(2));
    ($this->minute)();
    expect(tmoMails())->toHaveCount(1);
    foreach (range(1, 3) as $ignored) {
        ($this->minute)();
        FilmMessages::tellRequest($request->id);
    }
    expect(tmoTold()[0])->toBe(['host'.$words, 'owner'.$words, 'admin'.$words])->and(tmoMails())->toEqualCanonicalizing(['host: asked', 'host: asked_soon', 'owner: asked_soon', 'admin: asked_soon']);
    // A second person has their own messages, and the line says the first of all days
    tmoSecondAsks($this);
    expect(tmoTold()[0])->toBe(['host'.$words, 'owner'.$words, 'admin'.$words])->and(array_count_values(tmoMails())['host: asked'])->toBe(2);
    // Offline it says no day, and with the last answer it goes
    tmoAnswer('host')->assertOk();
    tmoSave(['published' => false])->assertOk();
    $offline = ': Somebody did not agree to be in the replay of X. It is offline now, and they wait for your answer ';
    expect(tmoTold()[0])->toBe(['host'.$offline, 'owner'.$offline, 'admin'.$offline]);
    tmoSave(['published' => true])->assertOk();
    $this->travelTo($request->due_at);
    ($this->minute)();
    expect(tmoTold()[0])->toBe(['host'.$offline, 'owner'.$offline, 'admin'.$offline]);
    tmoAnswer('host', request: $request->cuid)->assertOk();
    expect(tmoTold()[0])->toBe([]);
});

test('the open pages hear of the day and of each answer', function () {
    $film = ($this->stored)();
    tmoAsk()->assertOk();
    tmoSecondAsks($this);
    Event::fake([SpaceContentChanged::class, ReplayChanged::class]);
    $this->travelTo(ReplayRequest::query()->oldest('id')->firstOrFail()->due_at);
    ($this->minute)();
    Event::assertDispatchedTimes(SpaceContentChanged::class, 1);

    $heard = static fn (): int => Event::dispatched(ReplayChanged::class)->count();
    $before = $heard();
    tmoAnswer('host')->assertOk();
    expect($heard())->toBe($before + 1);
    // `other` is out already, and the film waits for its last day: only the request goes from the page of the team
    FilmsThatGo::begin($film->refresh(), now());
    RecordingPerson::query()->where('user_id', $this->c['other']->id)->update(['taken_out_at' => now()]);
    $before = $heard();
    tmoAnswer('owner', ['answer' => 'taken_out', 'person' => $this->c['other']->cuid], ReplayRequest::query()->oldest('id')->firstOrFail()->cuid)->assertOk()->assertJsonPath('data.team.requests', []);
    expect($heard())->toBe($before + 1);
});

test('an event that fails does not hold back the others: neither their day nor the end of their requests', function (bool $isGone) {
    $films = array_map(fn (): Replay => Replay::factory()->of(EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create())->film(KnowiiReplaySource::File)->create(), range(1, 3));
    foreach ($films as $film) {
        tmoAsk(event: $film->event->cuid)->assertOk();
    }
    $isGone ? Replay::query()->delete() : $this->travelTo(ReplayRequest::query()->latest('id')->firstOrFail()->due_at);
    $fails = static function (Replay|ReplayRequest $row) use ($films): void {
        throw_if($row->event_id === $films[0]->event_id, RuntimeException::class, 'This event fails');
    };
    $isGone ? ReplayRequest::updating($fails) : Replay::updating($fails);
    ($this->minute)();
    $left = $isGone ? ReplayRequest::query()->whereNull('answered_at') : Replay::query()->whereNotNull('published_at');
    expect($left->pluck('event_id')->all())->toBe([$films[0]->event_id]);
})->with(['the day' => false, 'the end of the requests' => true]);

test('nobody reads more about themselves than what they may know, and no list has a name', function () {
    $film = ($this->stored)();
    tmoAsk(input: ['sentence' => 'The hat'])->assertOk();
    // The lists of the team have no person, and say nothing about them
    foreach (['host', 'owner'] as $reader) {
        $inList = tmoCall('GET', tmoEvent(ApiRoutes::COMMUNITY_SPACE_EVENTS).'?scope=past', $reader)->assertOk()->json('data.0.replay.team');
        expect($inList['state'])->toBe('ready')->and($inList['requests'])->toBeNull();
    }
    tmoAnswer('host')->assertOk();
    // After an answer, a member without a yes learns nothing about a replay that is not published
    expect(tmoMine('moderator')['replay'])->toBe('published');
    $film->refresh()->update(['published_at' => null]);
    expect(tmoMine('moderator')['replay'])->toBe('none');
    $film->update(['published_at' => now()]);

    // Somebody goes out, and the film is made again. Whose yes counts is in the next film with it: there is nothing to ask
    tmoSelf('other')->assertOk();
    expect(tmoReplay('member'))->toMatchArray(['state' => 'again'])->and(tmoReplay('member')['mine'])->toMatchArray(['taken_out_at' => null, 'can_ask' => false])
        ->and(tmoReplay('host')['mine'])->toBeNull();
    tmoAsk('member')->assertConflict()->assertJsonPath('message', AskAboutReplay::NOTHING_TO_ASK_MESSAGE);
});

test('a busy live room is no error for the one who answers, and the request stays open', function () {
    ($this->stored)();
    tmoAsk()->assertOk();
    $this->mock(TakesPeopleOut::class)->shouldReceive('takeOut')->once()->andThrow(new LockTimeoutException);
    tmoAnswer('host', ['answer' => 'taken_out', 'person' => $this->c['other']->cuid])->assertStatus(503)->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    expect(ReplayRequest::query()->sole()->answered_at)->toBeNull();
});

test('a person has one line of a kind for an event, and the one about the requests is beside the one about the film', function (KnowiiNotificationKind $kind) {
    $write = fn (string $key): int => Notification::query()->insertOrIgnore([[
        'cuid' => (new Cuid2(24))->toString(), 'user_id' => $this->c['member']->id, 'community_id' => $this->event->community_id, 'event_id' => $this->event->id,
        'kind' => $kind->value, 'dedupe_key' => $key, 'created_at' => now(), 'updated_at' => now(),
    ]]);
    expect([$write('one'), $write('another'), $write('one')])->toBe([1, 0, 0]);
    if ($kind === KnowiiNotificationKind::EventRecording) {
        expect([$write(FilmMessages::KEY_OF_REQUESTS.$this->event->id), $write(FilmMessages::KEY_OF_REQUESTS.'another')])->toBe([1, 0]);
    }
})->with([KnowiiNotificationKind::EventRecording, KnowiiNotificationKind::EventNew, KnowiiNotificationKind::EventChanged, KnowiiNotificationKind::EventReplay]);

test('the answer to a person takes the line about their request, and not the one about the last day of the film', function () {
    ($this->stored)();
    tmoAsk()->assertOk();
    $this->recording->update(['parts_deleted_at' => now(), 'size_bytes' => 0]);
    tmoSelf('other')->assertOk();
    $lines = static fn (): array => array_column(tmoLines('host'), 'message');
    $goes = 'A person went out of the replay of X, so it will be deleted';
    expect($lines())->toEqualCanonicalizing([$goes, 'Somebody did not agree to be in the replay of X. It is offline now, and they wait for your answer']);
    tmoAnswer('host')->assertOk();
    expect($lines())->toBe([$goes]);
});

test('five people about one replay are one reminder for each person who runs it, and a later one has their own', function () {
    Mail::fake();
    ($this->stored)();
    tmoAsk()->assertOk();
    foreach (range(1, 4) as $ignored) {
        $this->travel(5)->hours();
        tmoSecondAsks($this);
    }
    $this->travel(2)->days();
    tmoSecondAsks($this);
    $ends = ReplayRequest::query()->orderBy('id')->get()->map(static fn (ReplayRequest $request) => $request->due_at);
    $reminders = static fn (): array => array_count_values(array_filter(tmoMails(), static fn (string $mail): bool => str_ends_with($mail, 'asked_soon')));
    foreach ($ends->take(5) as $end) {
        $this->travelTo($end->subDays(2));
        ($this->minute)();
        expect($reminders())->toEqualCanonicalizing(['host: asked_soon' => 1, 'owner: asked_soon' => 1, 'admin: asked_soon' => 1]);
    }
    $this->travelTo($ends->last()->subDays(2));
    ($this->minute)();
    expect($reminders())->toEqualCanonicalizing(['host: asked_soon' => 2, 'owner: asked_soon' => 2, 'admin: asked_soon' => 2])->and(array_count_values(tmoMails())['host: asked'])->toBe(6);
});

test('a host who muted the space gets the emails and no line', function () {
    Mail::fake();
    NotificationSpaceLevel::query()->create(['user_id' => $this->c['host']->id, 'space_id' => $this->event->space_id, 'level' => 'none']);
    ($this->stored)();
    tmoAsk()->assertOk();
    $this->travelTo(ReplayRequest::query()->sole()->due_at->subDays(2));
    ($this->minute)();
    expect(tmoMails())->toEqualCanonicalizing(['host: asked', 'host: asked_soon', 'owner: asked_soon', 'admin: asked_soon'])->and(tmoLines('host'))->toBe([])->and(tmoLines('owner'))->toHaveCount(1);
});

test('two requests of one person at the same moment for two events: the limit counts both', function () {
    withoutTestTransaction(function (): void {
        tmoSetUp($this);
        $events = EventModel::factory()->count(6)->inSpace($this->space)->hostedBy($this->c['host'])->past()->create()->each(static fn (EventModel $event) => Replay::factory()->of($event)->film(KnowiiReplaySource::File)->create());
        $ask = fn (int $which) => app(AsksAboutReplays::class)->ask($this->c['moderator']->fresh(), $events[$which]->cuid, []);
        array_map($ask, range(0, 3));
        NewFileWriters::together(static fn () => $ask(4), '/^insert into "replay_requests"/', static fn () => expect(static fn () => $ask(5))->toThrow(ConflictException::class, AskAboutReplay::TOO_MANY_OPEN_MESSAGE));
        expect(ReplayRequest::query()->count())->toBe(ReplayRequests::OPEN_IN_COMMUNITY);
    });
});

test('the person finds it in their export, the community exports nothing of it, and it goes with the account or the event', function (string $goes) {
    ($this->stored)();
    $read = static function (string $archive): string {
        $zip = new ZipArchive;
        $zip->open($archive);

        return implode("\n", array_map($zip->getFromIndex(...), range(0, $zip->numFiles - 1)));
    };
    $export = fn (string $who): string => $read(app(ExportsUsers::class)->export($this->c[$who]->fresh()));
    tmoAsk(input: ['at_ms' => 1234, 'sentence' => 'The hat of Zoltan'])->assertOk();
    expect($export('moderator'))->toContain('"at_ms": 1234')->toContain('The hat of Zoltan')->and($export('host'))->not->toContain('Zoltan')
        ->and($read(app(ExportsCommunities::class)->export($this->c['community']->fresh())))->not->toContain('Zoltan')->toContain('they did not agree to be in a replay');
    if ($goes === 'account') {
        // The replay is offline at this moment. Nobody waits any more, and the team decides about it
        $this->travel(7)->days();
        ($this->minute)();
        app(DeletesAccounts::class)->delete($this->c['moderator']->fresh());
        expect(tmoReplay('host')['team'])->toMatchArray(['requests' => []])->and(tmoLines('host'))->toBe([]);
        tmoSave(['published' => true])->assertOk()->assertJsonPath('data.state', 'published');
    } else {
        tmoAnswer('host')->assertOk();
        expect($export('moderator'))->toContain(TMO_NOT_IN_IT['reason'])->toContain('"answer": "not_in_it"')->not->toContain('Zoltan');
        $this->event->delete();
    }
    expect(ReplayRequest::query()->count())->toBe(0);
})->with(['account', 'event']);

test('an answer, the day and another person at the same moment: one after the other, and never half of it', function (string $first, string $standsAt, string $second, bool $isLocked = true) {
    withoutTestTransaction(function () use ($first, $standsAt, $second, $isLocked): void {
        tmoSetUp($this);
        $film = ($this->stored)();
        $ask = fn () => app(AsksAboutReplays::class)->ask($this->c['moderator']->fresh(), $this->event->cuid, []);
        $request = $ask();
        $this->travelTo($request->due_at);
        $answer = fn (string $by, array $input = TMO_NOT_IN_IT): EventModel => app(AsksAboutReplays::class)->answer($this->c[$by]->fresh(), $this->event->fresh(), $request->cuid, $input);
        $tooLate = static fn (array $input) => expect(static fn () => $answer('owner', $input))->toThrow(ConflictException::class, AskAboutReplay::ANSWERED_MEANWHILE_MESSAGE);
        $acts = [
            'not in it' => static fn () => $answer('host'),
            'the owner says it too' => static fn () => $tooLate(['answer' => 'not_in_it', 'reason' => 'Never']),
            'the owner takes somebody out' => fn () => $tooLate(['answer' => 'taken_out', 'person' => $this->c['other']->cuid]),
            'the day' => static fn () => FilmsThatGo::takeOffline(false),
            'other goes out' => fn () => app(TakesPeopleOut::class)->takeOutOneself($this->c['other']->fresh(), $this->event->cuid),
            'they ask twice' => $ask,
        ];
        $first === 'they ask twice' ? $request->delete() : null;
        NewFileWriters::together($acts[$first], $standsAt, $acts[$second], $isLocked);
        $now = ReplayRequest::query()->sole();
        expect([$now->answer?->value, $now->reason, $film->refresh()->published_at !== null, $film->state->value])->toBe(match (true) {
            // After the day somebody publishes it again, whether the minute or the answer was first
            in_array('not in it', [$first, $second], true) => [...array_values(TMO_NOT_IN_IT), false, 'ready'],
            // The film is made again, and it does not come back by itself
            $second === 'other goes out' => [null, null, false, 'waiting'],
            default => [null, null, true, 'ready'],
        })->and(Notification::query()->where('user_id', $this->c['host']->id)->where('dedupe_key', 'like', FilmMessages::KEY_OF_REQUESTS.'%')->count())->toBe($now->answer === null ? 1 : 0);
    });
})->with([
    ['not in it', '/^update "replays"/', 'the day'],
    // The answer took the replay offline before it, so the minute finds nothing to do
    ['not in it', '/^update "replay_requests"/', 'the day', false],
    ['the day', '/^update "replays"/', 'not in it'],
    ['not in it', '/^update "replay_requests"/', 'the owner says it too'],
    ['not in it', '/^update "replay_requests"/', 'the owner takes somebody out'],
    ['the day', '/^update "replays"/', 'other goes out'],
    ['they ask twice', '/^insert into "replay_requests"/', 'they ask twice'],
]);

test('while the film is made nobody answers a request, and its day goes on', function (bool $isOut) {
    ($this->stored)();
    tmoAsk()->assertOk();
    $due = ReplayRequest::query()->sole()->due_at;
    $answer = $isOut ? ['answer' => 'taken_out', 'person' => $this->c['member']->cuid] : TMO_NOT_IN_IT;
    tmoSelf('other')->assertOk();
    $refused = fn () => tmoAnswer('host', $answer)->assertConflict()->assertJsonPath('message', AskAboutReplay::NO_FILM_YET_MESSAGE)
        ->assertJsonPath('data.team.state', Replay::query()->sole()->state->value)->assertJsonCount(1, 'data.team.requests');
    $refused();
    Replay::query()->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'broken']);
    $refused();
    expect(ReplayRequest::query()->sole())->answered_at->toBeNull()->due_at->toEqual($due)
        ->and(tmoMine('member')['taken_out_at'])->toBeNull();

    // It comes back after the day: offline, until the answer
    Replay::query()->update(['state' => KnowiiReplayState::Waiting, 'failed_reason' => null]);
    $this->travelTo($due);
    tmoComesBack($this);
    expect(tmoReplay('member')['state'])->toBe('absent');
    tmoAnswer('host', $answer)->assertOk()->assertJsonPath('data.team.requests', []);
})->with(['"not in it"' => false, 'somebody is taken out' => true]);

test('stopped by force at any step while the film is made again for another person, each part of a request is wholly there or not at all', function () {
    withoutTestTransaction(function (): void {
        tmoSetUp($this);
        $film = ($this->stored)();
        tmoSelf('other')->assertOk();
        ($this->minute)();
        expect($film->refresh()->state)->toBe(KnowiiReplayState::Making);
        // The messages wait in the database, as on a server
        config()->set('queue.default', 'database');
        $told = fn (): array => [ReplayRequest::query()->count(), (int) ReplayRequest::query()->sum('told'), Notification::query()->where('user_id', $this->c['host']->id)->where('dedupe_key', 'like', FilmMessages::KEY_OF_REQUESTS.'%')->count(), MailDelivery::query()->where('user_id', $this->c['host']->id)->count()];

        // The request with its message
        $steps = tmoKilledAtEachStep(fn () => app(AsksAboutReplays::class)->ask($this->c['moderator']->fresh(), $this->event->cuid, ['sentence' => 'Me']), static fn (int $step) => expect($told())->toBeIn([[0, 0, 0, 0], [1, 1, 1, 1]], "step {$step}"));
        expect($steps)->toBeGreaterThan(10)->and($told())->toBe([1, 1, 1, 1]);
        // The film is stored in the middle of these days
        $this->films->done($film->cuid);
        ($this->minute)();
        tmoKilledAtEachStep(static fn () => app(FinishesFilms::class)->finish(), static fn (int $step) => expect([$film->refresh()->state->value, $film->published_at !== null, ReplayRequest::query()->whereNull('answered_at')->count()])->toBeIn([['making', true, 1], ['ready', true, 1]], "step {$step}"));
        expect($film->refresh()->state)->toBe(KnowiiReplayState::Ready);
        // The day
        $this->travelTo(ReplayRequest::query()->sole()->due_at);
        $steps = tmoKilledAtEachStep(static fn () => FilmsThatGo::takeOffline(false), static fn (int $step) => expect([$film->refresh()->path !== null, ReplayRequest::query()->sole()->answered_at])->toBe([true, null], "step {$step}"));
        expect($steps)->toBeGreaterThan(4)->and($film->refresh()->published_at)->toBeNull();
        // The answer
        $answer = fn () => app(AsksAboutReplays::class)->answer($this->c['admin']->fresh(), $this->event->fresh(), ReplayRequest::query()->sole()->cuid, TMO_NOT_IN_IT);
        $isOver = false;
        DB::table('jobs')->delete();
        tmoKilledAtEachStep(static fn () => rescue($answer, report: false), static function (int $step) use ($told, &$isOver): void {
            $request = ReplayRequest::query()->sole();
            $isOver = $request->answer !== null;
            expect([$request->reason !== null, $request->sentence === null, $told()[2] === 0, DB::table('jobs')->where('payload', 'like', '%WriteRemoval%')->exists()])->toBe([$isOver, $isOver, $isOver, $isOver], "step {$step}");
        });
        expect($isOver)->toBeTrue();
        // And the host deletes the replay
        DB::table('jobs')->delete();
        $steps = tmoKilledAtEachStep(fn () => app(RemovesReplays::class)->remove($this->c['host']->fresh(), $this->event->fresh()),
            static fn (int $step) => expect(DB::table('jobs')->where('payload', 'like', '%WriteRemoval%')->count())->toBe($film->fresh() === null ? 1 : 0, "step {$step}"));
        expect($steps)->toBeGreaterThan(4)->and($film->fresh())->toBeNull();
    });
});

// After a restore (point 14): the database of Monday comes back, and the list of what went since is newer
// ---------------------------------------------------------------------------------------------------------------------

/**
 * What `$tuesday` does is undone in the database, and is in the list. No backup has the files of a recording
 */
function tmoRestored(Closure $tuesday, bool $hasFiles = false): void
{
    Queue::fake([WriteRemoval::class]);
    DB::beginTransaction();
    test()->travel(1)->days();
    $tuesday();
    $lines = Queue::pushed(WriteRemoval::class)->map(static fn (WriteRemoval $job): RemovalLine => $job->line);
    // The job writes each of them
    expect($lines->filter(ApplyRemovals::isOpen(...))->all())->toBe([]);
    DB::rollBack();
    $lines->each(RemovalList::write(...));
    $hasFiles ? null : Storage::fake('media-work');
}

function tmoStarts(int $exitCode = 0): string
{
    $code = Artisan::call('removals:apply');
    $said = trim(Artisan::output());
    expect($code)->toBe($exitCode, $said);

    return $said;
}

/**
 * @return array<string, string>
 */
function tmoRows(): array
{
    return array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), array_combine($tables = ['users', 'communities', 'posts', 'replays', 'replay_people', 'recording_people', 'replay_requests'], $tables));
}

test('what people deleted and took out after the backup stays so, and what comes later is not touched', function () {
    $film = ($this->stored)();
    $second = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $removed = Replay::factory()->of($second)->film()->create(['published_at' => now()]);
    $text = Post::factory()->create(['community_id' => $this->c['community']->id, 'author_id' => $this->c['member']->id]);
    $blue = $this->c['member'];
    tmoRestored(function () use ($blue, $second): void {
        tmoSelf('other')->assertOk();
        app(DeletesAccounts::class)->delete($blue->fresh(), ['replays' => 'leave', 'delete_content' => true]);
        app(RemovesReplays::class)->remove($this->c['host'], $second);
    });
    $out = now();
    expect(tmoWatches())->toBeTrue()->and($blue->fresh())->not->toBeNull()->and($removed->fresh())->not->toBeNull();

    $this->travel(1)->days();
    expect(tmoStarts())->toBe('Removals of before the restore: 3 done again, 0 failed.');
    expect(tmoWatches())->toBeFalse()->and(tmoCounts())->toBeFalse()
        ->and($film->refresh()->goes_at->equalTo($out->copy()->addDays(FilmsThatGo::DAYS)))->toBeTrue()
        ->and(RecordingPerson::query()->where('user_id', $this->c['other']->id)->sole())->taken_out_at->equalTo($out)->toBeTrue()->taken_out_by_team->toBeFalse()
        // Whoever stays is still in the lists
        ->and($film->people()->orderBy('id')->pluck('user_id')->all())->toEqualCanonicalizing([null, $this->c['other']->id])
        ->and($blue->fresh())->toBeNull()->and($text->fresh())->toBeNull()->and($removed->fresh())->toBeNull();

    // Later: another account with the address, another replay of the event, and another yes of the person
    User::factory()->create(['email' => $blue->email]);
    Replay::factory()->of($second)->film()->create(['published_at' => now()]);
    recordedSession($this->event, 'other');
    $rows = tmoRows();
    expect([tmoStarts(), tmoStarts()])->toBe(['', ''])->and(tmoRows())->toBe($rows)->and(tmoCounts())->toBeTrue()
        ->and(Artisan::call('app:health', ['--only' => 'removals']))->toBe(0);
});

test('after a restore the film is made again when its files are there, and goes at once when the seven days are over', function (bool $hasFiles) {
    $film = ($this->stored)();
    tmoRestored(fn () => tmoTeam('host', 'other')->assertOk(), $hasFiles);
    $this->travel($hasFiles ? 1 : FilmsThatGo::DAYS)->days();
    tmoStarts();
    expect($film->refresh()->path)->toBeNull()->and($film->failed_reason)->toBe($hasFiles ? null : KnowiiFilmProblem::TakenOut)
        ->and(RecordingPerson::query()->where('user_id', $this->c['other']->id)->sole()->taken_out_by_team)->toBeTrue()
        ->and(tmoMakesTheRest(['film' => $film]))->toBe(['film' => $hasFiles ? [$this->c['member']->id] : []]);
})->with(['the files are there' => true, 'the days are over' => false]);

test('an account goes out of each replay after a restore when it said so, or when nobody had to ask', function (?string $answer) {
    $film = ($this->stored)();
    $text = Post::factory()->create(['community_id' => $this->c['community']->id, 'author_id' => $this->c['other']->id]);
    tmoRestored(function () use ($answer): void {
        $answer === null ? app(DeletesEvents::class)->delete($this->c['host'], $this->event->fresh()) : null;
        app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => $answer]);
    });
    tmoStarts();
    expect($this->c['other']->fresh())->toBeNull()->and($film->refresh())->path->toBeNull()->failed_reason->toBe(KnowiiFilmProblem::TakenOut)
        // Nobody asked for the texts to go
        ->and($text->fresh())->not->toBeNull();
})->with(['take_out', null]);

test('a link that was deleted after the backup goes again too', function () {
    ($this->stored)();
    $second = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $link = Replay::factory()->of($second)->create(['published_at' => now()]);
    expect($link->source)->toBe(KnowiiReplaySource::Link);
    tmoRestored(fn () => app(RemovesReplays::class)->remove($this->c['host'], $second));
    tmoStarts();
    expect($link->fresh())->toBeNull();
});

test('a yes that is newer than the line stays, also when the line was not done yet', function () {
    ($this->stored)();
    tmoRestored(fn () => tmoSelf('other')->assertOk());
    $this->travel(1)->hours();
    $later = recordedSession($this->event, 'other');
    // And the yes to another event, from before the line
    $second = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $elsewhere = recordedSession($second, 'other');
    $elsewhere->people()->update(['agreed_at' => now()->subDays(3)]);
    tmoStarts();
    expect(tmoStarts())->toBe('')->and($elsewhere->people()->sole()->taken_out_at)->toBeNull();
    expect($later->people()->sole()->taken_out_at)->toBeNull()->and($this->recording->people()->where('user_id', $this->c['other']->id)->sole()->taken_out_at)->not->toBeNull();
});

test('a yes of the moment of the line or before it is over, also when the recorder wrote it down later', function () {
    ($this->stored)();
    $yes = $this->recording->people()->where('user_id', $this->c['other']->id)->sole();
    $line = RemovalLine::person($this->c['other']->cuid, $this->event->cuid, $yes->agreed_at, false);
    expect(ApplyRemovals::isOpen($line))->toBeTrue()
        // A line is about its event only
        ->and(ApplyRemovals::isOpen(RemovalLine::person($this->c['other']->cuid, 'anotherevent', now(), false)))->toBeFalse();
    RemovalList::write($line);
    tmoStarts();
    expect($yes->refresh()->taken_out_at)->not->toBeNull()->and(tmoCounts())->toBeFalse()->and(ApplyRemovals::isOpen($line))->toBeFalse();

    // A list that was on its way: the proofs do not count this yes, and the line of the person is written
    $late = $yes->replicate()->forceFill(['cuid' => 'lateyes'.str_repeat('x', 17), 'agreed_at' => $yes->agreed_at->copy()->subSecond(), 'taken_out_at' => null]);
    $late->save();
    expect(tmoCounts())->toBeFalse()->and(ApplyRemovals::isOpen($line))->toBeFalse()->and(tmoStarts())->toBe('')->and($late->refresh()->taken_out_at)->toBeNull();
});

test('a community that did not go with the account stays, without the person, until the operator says whose it is', function () {
    [$owner, $given] = [$this->c['owner'], $this->c['community']];
    $own = Community::factory()->create(['owner_id' => $owner->id]);
    // Somebody of a sign-in provider, without a community
    $another = User::factory()->withUserProfile()->create(['password' => null, 'email_verified_at' => null]);
    tmoRestored(function () use ($owner, $given): void {
        $given->update(['owner_id' => $this->c['admin']->id]);
        app(DeletesAccounts::class)->delete($owner->fresh(), ['communities' => [Community::query()->where('owner_id', $owner->id)->sole()->cuid]]);
    });
    tmoStarts();
    $nobody = $given->refresh()->owner;
    expect($owner->fresh())->toBeNull()->and($own->fresh())->toBeNull()->and($nobody)->name->toBe('Deleted member')->password->toBeNull()->email_verified_at->toBeNull()
        ->and(Artisan::call('app:health', ['--only' => 'removals']))->toBe(1)->and(Artisan::output())->toContain($given->cuid)->not->toContain($own->cuid);
    tmoStarts();
    expect($nobody->fresh())->not->toBeNull();

    $given->users()->detach($this->c['admin']);
    $given->update(['owner_id' => $this->c['admin']->id]);
    tmoStarts();
    expect($nobody->fresh())->toBeNull()->and($another->fresh())->not->toBeNull()->and($given->fresh())->not->toBeNull()->and(Artisan::call('app:health', ['--only' => 'removals']))->toBe(0);
});

test('a community that went with the account of its next owner is named, and stays until the operator says what becomes of it', function (bool $isOwnerGone) {
    [$owner, $given] = [$this->c['owner'], $this->c['community']];
    tmoRestored(function () use ($owner, $given, $isOwnerGone): void {
        $given->update(['owner_id' => $this->c['admin']->id]);
        $isOwnerGone ? app(DeletesAccounts::class)->delete($owner->fresh()) : null;
        $this->travel(1)->seconds();
        app(DeletesAccounts::class)->delete($this->c['admin']->fresh(), ['communities' => [$given->cuid]]);
    });
    $says = function () use ($given): array {
        $code = Artisan::call('app:health', ['--only' => 'removals']);
        $said = Artisan::output();

        return [$code, substr_count($said, $given->cuid), str_contains($said, 'they are there again with an owner of before: '.$given->cuid), str_contains($said, 'Say whose they are')];
    };
    // Before the start, the line of the account says it all
    expect($says())->toBe([1, 0, false, false]);
    tmoStarts();
    expect($this->c['admin']->fresh())->toBeNull()->and($given->refresh()->owner->is($owner))->toBe(! $isOwnerGone)->and($says())->toBe([1, 1, true, false]);

    // It stays, and then it needs an owner when it has none
    Storage::disk(RemovalList::DISK)->put("community-{$given->cuid}.keep", '');
    tmoStarts();
    expect($given->fresh())->not->toBeNull()->and($says())->toBe($isOwnerGone ? [1, 1, false, true] : [0, 0, false, false]);

    // The next account that takes it along ends this
    app(DeletesAccounts::class)->delete($given->owner->fresh(), ['communities' => [$given->cuid]]);
    expect($given->fresh())->toBeNull()->and(Storage::disk(RemovalList::DISK)->exists("community-{$given->cuid}.keep"))->toBeFalse()->and($says())->toBe([0, 0, false, false]);
})->with(['the owner of before is there' => false, 'the owner of before went too' => true]);

test('a request with an answer does not take the replay offline after a restore', function () {
    ($this->stored)();
    tmoAsk()->assertOk();
    tmoRestored(fn () => tmoAnswer('host')->assertOk());
    $this->travel(8)->days();
    expect([tmoStarts(), tmoStarts()])->toBe(['Removals of before the restore: 1 done again, 0 failed.', '']);
    ($this->minute)();
    // What the host wrote is in no list
    expect(tmoWatches())->toBeTrue()->and(tmoMine('moderator')['request'])->toMatchArray(['answer' => 'not_in_it', 'reason' => null]);
    tmoAsk()->assertConflict();
});

test('a line that fails takes the replay offline until it is done, and holds no other line', function (Closure $removal, bool $isAccount = false) {
    $film = ($this->stored)();
    // The replay of another event, with the same person in it: the line of the account is about it too, and the two others are not
    $second = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    $another = Replay::factory()->of($second)->film()->create(['published_at' => now()]);
    $another->people()->create(['user_id' => $this->c[$isAccount ? 'member' : 'other']->id]);
    tmoRestored(function () use ($removal): void {
        $removal($this);
        $this->travel(1)->seconds();
        app(DeletesAccounts::class)->delete($this->c['moderator']->fresh());
    });
    $isBroken = true;
    DB::beforeExecuting(static function (string $sql) use (&$isBroken): void {
        throw_if($isBroken && preg_match('/^update "replays" set .*"(path|goes_at)"|^delete from "replays"/', $sql) === 1, new RuntimeException('It does not work'));
    });
    expect(tmoStarts())->toContain('1 done again, 1 failed')->and($film->refresh())->published_at->toBeNull()->path->not->toBeNull()->and($this->c['moderator']->fresh())->toBeNull()
        // Nobody else's replay
        ->and($another->refresh()->published_at)->not->toBeNull()
        ->and(Artisan::call('app:health', ['--only' => 'removals']))->toBe(1)->and(Artisan::output())->toContain('Lines of the list of removals that are not done: 1');
    tmoSave(['url' => 'https://example.com/cut', 'published' => true])->assertConflict();
    tmoSave(['published' => true])->assertConflict()->assertJsonPath('message', SaveReplay::NOT_RESTORED_MESSAGE);

    $isBroken = false;
    expect([tmoStarts(), tmoStarts()])->toBe(['Removals of before the restore: 1 done again, 0 failed.', ''])->and($film->fresh()?->published_at)->toBeNull();
})->with([
    'a person' => [static fn ($test) => tmoSelf('other')->assertOk()],
    'an account' => [static fn ($test) => app(DeletesAccounts::class)->delete($test->c['other']->fresh(), ['replays' => 'take_out']), true],
    'a replay' => [static fn ($test) => app(RemovesReplays::class)->remove($test->c['host'], $test->event)],
]);

test('the site does not open when a replay of a line stays online, whatever the next line says', function () {
    $film = ($this->stored)();
    tmoRestored(function (): void {
        tmoSelf('other')->assertOk();
        $this->travel(1)->seconds();
        app(DeletesAccounts::class)->delete($this->c['member']->fresh(), ['replays' => 'leave']);
    });
    DB::beforeExecuting(static fn (string $sql) => preg_match('/^(update "replays"|delete from "users")/', $sql) === 1 ? throw new RuntimeException('It does not work') : null);
    Log::spy();
    expect(tmoStarts(1))->toContain('0 done again, 2 failed', 'the site must not open')->and($film->refresh()->published_at)->not->toBeNull();
    // No log line says who went out
    Log::shouldHaveReceived('error')->withArgs(fn (string $words, array $more): bool => $more === ['kind' => 'person', 'id' => $this->event->cuid])->once();
});

test('the line of an account that stays in its replays takes none of them offline when it fails', function () {
    $film = ($this->stored)();
    tmoRestored(fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['replays' => 'leave']));
    DB::beforeExecuting(static fn (string $sql) => str_starts_with($sql, 'delete from "users"') ? throw new RuntimeException('It does not work') : null);
    expect(tmoStarts())->toContain('0 done again, 1 failed', 'An account that was deleted can still be there')->and($film->refresh()->published_at)->not->toBeNull();
    // And they hold nothing
    tmoSave(['published' => false])->assertOk();
    tmoSave(['published' => true])->assertOk();
});
