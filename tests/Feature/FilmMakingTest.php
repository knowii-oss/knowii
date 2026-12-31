<?php

use App\Constants;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiFilmRefusal;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Exceptions\FilmMakerUnavailableException;
use App\Jobs\HoldFilmsBack;
use App\Models\Event as EventModel;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\RoomSession;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmWork;
use App\Support\Films\MediaDisk;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingParts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * The film of a recorded session, from its end until the film maker has made it (#1939): the states, the live room that comes first, and the
 * tries. FinishFilmsTest stores the film
 */

beforeEach(function () {
    $this->recording = filmsSetUp($this, 'member', 'other');
    // The film that the event would get
    $this->film = new Replay(['event_id' => $this->event->id]);
    $this->minute = function (): ?Replay {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();

        return Replay::query()->where('event_id', $this->event->id)->first();
    };
    // Another event of the same space
    $this->another = fn (): EventModel => EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now()->addMinutes(5), 'ends_at' => now()->addMinutes(65)]);
});

/**
 * What a test looks at: the state, the reason and the tries
 */
function filmIs(?Replay $film): string
{
    return implode(' ', array_filter([$film?->state->value, $film?->failed_reason?->value, (string) $film?->tries], static fn (?string $word): bool => $word !== null && $word !== ''));
}

test('a film gets its order when the session is over, and its progress goes to the team only', function () {
    Event::fake([ReplayChanged::class]);
    $film = ($this->minute)();

    expect(filmIs($film))->toBe('making 0')->and($film->progress)->toBe(0)->and($film->published_at)->toBeNull()
        ->and($this->films->orders[$film->cuid]['recordings'][0]['folder'])->toBe($this->recording->cuid)
        ->and($film->work_order)->toBe(FilmWork::sumOf($this->film));
    $told = Event::dispatched(ReplayChanged::class)->count();
    foreach ([[400, 3, 0], [2000, 18, 1], [2100, 19, 1], [10_000, 94, 2]] as [$ms, $percent, $more]) {
        $this->films->goesOn($film->cuid, $ms);
        expect(($this->minute)()->progress)->toBe($percent)->and(Event::dispatched(ReplayChanged::class)->count())->toBe($told + $more);
    }
    $this->films->done($film->cuid);
    expect(($this->minute)()->progress)->toBe(100)
        // And then nobody asks for it any more
        ->and(($this->minute)()->progress)->toBe(100)->and(array_count_values($this->films->calls)["make {$film->cuid}"])->toBe(1);
});

test('no film is ordered before each recording of the event is over and checked', function (Closure $not) {
    $undo = $not($this);
    expect(($this->minute)())->toBeNull();
    $undo();

    expect(filmIs(($this->minute)()))->toBe('making 0');
})->with([
    'its session is open' => [static function ($test): Closure {
        $session = RoomSession::factory()->of($test->event)->create();

        return static fn () => $session->update(['ended_at' => now(), 'end_reason' => 'host']);
    }],
    'an account went, and the check is not done' => [static function ($test): Closure {
        // The volume does not say which files it has, so the check waits
        Queue::fake();
        $test->recording->update(['parts_checked_at' => null]);

        return static fn () => RecordingParts::check($test->recording);
    }],
    'another recording is over, and not checked' => [static function ($test): Closure {
        $more = recordedSession($test->event, 'member');
        Queue::fake();
        $more->update(['parts_checked_at' => null]);

        return static fn () => RecordingParts::check($more);
    }],
]);

test('an answer about another order says nothing about this film', function () {
    $film = ($this->minute)();
    $this->films->has($film->cuid, 'the order of before');

    expect(($this->minute)())->progress->toBe(0)->work_sum->toBe($film->work_sum)->tries->toBe(0)
        ->and(array_count_values($this->films->calls)["make {$film->cuid}"])->toBe(2);
});

test('a session that opens anywhere stops the film at once, and the film goes on after it', function () {
    $film = ($this->minute)();
    $other = ($this->another)();
    $this->films->calls = [];

    roomCall('POST', '/sessions', 'host', event: $other)->assertCreated();

    expect($this->films->calls)->toBe(["stop {$film->cuid}"])->and($this->films->busy())->toBe('')->and(filmIs($film->refresh()))->toBe('waiting 0')
        ->and(filmIs(($this->minute)()))->toBe('waiting 0')
        // Its pieces stay for the next time
        ->and(FilmWork::folders())->toBe([$film->cuid]);
    roomCall('POST', '/end', 'host', event: $other)->assertNoContent();
    expect(filmIs(($this->minute)()))->toBe('making 0');
});

