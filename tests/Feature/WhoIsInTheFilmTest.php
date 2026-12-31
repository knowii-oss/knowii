<?php

use App\Actions\Events\SaveReplay;
use App\Actions\Films\FinishFilms;
use App\ApiRoutes;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Films\FilmOrder;
use App\Support\Films\FilmWork;
use App\Support\Rooms\RecordingParts;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\NewFileWriters;

/*
 * Who and what is in the film of an event (#1941, ADR 0104): the people and the recordings of the order that made it. The people who run the
 * event read the names, and nobody else learns a name or a number.
 */

beforeEach(function () {
    Storage::fake('replays');
    $this->recording = filmsSetUp($this, 'member', 'other');
    $this->minute = function (): void {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
    };
    /** The film maker made the next film of the event, and nobody stored it yet */
    $this->made = function (): Replay {
        ($this->minute)();
        $film = Replay::query()->sole();
        $this->films->done($film->cuid);
        ($this->minute)();

        return $film->refresh();
    };
    $this->stored = function (): Replay {
        $film = ($this->made)();
        expect(app(FinishesFilms::class)->finish())->toBe(1);

        return $film->refresh();
    };
});

/**
 * The accounts in the film, by their names in `$this->c`. An account that was deleted is `gone`
 *
 * @return list<string>
 */
function witPeople(): array
{
    return ReplayPerson::query()->orderBy('id')->pluck('user_id')
        ->map(static fn (?int $id): string => (string) (array_find_key(test()->c, static fn ($account): bool => $account instanceof User && $account->id === $id) ?? 'gone'))->all();
}

function witPath(string $path): string
{
    $event = test()->event;

    return ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]);
}

/**
 * @param  ?list<string>  $abilities  Of an API token. Null: the session of the browser
 */
function witGet(?string $reader, string $path, ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    if ($reader !== null) {
        $user = User::query()->findOrFail(test()->c[$reader]->id);
        $abilities === null ? test()->actingAs($user) : Sanctum::actingAs($user, $abilities);
    }

    return test()->getJson(str_starts_with($path, '/') ? $path : witPath($path));
}

// What is in the film
// ---------------------------------------------------------------------------------------------------------------------

test('a film keeps the people of its order and its recordings: a yes without a file is not in it', function () {
    // The owner said yes and sent nothing. In the second session nobody sent anything
    RecordingPerson::query()->forceCreate(['community_id' => $this->recording->community_id, 'recording_id' => $this->recording->id, 'user_id' => $this->c['owner']->id, 'agreed_at' => now(), 'notice_version' => 'v1', 'first_list' => 1, 'last_list' => 3]);
    recordedSession($this->event);
    $third = recordedSession($this->event, 'member');
    $film = ($this->stored)();

    expect(witPeople())->toBe(['member', 'other'])->and($film->recordings)->toEqual([$this->recording->cuid => 0, $third->cuid => 11_000]);
});

test('a later session is not in a film that is made again, and a new film names its own people', function () {
    $film = ($this->stored)();
    $later = recordedSession($this->event, 'host');
    $all = new Replay(['event_id' => $this->event->id]);
    $order = FilmOrder::ofFilm($film);

    expect(array_column($order->content['people'], 'key'))->toEqualCanonicalizing([$this->c['member']->cuid, $this->c['other']->cuid])
        ->and(array_column($order->content['recordings'], 'folder'))->toBe([$this->recording->cuid])
        ->and(FilmWork::recordingsOf($all)->pluck('id')->all())->toBe([$this->recording->id, $later->id]);
    // It ended first, and it goes first
    $later->update(['ended_at' => now()->subDays(2)]);
    expect(RecordingParts::lastDayOf($film)->gt(RecordingParts::lastDayOf($all)))->toBeTrue();

    // `other` goes out of the files. The film is made again while the event has an open room and a recording that is not checked
    $this->recording->tracks()->where('user_id', $this->c['other']->id)->delete();
    $film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now()->subHours(3)]);
    RoomSession::factory()->of($this->event)->create();
    $later->update(['parts_checked_at' => null]);
    ($this->stored)();

    expect(witPeople())->toBe(['member'])->and($film->refresh()->recordings)->toEqual([$this->recording->cuid => 0])->and($film->path)->not->toBeNull();
});

