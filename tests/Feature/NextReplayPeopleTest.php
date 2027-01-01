<?php

use App\ApiRoutes;
use App\Contracts\Events\MakesNextReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplayState;
use App\Jobs\CheckRecordingParts;
use App\Jobs\HoldFilmsBack;
use App\Jobs\WriteRemoval;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\Removals\RemovalLine;
use App\Support\Removals\RemovalList;
use App\Support\Rooms\RecordingList;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\NewFileWriters;

// The people of a replay and of a newer one (ADR 0104, point 19): `member` is only in the first session, `other` in both, `moderator` and `owner`
// only in the later one

/**
 * The replay of the first session is published, and the later session is recorded
 */
function nrpSetUp(object $test): void
{
    Storage::fake('replays');
    $test->first = filmsSetUp($test, 'member', 'other');
    $test->event->update(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    nrpMake();
    Replay::query()->sole()->update(['published_at' => now()]);
    $test->later = recordedSession($test->event, 'other', 'moderator', 'owner');
}

function nrpMinute(): void
{
    test()->travel(1)->minutes();
    test()->artisan('rooms:settle')->assertSuccessful();
}

/** Each film that waits is made and stored */
function nrpMake(): void
{
    for ($turn = 0; $turn < 4; $turn++) {
        nrpMinute();
        $film = Replay::query()->where('state', KnowiiReplayState::Making)->first();
        if ($film !== null) {
            test()->films->done($film->cuid);
            nrpMinute();
            app(FinishesFilms::class)->finish();
        }
    }
}

function nrpFilm(bool $isNext = false): ?Replay
{
    return Replay::query()->where('is_next', $isNext)->first();
}

/** @return list<string> */
function nrpNames(?Replay $film): array
{
    return $film === null || $film->path === null ? [] : $film->people()->get()->map(static fn ($one): string => (string) array_find_key(test()->c, static fn ($account): bool => $account instanceof User && $account->id === $one->user_id))->sort()->values()->all();
}

function nrpCall(string $method, string $reader, string $path = ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, array $input = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web');
    $event = test()->event;
    $path = str_starts_with($path, '/') ? $path : '/'.ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]);

    return test()->json($method, $path, $input);
}

function nrpAsk(): void
{
    app(MakesNextReplays::class)->make(test()->c['host']->fresh(), test()->event->fresh());
}

function nrpPublish(): void
{
    app(MakesNextReplays::class)->publish(test()->c['host']->fresh(), test()->event->fresh(), ['published' => true]);
}

function nrpOut(string $name): void
{
    app(TakesPeopleOut::class)->takeOutOneself(User::query()->findOrFail(test()->c[$name]->id), test()->event->cuid);
}

function nrpDelete(string $name, string $replays): void
{
    app(DeletesAccounts::class)->delete(User::query()->findOrFail(test()->c[$name]->id), ['password' => 'password', 'replays' => $replays]);
}

/** No film that is stored has this person, now and after every film that waits is made */
function nrpNeverIn(string $name): void
{
    $cuid = test()->c[$name]->cuid;
    $check = static function () use ($name, $cuid): void {
        foreach (Replay::query()->get() as $film) {
            expect(nrpNames($film))->not->toContain($name);
            if ($film->state !== KnowiiReplayState::Ready && isset(test()->films->orders[$film->cuid]) && $film->work_order !== null) {
                expect(array_column(test()->films->orders[$film->cuid]['people'], 'key'))->not->toContain($cuid);
            }
        }
    };
    $check();
    nrpMake();
    $check();
    expect(DB::table('recording_tracks')->whereIn('user_id', DB::table('users')->where('cuid', $cuid)->select('id'))->exists())->toBeFalse();
}

beforeEach(function () {
    nrpSetUp($this);
});

// Each moment of a newer film
// ---------------------------------------------------------------------------------------------------------------------