test('after two hours a film is made beside the sessions, and never beside its own', function () {
    $other = RoomSession::factory()->of(($this->another)())->create();
    // Without the step of the rooms: no media server has this one
    FilmMaking::settle();
    $film = Replay::query()->sole();
    expect(filmIs($film))->toBe('waiting 0');
    foreach ([[119, 'waiting 0'], [1, 'making 0']] as [$minutes, $is]) {
        $this->travel($minutes)->minutes();
        FilmMaking::settle();
        expect(filmIs($film->refresh()))->toBe($is);
    }
    // Another session changes nothing now
    FilmMaking::holdBack();
    expect(filmIs($film->refresh()))->toBe('making 0');

    RoomSession::factory()->of($this->event)->create();
    FilmMaking::holdBack();
    expect(filmIs($film->refresh()))->toBe('waiting 0')->and($other->refresh()->ended_at)->toBeNull();
});

test('a session that opens while the order is on its way stops the film too, also when the answer is lost', function (bool $isLost) {
    $other = ($this->another)();
    $this->films->after['make'] = static function () use ($other, $isLost): void {
        RoomSession::factory()->of($other)->create();
        throw_if($isLost, new FilmMakerUnavailableException('no connection to FILMS_URL'));
    };
    $film = ($this->minute)();
    if ($isLost) {
        expect(filmIs($film))->toBe('waiting no_answer 0')->and($this->films->busy())->toBe($film->cuid);
        $film = ($this->minute)();
    }

    expect($film->state)->toBe(KnowiiReplayState::Waiting)->and($film->tries)->toBe(0)->and($this->films->busy())->toBe('');
})->with(['the answer comes' => false, 'the answer is lost' => true]);

test('a film that fails has three tries, and then the team reads it', function (string $how) {
    $fail = fn (Replay $film) => $how === 'broken' ? $this->films->fails($film->cuid, KnowiiFilmProblem::Broken) : $this->films->restart();
    $film = ($this->minute)();
    $fail($film);
    // The second try is in the same minute, the third one ten minutes later
    expect(filmIs(($this->minute)()))->toBe('making 1');
    $fail($film);
    expect(filmIs(($this->minute)()))->toBe('waiting broken 2');
    $this->travel(8)->minutes();
    expect(filmIs(($this->minute)()))->toBe('waiting broken 2')->and(filmIs(($this->minute)()))->toBe('making 2');
    $fail($film);
    expect(filmIs(($this->minute)()))->toBe('failed broken 3')->and(filmIs(($this->minute)()))->toBe('failed broken 3')->and(FilmWork::folders())->toBe([]);
})->with(['it is broken' => 'broken', 'the film maker died' => 'died']);

test('what is no fault of the film counts no try', function (Closure $begin, string $reason, Closure $end) {
    $begin($this);
    foreach (range(1, 4) as $minute) {
        expect(filmIs(($this->minute)()))->toBe("waiting {$reason} 0");
    }
    $end($this);

    expect(filmIs(($this->minute)()))->toBe('making 0');
})->with([
    'the film maker is away' => [static fn ($test) => $test->films->isAway = true, 'no_answer', static fn ($test) => $test->films->isAway = false],
    'the server is full' => [static fn () => serverHas(15), 'no_space', static fn () => serverHas(90)],
    'the disk of the film maker is full' => [static fn ($test) => $test->films->refusal = KnowiiFilmRefusal::Space, 'no_space', static fn ($test) => $test->films->refusal = null],
]);

test('a full disk in the middle counts no try, and a film of nobody has none', function () {
    $film = ($this->minute)();
    $this->films->isAway = true;
    expect(filmIs(($this->minute)()))->toBe('waiting no_answer 0');
    $this->films->isAway = false;
    expect(filmIs(($this->minute)()))->toBe('making 0');
    $this->films->fails($film->cuid, KnowiiFilmProblem::NoSpace);
    $this->films->refusal = KnowiiFilmRefusal::Space;
    expect(filmIs(($this->minute)()))->toBe('waiting no_space 0');
    $this->films->refusal = null;
    ($this->minute)();
    $this->films->fails($film->cuid, KnowiiFilmProblem::Empty);

    expect(filmIs(($this->minute)()))->toBe('failed empty 0')->and(filmIs(($this->minute)()))->toBe('failed empty 0');
});