test('a film never comes when its own files are gone, whatever else was recorded', function () {
    $film = ($this->stored)();
    recordedSession($this->event, 'host');
    $film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now()]);
    $this->recording->update(['size_bytes' => 0, 'parts_deleted_at' => now()]);
    ($this->minute)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('expired');
});

test('a later session gives a failed film no other try and no day, when nothing is left in its own files', function () {
    $film = ($this->stored)();
    $later = recordedSession($this->event, 'host');
    $later->update(['started_at' => $this->recording->started_at]);
    $film->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'broken']);
    $this->recording->update(['size_bytes' => 0]);
    $team = witGet('host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team');

    expect($later->size_bytes)->toBeGreaterThan(0)->and($team['recording_until'])->toBeNull()
        ->and(fn () => app(SavesReplays::class)->save($this->c['host']->fresh(), $this->event->fresh(), ['state' => 'waiting', 'expected_version' => $team['version']]))->toThrow(BusinessException::class, SaveReplay::NEVER_A_FILM_MESSAGE);
    ($this->minute)();
    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('empty');
});

test('a session that no host has seen is not published by itself, and its film has all recordings of now', function () {
    $film = ($this->stored)();
    $film->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'expired', 'published_at' => now(), 'published_by_id' => $this->c['host']->id]);
    $this->travel(1)->hours();
    $later = recordedSession($this->event, 'host');
    $later->update(['started_at' => now()]);
    Event::fake([SpaceContentChanged::class]);
    ($this->stored)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Ready)->published_at->toBeNull()->published_by_id->toBeNull()
        ->and(array_keys($film->recordings))->toEqualCanonicalizing([$this->recording->cuid, $later->cuid])
        ->and(witPeople())->toEqualCanonicalizing(['member', 'other', 'host']);
    Event::assertNotDispatched(SpaceContentChanged::class);
});

// It is published again by itself
// ---------------------------------------------------------------------------------------------------------------------

test('a published film that is made again comes back to the pages of the members, who are told once', function (bool $wasTold) {
    EventAnswer::query()->create(['community_id' => $this->event->community_id, 'event_id' => $this->event->id, 'user_id' => $this->c['member']->id, 'answer' => KnowiiEventAnswer::Yes]);
    $film = ($this->stored)();
    $this->event->update(['replay_notified_at' => $wasTold ? now()->subDay() : null]);
    $film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now(), 'published_at' => now()->subDay()]);
    ($this->made)();
    Event::fake([SpaceContentChanged::class, ReplayChanged::class]);

    expect(app(FinishesFilms::class)->finish())->toBe(1)->and($this->event->fresh()->hasPublishedReplay())->toBeTrue()
        ->and($this->event->fresh()->replay_notified_at)->not->toBeNull()
        ->and(Notification::query()->where('user_id', $this->c['member']->id)->where('kind', KnowiiNotificationKind::EventReplayYes)->count())->toBe($wasTold ? 0 : 1);
    Event::assertDispatched(SpaceContentChanged::class, fn (SpaceContentChanged $event): bool => $event->name === SpaceContentChanged::EVENT_UPDATED && array_values($event->payload) === [$this->event->cuid]);
    Event::assertNotDispatched(ReplayChanged::class);
})->with(['they were told before' => true, 'nobody told them yet' => false]);

// The names
// ---------------------------------------------------------------------------------------------------------------------