test('a person who goes out at any moment of a newer film is in no film from then on', function (string $moment, string $name, bool $isWithAccount) {
    $out = fn () => $isWithAccount ? nrpDelete($name, 'take_out') : nrpOut($name);
    $isOut = false;
    match ($moment) {
        'before it is asked for' => [$out(), rescue(fn () => nrpAsk(), report: false)],
        'while it waits' => [nrpAsk(), $out()],
        'while it is made' => [nrpAsk(), nrpMinute(), $out()],
        'while it is copied' => (function () use ($out, &$isOut): void {
            nrpAsk();
            nrpMinute();
            $this->films->done((string) nrpFilm(true)?->cuid);
            nrpMinute();
            DB::listen(function ($query) use ($out, &$isOut): void {
                if (! $isOut && str_contains($query->sql, '"work_path"') && str_starts_with($query->sql, 'update "replays"')) {
                    $isOut = true;
                    $out();
                }
            });
            app(FinishesFilms::class)->finish();
            expect($isOut)->toBeTrue();
        })(),
        'when it is ready' => [nrpAsk(), nrpMake(), $out()],
        'after it took the place' => [nrpAsk(), nrpMake(), nrpPublish(), $out()],
    };
    nrpNeverIn($name);
    // The same through the address: a member gets no film that has this person
    $watcher = $name === 'member' ? 'other' : 'member';
    $url = nrpCall('GET', $watcher, ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.film.url');
    if ($url !== null) {
        expect(nrpNames(nrpFilm()))->not->toContain($name);
        nrpCall('GET', $watcher, $url)->assertOk();
    }
})->with(['before it is asked for', 'while it waits', 'while it is made', 'while it is copied', 'when it is ready', 'after it took the place'])
    ->with(['first only' => 'member', 'both' => 'other', 'newer only' => 'moderator'])
    ->with(['press' => false, 'account' => true]);

test('after a publication the address of the film of before answers to nobody', function () {
    $old = nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.film.url');
    nrpAsk();
    nrpMake();
    $new = nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.next.film.url');
    nrpCall('GET', 'moderator', $new)->assertNotFound();
    nrpPublish();
    nrpCall('GET', 'moderator', $old)->assertNotFound();
    nrpCall('GET', 'host', $old)->assertNotFound();
    nrpCall('GET', 'moderator', $new)->assertOk();
});

// Somebody who says yes again
// ---------------------------------------------------------------------------------------------------------------------

test('a yes of a later session after "Take me out" counts for a newer film, and the next press takes it from both', function (bool $canBeMadeAgain) {
    $canBeMadeAgain ?: $this->later->update(['ended_at' => now()]);
    $canBeMadeAgain ?: $this->first->update(['ended_at' => now()->subDays(29)->subHour()]);
    nrpOut('other');
    nrpMake();
    $this->travel(1)->minutes();
    recordedSession($this->event, 'other', 'member');
    nrpAsk();
    nrpMake();
    expect(nrpNames(nrpFilm(true)))->toContain('other')
        ->and(nrpCall('GET', 'other', '/api/v1/user/recordings')->json('data.0'))->toMatchArray(['in_the_replay' => false, 'in_a_newer_replay' => true, 'taken_out_at' => null]);
    nrpOut('other');
    // A film that the team keeps for its days shows them on, and no member watches it
    expect(nrpNames(nrpFilm(true)))->not->toContain('other')->and(nrpFilm()?->published_at === null || ! in_array('other', nrpNames(nrpFilm()), true))->toBeTrue();
    nrpMake();
    expect(nrpNames(nrpFilm(true)))->not->toContain('other');
})->with(['the replay was made again' => true, 'the team keeps the replay' => false]);

// A request
// ---------------------------------------------------------------------------------------------------------------------

test('a request is answered "taken out" with a person of the replay that it is about, and not with one of the newer one alone', function () {
    nrpAsk();
    nrpMake();
    nrpCall('POST', 'moderator', '/api/v1/user/recordings/'.$this->event->cuid.'/requests')->assertOk();
    $request = ReplayRequest::query()->sole();
    $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_REQUEST, [
        ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->event->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid, ApiRoutes::PARAM_REPLAY_REQUEST => $request->cuid,
    ]);
    nrpCall('PATCH', 'host', $path, ['answer' => 'taken_out', 'person' => $this->c['owner']->cuid])->assertNotFound();
    expect($request->refresh()->answered_at)->toBeNull()
        ->and(nrpNames(nrpFilm(true)))->toContain('owner');
    nrpCall('PATCH', 'host', $path, ['answer' => 'taken_out', 'person' => $this->c['member']->cuid])->assertOk();
    expect($request->refresh()->answered_at)->not->toBeNull();
});