test('a file that is not there is looked for again', function () {
    $this->films->refusal = KnowiiFilmRefusal::File;
    $film = ($this->minute)();
    expect(filmIs($film))->toBe('waiting broken 1')->and($this->recording->refresh()->parts_checked_at)->toBeNull();
    $this->films->refusal = null;

    expect(filmIs(($this->minute)()))->toBe('making 1')->and($this->recording->refresh()->parts_checked_at)->not->toBeNull();
});

test('one film is made at a time, the oldest first, and one that failed comes after the others', function () {
    $film = ($this->minute)();
    $second = ($this->another)();
    recordedSession($second, 'member');
    $this->films->fails($film->cuid, KnowiiFilmProblem::Broken);
    ($this->minute)();
    $next = Replay::query()->where('event_id', $second->id)->sole();

    expect(filmIs($next))->toBe('making 0')->and(filmIs($film->refresh()))->toBe('waiting broken 1')->and($this->films->busy())->toBe($next->cuid);
    // The film maker works on something that no row names
    Replay::query()->whereKey($next->id)->update(['state' => 'waiting', 'work_sum' => null, 'progress' => null, 'tries' => 2]);
    expect(filmIs(($this->minute)()))->toBe('making 1')->and($this->films->busy())->toBe($film->cuid);
});

test('a recording wins over "there is no replay" of before, and never over a link or a film', function (Closure $replay, bool $isMade) {
    $replay = $replay(Replay::factory()->of($this->event));
    $before = $replay->fresh()->toArray();
    $film = ($this->minute)();

    expect($film->id)->toBe($replay->id)->and($film->state === KnowiiReplayState::Making)->toBe($isMade);
    if (! $isMade) {
        expect($film->toArray())->toBe($before)->and($this->films->calls)->toBe([]);
    }
})->with([
    'nothing, said before the recording' => [static fn ($replay) => $replay->none()->create(['updated_at' => now()->subHour()]), true],
    'nothing, said after it' => [static fn ($replay) => $replay->none()->create(['updated_at' => now()->addSecond()]), false],
    'a link' => [static fn ($replay) => $replay->create(['updated_at' => now()->subHour()]), false],
    'a film of before' => [static fn ($replay) => $replay->film()->create(['updated_at' => now()->subHour()]), false],
    'a film that failed before it' => [static fn ($replay) => $replay->film()->create(['state' => 'failed', 'disk' => null, 'path' => null, 'published_at' => null, 'updated_at' => now()->subHour()]), true],
]);

test('a person who deletes their account is in no film that is made after it', function (bool $isMaking) {
    $film = ($this->minute)();
    if (! $isMaking) {
        // It waits for a session, with its pieces
        $session = RoomSession::factory()->of(($this->another)())->create();
        FilmMaking::holdBack();
        expect(filmIs($film->refresh()))->toBe('waiting 0');
    }
    expect(array_column($this->films->orders[$film->cuid]['people'], 'key'))->toContain($this->c['other']->cuid)->and(FilmWork::folders())->toBe([$film->cuid]);

    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password']);

    // At once: the film maker works on nothing, and no piece shows them
    expect($this->films->busy())->toBe('')->and(FilmWork::folders())->toBe([])->and(filmIs($film->refresh()))->toBe('waiting 0');
    if (! $isMaking) {
        $session->update(['ended_at' => now(), 'end_reason' => 'host']);
    }
    expect(filmIs(($this->minute)()))->toBe('making 0')->and(array_column($this->films->orders[$film->cuid]['people'], 'key'))->toBe([$this->c['member']->cuid]);
})->with(['while it is made' => true, 'while it waits' => false]);

