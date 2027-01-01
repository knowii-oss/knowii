<?php

use App\ApiRoutes;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Events\Notifications\NotificationsChanged;
use App\Jobs\TellAboutFilms;
use App\Models\Notification;
use App\Models\NotificationSpaceLevel;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmMessages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * The message about the film of a recorded session (#1940): for the host and for who recorded it, once, as long as there is something to
 * decide. No email.
 */

beforeEach(function () {
    Storage::fake('replays');
    $this->recording = filmsSetUp($this, 'member', 'other');
    $this->recording->update(['started_by_id' => $this->c['host']->id]);
    $this->minute = function (): ?Replay {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
        app(FinishesFilms::class)->finish();

        return Replay::query()->where('event_id', $this->event->id)->first();
    };
    /** The film is stored */
    $this->ready = function (): Replay {
        $film = ($this->minute)();
        $this->films->done($film->cuid);

        return ($this->minute)();
    };
    /** Three tries, and no film */
    $this->fails = function (): Replay {
        foreach (range(1, FilmMaking::TRIES) as $_) {
            $film = ($this->minute)();
            $this->films->fails($film->cuid, KnowiiFilmProblem::Broken);
            $film = ($this->minute)();
            $this->travel(10)->minutes();
        }

        return $film;
    };
});

/**
 * Who has a line about the film, by the names of `$this->c`
 *
 * @return list<string>
 */
function filmTold(): array
{
    $ids = Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->pluck('user_id')->all();

    return array_values(array_filter(['owner', 'admin', 'host', 'member', 'other'], static fn (string $name): bool => in_array(test()->c[$name]?->id, $ids, true)));
}

/**
 * The lines of this person, as the bell reads them
 *
 * @return list<array<string, mixed>>
 */
function filmLines(string $reader): array
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id));

    return test()->getJson('/api/v1/notifications')->assertOk()->json('data.items') ?? test()->getJson('/api/v1/notifications')->json('data');
}

test('the host reads that the film is ready, once, and nobody else', function () {
    Mail::fake();
    Event::fake([NotificationsChanged::class]);
    $film = ($this->ready)();

    expect(filmTold())->toBe(['host']);
    [$line] = filmLines('host');
    expect($line)->toMatchArray(['kind' => 'event_recording', 'level' => 1, 'reason' => 'runs_event', 'message' => "The film of \u{2068}{$this->event->title}\u{2069} is ready", 'actor' => null, 'items_count' => 1, 'others_count' => 0])
        ->and($line['target']['event_slug'])->toBe($this->event->slug)->and($line['space']['cuid'])->toBe($this->space->cuid);
    Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->c['host']->cuid && $event->notificationCuid === $line['cuid']);
    Event::assertDispatchedTimes(NotificationsChanged::class, 1);

    // A second run of the job, and the next minutes
    Notification::query()->update(['read_at' => now()]);
    TellAboutFilms::dispatch($film->id);
    ($this->minute)();
    expect(Notification::query()->sole()->read_at)->not->toBeNull();
    Event::assertDispatchedTimes(NotificationsChanged::class, 1);
    Mail::assertNothingOutgoing();
});

test('the host reads that there is no film, after the last try only', function () {
    ($this->fails)();

    expect(array_column(filmLines('host'), 'message'))->toBe(["There is no film of \u{2068}{$this->event->title}\u{2069}"])->and(filmTold())->toBe(['host']);
    // The files go later: that is no news, also for a host who has no line any more
    Notification::query()->delete();
    $this->travel(30)->days();
    expect(($this->minute)()->failed_reason)->toBe(KnowiiFilmProblem::Expired)->and(filmTold())->toBe([]);
});

test('the people who run the event now are told', function (Closure $change, array $told) {
    $film = ($this->minute)();
    $change($this);
    $this->films->done($film->cuid);
    ($this->minute)();
    // An account that went changes the files, so the film is made again
    if (Replay::query()->sole()->state !== KnowiiReplayState::Ready) {
        $this->films->done($film->cuid);
        ($this->minute)();
    }

    expect(Replay::query()->sole()->state)->toBe(KnowiiReplayState::Ready)->and(filmTold())->toBe($told);
})->with([
    'an admin recorded it' => [static fn ($test) => $test->recording->update(['started_by_id' => $test->c['admin']->id]), ['admin', 'host']],
    'a former admin recorded it' => [static function ($test): void {
        $test->recording->update(['started_by_id' => $test->c['admin']->id]);
        $test->c['community']->users()->updateExistingPivot($test->c['admin']->id, ['role' => 'member']);
    }, ['host']],
    'the host left' => [static fn ($test) => $test->c['community']->users()->detach($test->c['host']), ['owner', 'admin']],
    'the account of the host is gone' => [static fn ($test) => app(DeletesAccounts::class)->delete($test->c['host']->fresh()), ['owner', 'admin']],
    'the event has another host' => [static fn ($test) => $test->event->update(['host_id' => $test->c['other']->id]), ['other']],
    'the host muted the space' => [static fn ($test) => NotificationSpaceLevel::query()->create(['user_id' => $test->c['host']->id, 'space_id' => $test->space->id, 'level' => 'none']), []],
]);

