<?php

use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Models\Event as EventModel;
use App\Models\LooseFile;
use App\Models\Recording;
use App\Models\Replay;
use App\Support\AdvisoryLocks;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmWork;
use App\Support\StorageUse;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeFilmMaker;
use Tests\OtherDisk;

/*
 * A film that is done becomes the replay of its event (#1939): the check, the copy, and the last look at who is in it
 */

beforeEach(function () {
    Storage::fake('replays');
    $this->minute = function (): void {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
    };
    /** The film maker made the film of the event, and nobody stored it yet */
    $this->made = function (int $missingMs = 0): Replay {
        ($this->minute)();
        $film = Replay::query()->where('event_id', $this->event->id)->sole();
        $this->films->done($film->cuid, $missingMs);
        ($this->minute)();

        return $film->refresh();
    };
    $this->setUpFilm = fn () => $this->recording = filmsSetUp($this, 'member', 'other');
});

afterEach(fn () => OtherDisk::clean());

/**
 * The next film is copied, and this happens before its row
 */
function whileTheFilmIsCopied(Closure $then): void
{
    $isOver = false;
    DB::beforeExecuting(static function (string $query) use ($then, &$isOver): void {
        if (! $isOver && Storage::disk('replays')->allFiles() !== [] && str_contains($query, 'for no key update')) {
            $isOver = true;
            $then();
        }
    });
}

test('a film that is done is the replay of its event, for the team only, and its folder goes', function () {
    ($this->setUpFilm)();
    $second = recordedSession($this->event, 'member');
    $film = ($this->made)();
    $used = StorageUse::of($this->c['community']);
    Event::fake([ReplayChanged::class]);
    $this->artisan('films:finish')->assertSuccessful();

    $film->refresh();
    [$file] = Storage::disk('replays')->allFiles();
    expect($film)->state->toBe(KnowiiReplayState::Ready)->disk->toBe('replays')->path->toBe($file)->duration_ms->toBe(20_000)->missing_ms->toBe(0)->published_at->toBeNull()
        ->progress->toBeNull()->work_sum->toBeNull()->work_order->toBeNull()->work_path->toBeNull()->waiting_since->toBeNull()
        ->and($file)->toStartWith("films/{$this->c['community']->cuid}/")
        ->and(Storage::disk('replays')->get($file))->toBe(FakeFilmMaker::mp4(20_000))
        ->and(StorageUse::of($this->c['community']) - $used)->toBe($film->size_bytes)->toBe(strlen(FakeFilmMaker::mp4(20_000)))
        ->and($film->recordings)->toEqual([$this->recording->cuid => 0, $second->cuid => 11_000])
        ->and($film->people()->orderBy('user_id')->pluck('user_id')->all())->toBe([$this->c['member']->id, $this->c['other']->id])
        ->and(FilmWork::folders())->toBe([])->and(LooseFile::query()->count())->toBe(0);
    Event::assertDispatchedTimes(ReplayChanged::class, 1);

    // And no minute after it makes it again, also with a new recording: the members would lose it
    recordedSession($this->event, 'other');
    ($this->minute)();
    expect(app(FinishesFilms::class)->finish())->toBe(0)->and($film->refresh()->state)->toBe(KnowiiReplayState::Ready);
});

test('a film where much is missing is made once more, later, and then it is stored', function (int $missingMs, bool $isAgain) {
    ($this->setUpFilm)();
    $film = ($this->made)($missingMs);
    app(FinishesFilms::class)->finish();
    expect($film->refresh()->state)->toBe($isAgain ? KnowiiReplayState::Waiting : KnowiiReplayState::Ready)->and($film->missing_ms)->toBe($missingMs)->and($film->tries)->toBe(0)
        ->and(FilmWork::folders())->toBe([]);
    if (! $isAgain) {
        return;
    }
    $this->travel(8)->minutes();
    ($this->minute)();
    expect($film->refresh()->state)->toBe(KnowiiReplayState::Waiting);
    ($this->minute)();
    $this->films->done($film->cuid, $missingMs + 1);
    ($this->minute)();
    app(FinishesFilms::class)->finish();

    expect($film->refresh()->state)->toBe(KnowiiReplayState::Ready)->and($film->missing_ms)->toBe($missingMs + 1);
})->with(['two percent' => [200, false], 'more than two percent' => [201, true]]);