test('the people who run the event read the names, and nobody else gets a name or a number', function (bool $isPublished) {
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Public]);
    foreach (['moderator' => KnowiiCommunityMemberRole::Moderator, 'zoe' => null] as $name => $role) {
        $this->c[$name] = User::factory()->withUserProfile()->create();
        $role === null ? null : $this->c['community']->users()->attach($this->c[$name], ['role' => $role]);
    }
    $this->c['zoe']->update(['name' => 'zoë Zebedee-Quill']);
    $this->c['admin']->update(['name' => 'Ada Quillfeather']);
    $gone = User::factory()->create();
    $film = Replay::factory()->of($this->event)->film()->create(['published_at' => $isPublished ? now() : null]);
    $film->people()->createMany([['user_id' => $gone->id], ['user_id' => $this->c['zoe']->id], ['user_id' => $this->c['admin']->id]]);
    $gone->delete();

    $names = [['cuid' => $this->c['admin']->cuid, 'name' => 'Ada Quillfeather'], ['cuid' => $this->c['zoe']->cuid, 'name' => 'zoë Zebedee-Quill'], ['cuid' => null, 'name' => null]];
    foreach (['host', 'owner', 'admin'] as $reader) {
        expect(witGet($reader, ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk()->json('data.team.people'))->toBe($names)
            ->and(witGet($reader, ApiRoutes::COMMUNITY_SPACE_EVENT)->assertOk()->json('data.replay.team.people'))->toBe($names);
        foreach ([ApiRoutes::COMMUNITY_SPACE_EVENTS, ApiRoutes::COMMUNITY_EVENTS] as $list) {
            $team = witGet($reader, $list.'?period=past')->assertOk()->json('data.0.replay.team') ?? witGet($reader, $list)->json('data.0.replay.team');
            expect($team)->toBeArray()->and($team['people'])->toBeNull();
        }
    }

    // What everybody else gets is the same with these people and without them
    $page = route('events.show', [$this->c['community']->slug, $this->space->slug, $this->event->slug], false);
    $all = static fn (): array => array_map(static fn (?string $reader): array => array_map(
        static fn (string $path): string => (string) witGet($reader, $path)->getContent(),
        [ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, ApiRoutes::COMMUNITY_SPACE_EVENT, ApiRoutes::COMMUNITY_SPACE_EVENTS, ApiRoutes::COMMUNITY_EVENTS],
    ), ['member', 'moderator', 'zoe', null]);
    $with = $all();
    foreach (['member', 'moderator', 'zoe', null] as $reader) {
        $shown = (string) witGet($reader, $page)->getContent();
        expect($shown)->not->toContain('Quillfeather')->and($reader === 'zoe' || ! str_contains($shown, 'Zebedee'))->toBeTrue();
    }
    ReplayPerson::query()->delete();
    expect($all())->toBe($with)->and(implode('', array_merge(...$with)))->not->toContain('people')->not->toContain('Quill');
})->with(['published' => true, 'not published' => false]);