test('an account that goes while the order is made is found before the film is stored', function (string $after, string $is) {
    $isGone = false;
    // Between the sum and the order, and after the order has read the files
    DB::listen(function ($query) use ($after, &$isGone): void {
        if (! $isGone && str_contains($query->sql, $after)) {
            $isGone = true;
            Queue::fake();
            app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password']);
        }
    });
    $film = ($this->minute)();

    expect($isGone)->toBeTrue()->and(filmIs($film))->toBe($is)->and($is === 'waiting 0' || ! FilmWork::isOfNow($film))->toBeTrue();
    Queue::swap(Queue::getFacadeRoot()->queue);
    RecordingParts::check($this->recording->refresh());
    ($this->minute)();
    expect(filmIs(($this->minute)()))->toBe('making 0')->and(array_column($this->films->orders[$film->cuid]['people'], 'key'))->toBe([$this->c['member']->cuid]);
})->with([
    'before the order reads the files' => ['string_agg(recording_tracks.id::text', 'waiting 0'],
    'after it' => ['SELECT users.cuid, first_list, last_list', 'making 0'],
]);

test('each check of the files is another film, also twice in one second', function () {
    $sum = FilmWork::sumOf($this->film);
    expect(FilmWork::sumOf($this->film))->toBe($sum);
    RecordingParts::check($this->recording);

    expect(FilmWork::sumOf($this->film))->not->toBe($sum);
});

test('nothing of a person stays in a folder whose order got no answer', function () {
    $this->films->after['make'] = static fn () => throw new FilmMakerUnavailableException('no connection to FILMS_URL');
    $film = ($this->minute)();
    expect(filmIs($film))->toBe('waiting no_answer 0')->and(FilmWork::folders())->toBe([$film->cuid]);
    // Another session keeps the film back
    RoomSession::factory()->of(($this->another)())->create();
    app(DeletesAccounts::class)->delete($this->c['other']->fresh(), ['password' => 'password']);
    FilmMaking::holdBack();

    expect(FilmWork::folders())->toBe([])->and(filmIs($film->refresh()))->toBe('waiting 0');
    // A folder that did not go, or that the film maker wrote again
    Storage::disk(FilmWork::DISK)->put($film->cuid.'/xpiece', 'a piece');
    FilmMaking::holdBack();
    expect(FilmWork::folders())->toBe([]);
});

test('a replay that goes while the order is on its way stops the film maker', function () {
    $this->films->after['make'] = static fn () => Replay::query()->delete();
    expect(($this->minute)())->toBeNull()->and($this->films->busy())->toBe('')->and(array_last($this->films->calls))->toStartWith('stop ');
});

test('a film maker without an answer is asked once, whatever has to go', function () {
    foreach (range(1, 5) as $number) {
        Storage::disk(FilmWork::DISK)->put("film000000000{$number}/film.mp4", 'x');
    }
    $this->films->isAway = true;
    FilmMaking::holdBack();

    expect($this->films->calls)->toHaveCount(1)->and(FilmWork::folders())->toBe([]);
});

test('each film that waits says why, and a film maker that refuses slowly does not keep the sessions waiting', function (int $seconds, int $asked) {
    foreach (range(1, 9) as $number) {
        recordedSession(($this->another)(), 'member');
    }
    $this->films->refusal = KnowiiFilmRefusal::Space;
    $this->films->after = [];
    $calls = $this->films;
    // Each refusal takes so long
    DB::listen(function ($query) use ($seconds, &$last, $calls): void {
        if (count($calls->calls) !== $last) {
            $last = count($calls->calls);
            $this->travel($seconds)->seconds();
        }
    });
    FilmMaking::settle();

    expect(count(array_filter($this->films->calls, static fn (string $call): bool => str_starts_with($call, 'make '))))->toBe($asked)
        ->and(Replay::query()->where('state', 'waiting')->where('failed_reason', 'no_space')->count())->toBe($asked)->and(Replay::query()->count())->toBe(10);
})->with(['at once' => [0, 10], 'after five seconds each' => [5, 5]]);

test('without the settings nothing of a film stays on the server', function () {
    config()->set('filesystems.disks.media-films.root', Storage::disk(FilmWork::DISK)->path(''));
    $film = ($this->minute)();
    expect(FilmWork::folders())->toBe([$film->cuid]);
    $urls = [config('films.url'), config('recorder.url')];
    config()->set(['films.url' => null, 'recorder.url' => null]);
    expect(filmIs(($this->minute)()))->toBe('waiting 0')->and(FilmWork::folders())->toBe([])->and($film->refresh()->work_order)->toBeNull();

    config()->set(['films.url' => $urls[0], 'recorder.url' => $urls[1]]);
    expect(filmIs(($this->minute)()))->toBe('making 0');
});