test('a file that is not the film counts as a try', function (Closure $break) {
    ($this->setUpFilm)();
    $film = ($this->made)();
    $break("{$film->cuid}/film.mp4");
    app(FinishesFilms::class)->finish();

    expect($film->refresh())->state->toBe(KnowiiReplayState::Waiting)->tries->toBe(1)->and(Storage::disk('replays')->allFiles())->toBe([])->and(FilmWork::folders())->toBe([]);
})->with([
    'it is gone' => [static fn (string $file) => Storage::disk(FilmWork::DISK)->delete($file)],
    'it has another size' => [static fn (string $file) => Storage::disk(FilmWork::DISK)->append($file, 'x')],
    'it has no picture' => [static fn (string $file) => Storage::disk(FilmWork::DISK)->put($file, FakeFilmMaker::mp4(10_000, 'none'))],
    'it has another length' => [static fn (string $file) => Storage::disk(FilmWork::DISK)->put($file, FakeFilmMaker::mp4(12_001))],
    'it is a link' => [static function (string $file): void {
        $path = Storage::disk(FilmWork::DISK)->path($file);
        rename($path, $path.'.there');
        symlink($path.'.there', $path);
    }],
]);

test('a film waits where it is while its place is away or full, and counts no try', function (Closure $begin, string $reason, Closure $end) {
    ($this->setUpFilm)();
    $film = ($this->made)();
    $begin($this);
    foreach ([1, 2, 3, 4] as $minute) {
        ($this->minute)();
        expect(app(FinishesFilms::class)->finish())->toBe(0)->and($film->refresh())->state->toBe(KnowiiReplayState::Making)->progress->toBe(100)->tries->toBe(0)->failed_reason->value->toBe($reason);
    }
    $end();

    expect(app(FinishesFilms::class)->finish())->toBe(1)->and($film->refresh())->state->toBe(KnowiiReplayState::Ready)->failed_reason->toBeNull()->disk->toBe($reason === 'no_place' ? 'disk2' : 'replays')
        ->and(array_count_values($this->films->calls)["make {$film->cuid}"])->toBe(1);
})->with([
    'the place is away' => [static function (): void {
        OtherDisk::open();
        test()->c['community']->forceFill([KnowiiFileKind::Films->column() => 'disk2'])->save();
        OtherDisk::goAway();
    }, 'no_place', static fn () => OtherDisk::comeBack()],
    'the server is full' => [static fn () => serverHas(15), 'no_space', static fn () => serverHas(90)],
]);

test('a film that changed while it was copied is not stored, and its copy goes', function (Closure $change, ?string $state) {
    ($this->setUpFilm)();
    $film = ($this->made)();
    whileTheFilmIsCopied(fn () => $change($this));

    expect(app(FinishesFilms::class)->finish())->toBe(0)->and(Storage::disk('replays')->allFiles())->toBe([])->and(LooseFile::query()->where('state', LooseFile::NEW)->count())->toBe(0);
    ($this->minute)();
    expect(Replay::query()->find($film->id)?->state->value)->toBe($state);
    if ($state === null) {
        expect(FilmWork::folders())->toBe([])->and($this->films->busy())->toBe('');
    }
})->with([
    'an account went' => [static fn ($test) => app(DeletesAccounts::class)->delete($test->c['other']->fresh(), ['password' => 'password']), 'making'],
    'a no counts now' => [static fn ($test) => $test->recording->update(['unconfirmed_at' => now()]), 'making'],
    'the event has a new recording' => [static fn ($test) => recordedSession($test->event, 'member'), 'making'],
    'the film began again' => [static function ($test): void {
        $film = Replay::query()->sole();
        $values = $film->only(['work_order', 'work_sum', 'progress']);
        FilmMaking::change($film, ['state' => KnowiiReplayState::Waiting]);
        FilmMaking::change($film, ['state' => KnowiiReplayState::Making, ...$values]);
    }, 'making'],
    'the replay was removed' => [static fn ($test) => app(RemovesReplays::class)->remove($test->c['host'], $test->event->fresh()), null],
    'the event was deleted' => [static fn ($test) => app(DeletesEvents::class)->delete($test->c['host'], $test->event->fresh()), null],
]);

test('the film of another order is not stored, and that is no try', function () {
    ($this->setUpFilm)();
    $film = ($this->made)();
    $this->films->has($film->cuid, 'the order of before');

    expect(app(FinishesFilms::class)->finish())->toBe(0)->and(Storage::disk('replays')->allFiles())->toBe([])
        ->and($film->refresh())->state->toBe(KnowiiReplayState::Waiting)->tries->toBe(0);
});

test('one run stores the films at a time', function () {
    ($this->setUpFilm)();
    ($this->made)();
    config(['database.connections.second_run' => config('database.connections.'.config('database.default'))]);
    DB::connection('second_run')->select('select pg_advisory_lock(?, 0)', [AdvisoryLocks::FINISH_FILMS]);
    expect(app(FinishesFilms::class)->finish())->toBeNull();
    // Given back before the connection closes: PostgreSQL sees the end of a connection a moment later, and keeps the lock until then
    DB::connection('second_run')->select('select pg_advisory_unlock(?, 0)', [AdvisoryLocks::FINISH_FILMS]);
    DB::purge('second_run');

    expect(app(FinishesFilms::class)->finish())->toBe(1);
});