test('a token gets the names with the ability to read events only, also when it writes', function () {
    $film = Replay::factory()->of($this->event)->film()->unpublished()->create();
    $film->people()->create(['user_id' => $this->c['member']->id]);
    $people = [['cuid' => $this->c['member']->cuid, 'name' => $this->c['member']->name]];
    $this->event->update(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2)]);
    $write = function (array $abilities): array {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['host']->id), $abilities);

        return [
            $this->patchJson(witPath(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), ['published' => false])->assertOk()->json('data.team'),
            $this->patchJson(witPath(ApiRoutes::COMMUNITY_SPACE_EVENT), ['notes' => 'The slides'])->assertOk()->json('data.replay.team'),
            // The refusal gives the replay of now
            $this->patchJson(witPath(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY), ['published' => false, 'expected_version' => 'before'])->assertConflict()->json('data.team'),
        ];
    };

    expect(witGet('host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, ['events:read'])->json('data.team.people'))->toBe($people)
        ->and(array_column($write(['events:read', 'events:write']), 'people'))->toBe([$people, $people, $people]);
    foreach ($write(['events:write']) as $team) {
        expect($team['state'])->toBe('ready')->and($team['people'])->toBeNull();
    }
    witGet('host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, ['events:write'])->assertForbidden();
});

// The last minute, with real processes
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Two processes: the first one stands still before this statement, the second one runs until it waits for a row of the first (or to its end, when
 * nothing is locked yet), and then the first one goes on
 */
function witTogether(Closure $first, string $standsAt, Closure $second, bool $isLocked = true): void
{
    // A film that is not stored after an error says it here, and not in the log
    Exceptions::fake()->throwOnReport();
    $one = NewFileWriters::process($first, static function () use ($standsAt): void {
        $isOver = false;
        DB::beforeExecuting(static function (string $query) use ($standsAt, &$isOver): void {
            if (! $isOver && preg_match($standsAt, $query) === 1) {
                $isOver = true;
                posix_kill(getmypid(), SIGSTOP);
            }
        });
    });
    $two = null;
    try {
        pcntl_waitpid($one, $status, WUNTRACED);
        expect(pcntl_wifstopped($status))->toBeTrue('the first one stands at its statement');
        $two = NewFileWriters::process($second, static fn () => DB::statement("SET application_name = 'the second one'"));
        $waits = false;
        for ($tries = 0; $isLocked && $tries < 1000 && ! $waits; $tries++) {
            usleep(10_000);
            $waits = DB::table('pg_stat_activity')->where('application_name', 'the second one')->where('wait_event_type', 'Lock')->exists();
        }
        expect($waits)->toBe($isLocked, 'the second one waits for a row of the first');
        $signals = $isLocked ? [] : [pcntl_waitpid($two, $status) === $two ? pcntl_wtermsig($status) : null];
        posix_kill($one, SIGCONT);
        expect([...$signals, NewFileWriters::end($one), ...($isLocked ? [NewFileWriters::end($two)] : [])])->toBe([SIGTERM, SIGTERM], 'both came to their end');
    } finally {
        foreach (array_filter([$one, $two]) as $child) {
            posix_kill($child, SIGKILL);
        }
    }
}

/**
 * Not one file more or less than the row of the film says, an hour after the last delete
 */
function witFiles(): array
{
    test()->travel(2)->hours();
    test()->artisan('storage:settle')->assertSuccessful();

    return Storage::disk('replays')->allFiles();
}

const WIT_WRITES_THE_PEOPLE = '/^insert into "replay_people"/';

test('an account that is deleted while its film is stored is in the film, or the film is not stored', function (bool $isAccountFirst) {
    withoutTestTransaction(function () use ($isAccountFirst): void {
        $this->recording = filmsSetUp($this, 'member', 'other');
        $film = ($this->made)();
        $delete = fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password']);
        $store = static fn () => app(FinishesFilms::class)->finish();
        $isAccountFirst ? witTogether($delete, '/^update "recordings"/', $store) : witTogether($store, WIT_WRITES_THE_PEOPLE, $delete);

        expect(User::query()->find($this->c['other']->id))->toBeNull()
            ->and($film->refresh()->state)->toBe($isAccountFirst ? KnowiiReplayState::Waiting : KnowiiReplayState::Ready)
            ->and(witPeople())->toBe($isAccountFirst ? [] : ['member', 'gone'])
            ->and(witFiles())->toBe($isAccountFirst ? [] : [$film->path]);
    });
})->with(['the account first' => true, 'the film first' => false]);

test('a replay that is removed while its film is stored leaves no film and no name', function (bool $isRemovalFirst) {
    withoutTestTransaction(function () use ($isRemovalFirst): void {
        $this->recording = filmsSetUp($this, 'member', 'other');
        ($this->made)();
        $remove = fn () => app(RemovesReplays::class)->remove($this->c['host'], EventModel::query()->findOrFail($this->event->id));
        $store = static fn () => app(FinishesFilms::class)->finish();
        $isRemovalFirst ? witTogether($remove, '/^delete from "replays"/', $store) : witTogether($store, WIT_WRITES_THE_PEOPLE, $remove);

        expect(Replay::query()->count())->toBe(0)->and(ReplayPerson::query()->count())->toBe(0)->and(Recording::query()->sole()->parts_deleted_at)->not->toBeNull()->and(witFiles())->toBe([]);
    });
})->with(['the removal first' => true, 'the film first' => false]);

test('two runs that store the same film at once store it once, with each person once', function (string $standsAt, bool $isLocked) {
    withoutTestTransaction(function () use ($standsAt, $isLocked): void {
        $this->recording = filmsSetUp($this, 'member', 'other');
        $film = ($this->made)();
        // As if the lock of a run did not hold: a connection that went away gives it back
        $store = static fn () => Closure::bind(static fn (): bool => FinishFilms::finishOne(Replay::query()->with('event.community')->sole()), null, FinishFilms::class)();
        witTogether($store, $standsAt, $store, $isLocked);

        expect($film->refresh()->state)->toBe(KnowiiReplayState::Ready)->and(witPeople())->toBe(['member', 'other'])->and(witFiles())->toBe([$film->path]);
    });
})->with(['the first one has the rows' => [WIT_WRITES_THE_PEOPLE, true], 'the first one has its copy only' => ['/"users".* for key share/', false]]);

test('a run that begins while another one stores a film stores nothing', function () {
    withoutTestTransaction(function (): void {
        $this->recording = filmsSetUp($this, 'member', 'other');
        $film = ($this->made)();
        witTogether(static fn () => expect(app(FinishesFilms::class)->finish())->toBe(1), WIT_WRITES_THE_PEOPLE, static fn () => expect(app(FinishesFilms::class)->finish())->toBeNull(), false);

        expect(witPeople())->toBe(['member', 'other'])->and(witFiles())->toBe([$film->refresh()->path]);
    });
});

// What came out of its review
// ---------------------------------------------------------------------------------------------------------------------
test('a film waits while the lists of its recordings are away, and nobody of it is left out later', function (bool $isOneOfTwo) {
    $second = $isOneOfTwo ? recordedSession($this->event, 'host') : null;
    $film = ($this->made)();
    $list = "recordings/{$this->recording->cuid}/list.jsonl";
    Storage::disk('media-work')->move($list, 'away');

    expect(app(FinishesFilms::class)->finish())->toBe(0)->and($film->refresh())->state->toBe(KnowiiReplayState::Making)->failed_reason->toBe(KnowiiFilmProblem::NoPlace)->path->toBeNull()->tries->toBe(0)
        ->and(Storage::disk('replays')->allFiles())->toBe([]);

    Storage::disk('media-work')->move('away', $list);
    expect(app(FinishesFilms::class)->finish())->toBe(1)
        ->and(witPeople())->toBe(['member', ...($isOneOfTwo ? ['host'] : []), 'other'])
        ->and(array_keys($film->refresh()->recordings))->toEqualCanonicalizing([$this->recording->cuid, ...($second === null ? [] : [$second->cuid])]);
})->with(['the only one' => false, 'one of two' => true]);

test('a session that began before a film was given up gets a film of its own, which nobody publishes', function () {
    $film = ($this->stored)();
    $later = recordedSession($this->event, 'host');
    $film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now(), 'published_at' => now()]);
    $this->recording->update(['size_bytes' => 0, 'parts_deleted_at' => now()]);
    ($this->minute)();
    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->failed_reason->value->toBe('expired')->updated_at->gt($later->started_at)->toBeTrue();
    ($this->stored)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Ready)->published_at->toBeNull()->recordings->toEqual([$later->cuid => 0])->and(witPeople())->toBe(['host']);
});