test('a film is ordered only with room for two times its size, at its place and where it is made', function (int $films, int $work, string $is) {
    // The film of ten seconds
    $bytes = intdiv(10_000 * 950_000_000, 3_600_000);
    test()->partialMock(MediaDisk::class, static fn ($disk) => $disk->shouldReceive('freeBytes')->andReturnUsing(static fn (string $name = MediaDisk::DISK): int => MediaDisk::MIN_FREE_BYTES + ($name === FilmWork::DISK ? $work : $films) * $bytes + 1));

    expect(filmIs(($this->minute)()))->toBe($is);
})->with([
    'room for two' => [2, 2, 'making 0'],
    'its place has room for one' => [1, 2, 'waiting no_space 0'],
    'the film maker has room for one' => [2, 1, 'waiting no_space 0'],
]);

test('the job that holds the films back does not wait behind a long one', function () {
    Queue::fake();
    FilmMaking::holdBackNow();

    Queue::assertPushedOn(Constants::QUEUE_BROADCASTS, HoldFilmsBack::class);
});

test('a replay that is removed takes the files and the film with it, and no film comes back', function () {
    $film = ($this->minute)();
    roomsReplayRemoved();

    expect($this->films->busy())->toBe('')->and(FilmWork::folders())->toBe([])->and(Storage::disk(RecordingList::DISK)->directories('recordings'))->toBe([])
        ->and($this->recording->refresh())->parts_deleted_at->not->toBeNull()->size_bytes->toBe(0)->tracks()->count()->toBe(0);
    foreach ([1, 2] as $minute) {
        expect(($this->minute)())->toBeNull();
    }
    expect($this->films->calls)->not->toContain("make {$film->cuid} again")->and(Replay::query()->count())->toBe(0);
});

test('files that were read before the replay was removed do not come back', function () {
    // The check has its files, and waits for the removal
    $this->recording->tracks()->delete();
    Recording::query()->whereKey($this->recording->id)->update(['size_bytes' => 0, 'parts_deleted_at' => now()]);
    RecordingParts::check($this->recording);

    expect($this->recording->refresh())->parts_deleted_at->not->toBeNull()->size_bytes->toBe(0)->tracks()->count()->toBe(0);
});

/**
 * The host removes the replay, as the page does
 */
function roomsReplayRemoved(): void
{
    app(RemovesReplays::class)->remove(test()->c['host'], test()->event->fresh());
}

test('a link that is removed leaves the recording', function () {
    Replay::factory()->of($this->event)->create();
    roomsReplayRemoved();

    expect(filmIs(($this->minute)()))->toBe('making 0');
});

test('the film goes with its event', function () {
    ($this->minute)();
    app(DeletesEvents::class)->delete($this->c['host'], $this->event->fresh());

    expect($this->films->busy())->toBe('')->and(FilmWork::folders())->toBe([]);
});

test('a folder that no film needs goes, also when the film maker is away', function () {
    Storage::disk(FilmWork::DISK)->put('film0000000001/film.mp4', 'x');
    Storage::disk(FilmWork::DISK)->put('lost+found/x', 'x');
    $this->films->isAway = true;
    FilmMaking::holdBack();

    expect(Storage::disk(FilmWork::DISK)->directories())->toBe(['lost+found']);
});

test('without its files a film never comes', function () {
    $this->films->isAway = true;
    ($this->minute)();
    $this->travel(30)->days();

    expect(filmIs(($this->minute)()))->toBe('failed expired 0')->and(filmIs(($this->minute)()))->toBe('failed expired 0');
});

test('an instance without the settings, or with the recordings off, makes no film', function (array $config) {
    config()->set($config);
    expect(($this->minute)())->toBeNull()->and($this->films->calls)->toBe([]);

    config()->set(['recorder.url' => 'http://recorder:8090', 'films.url' => 'http://films:8091', 'features.off' => []]);
    $film = ($this->minute)();
    config()->set($config);
    ($this->minute)();
    // A film that is made stops with the feature. Without the settings nobody can be asked
    expect($this->films->busy())->toBe($config === ['features.off' => ['recordings']] ? '' : $film->cuid);
})->with(['no film maker' => [['films.url' => null, 'recorder.url' => null]], 'the recordings are off' => [['features.off' => ['recordings']]]]);