test('a request keeps its day when the newer film is published, and the person can ask about it after "not in it"', function () {
    nrpAsk();
    nrpMake();
    nrpCall('POST', 'moderator', '/api/v1/user/recordings/'.$this->event->cuid.'/requests')->assertOk();
    nrpPublish();
    $request = ReplayRequest::query()->sole();
    expect($request->answered_at)->toBeNull();
    $this->travel(8)->days();
    nrpMinute();
    expect(nrpFilm()?->published_at)->toBeNull()
        ->and(nrpCall('GET', 'moderator', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.film'))->toBeNull();
});

// The people of a deleted account
// ---------------------------------------------------------------------------------------------------------------------

test('a deleted account that stays in both replays is named by no publication, and one of the replay of now alone is', function () {
    nrpAsk();
    nrpMake();
    nrpDelete('other', 'leave');
    expect(nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.next.deleted_people'))->toBe(0);
    nrpDelete('member', 'leave');
    expect(nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.next.deleted_people'))->toBe(0);
    nrpCall('DELETE', 'host')->assertNoContent();
    nrpAsk();
    nrpMake();
    expect(nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.next.deleted_people'))->toBe(2);
});

test('a publication names each deleted account that only the replay of now has, also beside one that only the newer one has', function () {
    nrpDelete('other', 'leave');
    nrpAsk();
    nrpMake();
    $deleted = static fn (): int => nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.next.deleted_people');
    expect($deleted())->toBe(1);
    nrpDelete('moderator', 'leave');
    expect($deleted())->toBe(1);
    // In both: one mark, and another one for each account
    nrpDelete('member', 'leave');
    $marks = static fn (bool $isNext): array => nrpFilm($isNext)->people()->whereNull('user_id')->pluck('gone')->sort()->values()->all();
    expect($deleted())->toBe(1)->and(array_intersect($marks(false), $marks(true)))->toHaveCount(1)
        ->and(array_unique([...$marks(false), ...$marks(true)]))->toHaveCount(3)->each->toMatch('/^[0-9a-f]{32}$/');
    // Nobody reads the mark
    $read = nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk()->content();
    foreach ([...$marks(false), ...$marks(true)] as $mark) {
        expect($read)->not->toContain($mark);
    }
});

// After a restore
// ---------------------------------------------------------------------------------------------------------------------

/** What `$later` does is undone in the database, and is in the list. The files of the recordings are in no backup */
function nrpRestored(Closure $later): void
{
    Queue::fake([WriteRemoval::class]);
    DB::beginTransaction();
    test()->travel(1)->days();
    $later();
    $lines = Queue::pushed(WriteRemoval::class)->map(static fn (WriteRemoval $job): RemovalLine => $job->line);
    DB::rollBack();
    $lines->each(RemovalList::write(...));
    Storage::fake('media-work');
    Artisan::call('removals:apply');
    expect(trim(Artisan::output()))->toContain('0 failed');
}

test('after a restore of both films, what went since is gone from both, also when the newer one had taken the place', function (string $what) {
    nrpAsk();
    nrpMake();
    nrpRestored(function () use ($what): void {
        nrpPublish();
        match ($what) {
            'a person' => nrpOut('other'),
            'an account' => nrpDelete('other', 'take_out'),
            'the replay' => nrpCall('DELETE', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertNoContent(),
        };
    });
    if ($what === 'the replay') {
        expect(Replay::query()->count())->toBe(0);

        return;
    }
    $film = nrpFilm();
    expect($film?->published_at)->toBeNull()->and(nrpFilm(true)?->path)->toBeNull();
    nrpCall('GET', 'moderator', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertJsonPath('data.film', null);
})->with(['a person', 'an account', 'the replay']);

test('after a restore from before the newer film, what went since is gone from the replay', function (string $what) {
    nrpRestored(function () use ($what): void {
        nrpAsk();
        $old = nrpFilm();
        $next = nrpFilm(true);
        $next->update(['state' => KnowiiReplayState::Ready, 'disk' => $old->disk, 'path' => $old->path.'.next', 'size_bytes' => 1, 'duration_ms' => 1000]);
        $next->people()->create(['user_id' => $this->c['other']->id]);
        nrpPublish();
        match ($what) {
            'a person' => nrpOut('other'),
            'the replay' => nrpCall('DELETE', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertNoContent(),
        };
    });
    nrpCall('GET', 'moderator', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertJsonPath('data.film', null);
    expect(Replay::query()->whereNotNull('published_at')->count())->toBe(0);
})->with(['a person', 'the replay']);

// A person who is only in the newer film
// ---------------------------------------------------------------------------------------------------------------------

/** A ready newer film, and `moderator` is in it and not in the replay of now */
function nrpReady(): Replay
{
    nrpAsk();
    nrpMake();

    return nrpFilm(true) ?? throw new RuntimeException('No newer film');
}

test('a person who is only in the newer film is asked before their account goes, and it is made again without them', function () {
    nrpReady();
    $props = nrpCall('GET', 'moderator', '/user/profile')->baseResponse->getOriginalContent()->getData()['page']['props'];
    expect(array_column($props['ownReplays'], 'in_a_newer_replay'))->toBe([true]);
    expect(fn () => app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['moderator']->id), ['password' => 'password']))->toThrow(ValidationException::class, AccountDeletion::REPLAYS_NOT_ANSWERED);

    nrpDelete('moderator', 'take_out');
    expect(nrpFilm(true)?->path)->toBeNull();
    nrpMake();
    expect(nrpFilm(true))->path->not->toBeNull()->and(nrpFilm(true)?->people()->whereNull('user_id')->count())->toBe(0);
});

test('a newer film with a deleted account that stays in it is never made again without them', function () {
    nrpReady();
    nrpDelete('moderator', 'leave');
    nrpOut('other');
    expect(nrpFilm(true))->state->toBe(KnowiiReplayState::Failed)->failed_reason->toBe(KnowiiFilmProblem::TakenOut)->path->toBeNull();
});

test('a newer film with a file that is gone goes at once with a person who goes out, and the replay of now is made again', function (bool $isWithAccount) {
    nrpReady();
    // A file of somebody else, in the later session: only the newer film needs it
    $file = RecordingTrack::query()->where('recording_id', $this->later->id)->where('user_id', $this->c['owner']->id)->sole()->file;
    Storage::disk(RecordingList::DISK)->delete(RecordingList::FOLDER."/{$this->later->cuid}/{$file}");

    $isWithAccount ? nrpDelete('other', 'take_out') : nrpOut('other');

    expect(nrpFilm())->state->toBe(KnowiiReplayState::Waiting)->path->toBeNull()
        ->and(nrpFilm(true))->state->toBe(KnowiiReplayState::Failed)->failed_reason->toBe(KnowiiFilmProblem::TakenOut)->path->toBeNull();
})->with(['"Take me out"' => false, 'the account is deleted' => true]);

test('a newer film that was made before a person went out is not stored, also before anything stopped it', function () {
    nrpAsk();
    nrpMinute();
    $this->films->done((string) nrpFilm(true)?->cuid);
    nrpMinute();
    // On a server these two wait for a worker
    Queue::fake([HoldFilmsBack::class, CheckRecordingParts::class]);
    nrpOut('moderator');
    app(FinishesFilms::class)->finish();
    expect(nrpFilm(true))->state->toBe(KnowiiReplayState::Making)->path->toBeNull();
});

test('a member gets no newer film by its address, also while no replay is published', function () {
    nrpReady();
    $url = nrpCall('GET', 'host', ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->json('data.team.next.film.url');
    nrpFilm()?->update(['published_at' => null, 'published_by_id' => null]);
    nrpCall('GET', 'member', $url)->assertNotFound();
    nrpCall('GET', 'member', (string) strtok($url, '?'))->assertNotFound();
});

// At the same moment
// ---------------------------------------------------------------------------------------------------------------------

test('whatever meets "Take me out" or a deleted account at the same moment, the person is in no film after it', function (string $what, string $out, string $standsAt, bool $isOutFirst) {
    withoutTestTransaction(function () use ($what, $out, $standsAt, $isOutFirst): void {
        nrpSetUp($this);
        if ($what !== 'it is asked for') {
            nrpAsk();
        }
        if ($what === 'it is published') {
            nrpMake();
        }
        if ($what === 'it is stored') {
            nrpMinute();
            $this->films->done((string) nrpFilm(true)?->cuid);
            nrpMinute();
        }
        $act = match ($what) {
            // Refused while the files are checked again
            'it is asked for' => static fn () => rescue(static fn () => nrpAsk(), report: false),
            'it is stored' => static fn () => app(FinishesFilms::class)->finish(),
            // The publication can be refused: the film is made again then
            'it is published' => static fn () => rescue(static fn () => nrpPublish(), report: false),
        };
        $goes = static fn () => match ($out) {
            'press' => nrpOut('other'),
            'take_out' => nrpDelete('other', 'take_out'),
        };
        $isOutFirst ? NewFileWriters::together($goes, $standsAt, $act) : NewFileWriters::together($act, $standsAt, $goes);

        nrpNeverIn('other');
        expect(Replay::query()->whereNotNull('published_at')->get()->flatMap(static fn (Replay $film): array => nrpNames($film))->all())->not->toContain('other');
    });
})->with([
    ['it is asked for', 'press', '/^insert into "replays"/', false],
    ['it is asked for', 'press', '/^UPDATE recording_people/', true],
    ['it is asked for', 'take_out', '/^insert into "replays"/', false],
    ['it is asked for', 'take_out', '/^UPDATE recording_people/', true],
    ['it is stored', 'press', '/^insert into "replay_people"/', false],
    ['it is stored', 'press', '/^UPDATE recording_people/', true],
    ['it is stored', 'take_out', '/^insert into "replay_people"/', false],
    ['it is stored', 'take_out', '/^UPDATE recording_people/', true],
    ['it is published', 'press', '/^delete from "replays"/', false],
    ['it is published', 'press', '/^UPDATE recording_people/', true],
    ['it is published', 'take_out', '/^delete from "replays"/', false],
    ['it is published', 'take_out', '/^UPDATE recording_people/', true],
]);