test('a failed film that can be tried again keeps its place beside a session of before', function () {
    $film = ($this->stored)();
    recordedSession($this->event, 'host');
    $this->travel(1)->minutes();
    $film->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'broken']);
    ($this->minute)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->recordings->toEqual([$this->recording->cuid => 0]);
});

test('the film and a yes of a new owner, who locks the community before the accounts, both come to their end', function () {
    withoutTestTransaction(function (): void {
        $this->recording = filmsSetUp($this, 'member', 'other');
        $film = ($this->made)();
        $accept = transferAsked($this->c['owner'], $this->c['community'], $this->c['member']);
        witTogether(static fn () => expect(app(FinishesFilms::class)->finish())->toBe(1), '/from "communities".* for no key update/', $accept);

        expect($film->refresh()->state)->toBe(KnowiiReplayState::Ready)->and(witPeople())->toBe(['member', 'other'])
            ->and($this->c['community']->fresh()->owner_id)->toBe($this->c['member']->id)->and(witFiles())->toBe([$film->path]);
    });
});

test('a film is stored in the same run after a deadlock, once', function () {
    withoutTestTransaction(function (): void {
        $this->recording = filmsSetUp($this, 'member', 'other');
        $film = ($this->made)();
        $ended = deadlockOnce('insert into "replay_people"');

        expect(app(FinishesFilms::class)->finish())->toBe(1)->and($ended)->not->toBeEmpty()
            ->and($film->refresh()->state)->toBe(KnowiiReplayState::Ready)->and(witPeople())->toBe(['member', 'other'])->and(witFiles())->toBe([$film->path]);
    });
});