/**
 * Two real connections that change the same film. The jobs of the change come later, as on a server with a queue
 */
function filmsAtTheSameMoment(Closure $first, Closure $second, string $waitsAt): void
{
    // A film that waits for a lock says it here, and not in the log
    Exceptions::fake()->throwOnReport();
    config()->set('queue.default', 'later');
    config()->set('queue.connections.later', ['driver' => 'null']);
    changesAtTheSameMoment($first, $second, $waitsAt);
    config()->set('queue.default', 'sync');
    // Each of these jobs is there once, and nobody takes the one that waits
    Cache::flushLocks();
}

/*
 * The last minute (cases 34 and 36): two connections, and each of them first
 */
test('an account that goes while its film is stored waits for it, or the film is not stored', function (bool $isAccountFirst) {
    withoutTestTransaction(function () use ($isAccountFirst): void {
        ($this->setUpFilm)();
        $film = ($this->made)();
        $delete = fn () => app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password', 'replays' => 'leave']);
        $store = static fn () => app(FinishesFilms::class)->finish();
        if ($isAccountFirst) {
            filmsAtTheSameMoment($delete, $store, '/"users".* for key share/');
            expect(Storage::disk('replays')->allFiles())->toBe([])->and($film->refresh()->state)->toBe(KnowiiReplayState::Making);
            // The files are checked, and the next film is without them
            ($this->minute)();
            ($this->minute)();
            expect(array_column($this->films->orders[$film->cuid]['people'], 'key'))->toBe([$this->c['member']->cuid]);

            return;
        }
        // The film was there first, and it stays: the terms say how somebody asks for its removal
        filmsAtTheSameMoment($store, $delete, '/"users".* for update/');
        ($this->minute)();
        expect($film->refresh()->state)->toBe(KnowiiReplayState::Ready)->and(Storage::disk('replays')->allFiles())->toHaveCount(1)
            ->and(Recording::query()->sole()->tracks()->pluck('user_id')->all())->toBe([$this->c['member']->id]);
    });
})->with(['the account first' => true, 'the film first' => false]);

test('a replay that is removed while its film is stored takes the film with it', function (bool $isRemovalFirst) {
    withoutTestTransaction(function () use ($isRemovalFirst): void {
        ($this->setUpFilm)();
        ($this->made)();
        $remove = fn () => app(RemovesReplays::class)->remove($this->c['host'], EventModel::query()->findOrFail($this->event->id));
        $store = static fn () => app(FinishesFilms::class)->finish();
        $isRemovalFirst ? filmsAtTheSameMoment($remove, $store, '/^update "replays"/') : filmsAtTheSameMoment($store, $remove, '/for (no key )?update/');
        ($this->minute)();

        expect(Replay::query()->count())->toBe(0)->and(FilmWork::folders())->toBe([])->and(Recording::query()->sole()->parts_deleted_at)->not->toBeNull();
        // The file of a film that was stored goes with the line that the removal wrote
        $this->travel(2)->hours();
        $this->artisan('storage:settle')->assertSuccessful();
        expect(Storage::disk('replays')->allFiles())->toBe([]);
    });
})->with(['the removal first' => true, 'the film first' => false]);

test('the last transaction takes the rows in the order of every other one: the accounts, then community, event, replay, recordings', function () {
    ($this->setUpFilm)();
    ($this->made)();
    $locks = [];
    DB::listen(static function ($query) use (&$locks): void {
        if (preg_match('/^select .* from "(\w+)" .* for (?:no key update|update|key share)$/', $query->sql, $table) === 1 && Storage::disk('replays')->allFiles() !== []) {
            $locks[] = $table[1];
        }
    });

    expect(app(FinishesFilms::class)->finish())->toBe(1)->and(array_values(array_unique($locks)))->toBe(['users', 'communities', 'events', 'replays', 'recordings', 'notifications']);
});

test('a new film takes the place of the file before it', function () {
    ($this->setUpFilm)();
    $film = ($this->made)();
    $before = "films/{$this->c['community']->cuid}/before.mp4";
    Storage::disk('replays')->put($before, 'A film');
    $film->update(['disk' => 'replays', 'path' => $before]);

    expect(app(FinishesFilms::class)->finish())->toBe(1)->and(Storage::disk('replays')->allFiles())->toBe([$film->refresh()->path])->and($film->path)->not->toBe($before);
});

test('the scheduler looks for a film each minute, and only on an instance that has a film maker', function () {
    $event = collect(app(Schedule::class)->events())->sole(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'films:finish'));
    expect($event->expression)->toBe('* * * * *')->and($event->runInBackground)->toBeTrue();

    foreach (['http://films:8091' => true, '' => false] as $url => $runs) {
        config()->set('films.url', $url === '' ? null : $url);
        expect($event->filtersPass(app()))->toBe($runs);
    }
});