test('the line goes with the decision', function (string $end, Closure $decide) {
    ($this->{$end})();
    expect(filmTold())->toBe(['host']);
    Event::fake([NotificationsChanged::class]);
    $decide($this->c['admin']->fresh(), $this->event->fresh());

    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->count())->toBe(0);
    Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->c['host']->cuid);
})->with([
    'published' => ['ready', static function ($admin, $event): void {
        test()->travelTo($event->ends_at->addMinute());
        app(SavesReplays::class)->save($admin, $event, ['published' => true]);
    }],
    'removed' => ['ready', static fn ($admin, $event) => app(RemovesReplays::class)->remove($admin, $event)],
    'tried again' => ['fails', static fn ($admin, $event) => app(SavesReplays::class)->save($admin, $event, ['state' => 'waiting'])],
]);

test('each round of tries has its own message, and a second session after a failure too', function () {
    ($this->fails)();
    app(SavesReplays::class)->save($this->c['host']->fresh(), $this->event->fresh(), ['state' => 'waiting']);
    expect(filmTold())->toBe([]);
    ($this->fails)();
    expect(array_column(filmLines('host'), 'message'))->toBe(["There is no film of \u{2068}{$this->event->title}\u{2069}"]);

    recordedSession($this->event, 'member');
    ($this->minute)();
    expect(filmTold())->toBe([]);
    ($this->ready)();
    expect(array_column(filmLines('host'), 'message'))->toBe(["The film of \u{2068}{$this->event->title}\u{2069} is ready"]);
});

test('a job that comes too late tells nobody', function (Closure $meanwhile) {
    Queue::fake([TellAboutFilms::class]);
    $film = ($this->ready)();
    Queue::assertPushed(TellAboutFilms::class, 1);
    // In the transaction that stores the film
    Queue::assertPushed(TellAboutFilms::class, static fn (TellAboutFilms $job): bool => $job->afterCommit === false);
    $meanwhile($film);
    FilmMessages::tell($film->id);

    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventRecording)->count())->toBe(0);
})->with([
    'it is published' => [static fn (Replay $film) => $film->update(['published_at' => now()])],
    'it is removed' => [static fn (Replay $film) => $film->delete()],
    'it is made again' => [static fn (Replay $film) => $film->update(['state' => 'waiting'])],
    'the event is gone' => [static fn (Replay $film) => $film->event->delete()],
]);

test('no film without its message: the job is queued with the row, or not at all', function () {
    config()->set('queue.default', 'database');
    $film = ($this->minute)();
    $count = static fn (): int => DB::table('jobs')->where('payload', 'like', '%TellAboutFilms%')->count();
    $inside = null;
    try {
        DB::transaction(static function () use ($film, $count, &$inside): void {
            FilmMaking::change($film, ['state' => KnowiiReplayState::Failed, 'failed_reason' => KnowiiFilmProblem::Empty]);
            $inside = $count();
            throw new RuntimeException('the server stops');
        });
    } catch (RuntimeException) {
    }

    expect($inside)->toBe(1)->and($count())->toBe(0)->and(Replay::query()->sole()->state)->toBe(KnowiiReplayState::Making);
});

test('a person who does not run the event any more loses the line at the next read', function (Closure $change) {
    ($this->ready)();
    $change($this);

    expect(filmLines('host'))->toBe([])->and(filmTold())->toBe([]);
})->with([
    'another host' => [static fn ($test) => $test->event->update(['host_id' => $test->c['other']->id])],
    'taken off the members' => [static fn ($test) => $test->c['community']->users()->detach($test->c['host'])],
]);

test('five lines about films ask for the same number of queries as one', function () {
    $film = ($this->ready)();
    $count = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        filmLines('host');

        return count(DB::getQueryLog());
    };
    $count();
    $one = $count();
    foreach (range(1, 4) as $number) {
        $event = $this->event->replicate(['cuid', 'slug'])->fill(['title' => "Walk {$number}", 'slug' => "walk-{$number}"]);
        $event->save();
        $other = Replay::factory()->of($event)->film()->unpublished()->create();
        FilmMessages::tell($other->id);
    }

    expect(filmLines('host'))->toHaveCount(5)->and($count())->toBe($one);
});

test('"Catch up" says the words of the line', function () {
    ($this->ready)();
    $this->actingAs($this->c['host']->fresh());
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);
    $lines = $this->getJson($path.'?since='.now()->subDays(8)->toDateString())->assertOk()->json('data.lines');

    expect($lines[0]['message'])->toBe("The film of \u{2068}{$this->event->title}\u{2069} is ready");
});

test('a line stands only while its film waits for a decision, whatever changed the row', function (array $row) {
    $film = ($this->ready)();
    expect(filmLines('host'))->toHaveCount(1);
    Replay::query()->whereKey($film->id)->update($row);

    expect(filmLines('host'))->toBe([])->and(filmTold())->toBe([]);
})->with(['it is published' => [['published_at' => '2026-11-10 12:00:00']], 'it waits again' => [['state' => 'waiting']]]);

test('a film that somebody uploaded has no message', function () {
    $film = Replay::factory()->of($this->event)->film(KnowiiReplaySource::File)->unpublished()->create();
    FilmMessages::tell($film->id);

    expect($film->source)->toBe(KnowiiReplaySource::File)->and(filmTold())->toBe([]);
});