test('a session that no host has seen, because its files could not be read, takes a published film back', function (bool $isUnseen) {
    $second = recordedSession($this->event, 'host');
    $film = ($this->stored)();
    // The first film had the first session only, and a host published it
    $film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now(), 'published_at' => now(), 'published_by_id' => $this->c['host']->id,
        'recordings' => [$this->recording->cuid => 0, $second->cuid => $isUnseen ? null : 11_000]]);
    $this->event->update(['replay_notified_at' => now()]);
    ($this->stored)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Ready)->recordings->toEqual([$this->recording->cuid => 0, $second->cuid => 11_000])
        ->and($this->event->fresh()->hasPublishedReplay())->toBe(! $isUnseen)->and($film->published_by_id)->toBe($isUnseen ? null : $this->c['host']->id)
        ->and(Notification::query()->where('user_id', $this->c['host']->id)->where('kind', KnowiiNotificationKind::EventRecording)->exists())->toBe($isUnseen);
})->with(['its files can be read now' => true, 'a host has seen it' => false]);

test('a film keeps the session that could not be read, and says how much its order left out', function () {
    $second = recordedSession($this->event, 'host');
    // A no that nobody could confirm cuts off the end of the first session
    $this->recording->update(['unconfirmed_at' => '2026-11-10 09:00:06']);
    $film = ($this->made)();
    $leftOut = FilmOrder::ofFilm($film)->missingMs;
    $this->films->has($film->cuid, $film->work_sum, missingMs: 70, recordings: [$this->recording->cuid => 0]);
    expect(app(FinishesFilms::class)->finish())->toBe(1)->and($leftOut)->toBeGreaterThan(0)
        ->and($film->refresh())->recordings->toEqual([$this->recording->cuid => 0, $second->cuid => null])->missing_ms->toBe($leftOut + 70);
});

test('a film with nothing in its own files is not begun again each minute', function () {
    $film = ($this->stored)();
    $this->travel(1)->minutes();
    $film->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'empty']);
    ($this->minute)();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Failed)->recordings->toEqual([$this->recording->cuid => 0]);
});

test('no line of the log names a person of a film', function () {
    $lines = [];
    Log::listen(static function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context, JSON_THROW_ON_ERROR);
    });
    ($this->stored)();

    expect($all = implode("\n", $lines))->toContain('A film is stored');
    foreach (['member', 'other'] as $person) {
        expect($all)->not->toContain($this->c[$person]->name)->not->toContain($this->c[$person]->cuid);
    }
});
