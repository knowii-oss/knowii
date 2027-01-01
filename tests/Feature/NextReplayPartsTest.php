<?php

use App\Actions\Events\MakeNextReplay;
use App\ApiRoutes;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Models\Recording;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmOrder;
use App\Support\Rooms\RecordingList;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

// The parts of a replay of an event with several recordings (ADR 0104, point 19)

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
});

function npCall(string $method, array $input = [], string $path = ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, string $reader = 'host'): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web');
    $event = test()->event;
    $path = str_starts_with($path, '/') ? $path : '/'.ApiRoutes::path($path, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]);

    return test()->json($method, $path, $input);
}

function npTeam(): array
{
    return npCall('GET', path: ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk()->json('data.team');
}

function npPublish(): void
{
    npCall('PATCH', ['published' => true], ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY)->assertOk();
}

/** A recording where somebody said yes and left at once: a file, and nothing of it is in a film, because the last half second is cut */
function npShortPart(Recording $recording): Recording
{
    $list = RecordingList::FOLDER.'/'.$recording->cuid.'/'.RecordingList::NAME;
    $disk = Storage::disk(RecordingList::DISK);
    $disk->put($list, str_replace(['"to":9000', '"to":8000'], '"to":400', (string) $disk->get($list)));

    return $recording;
}

test('the first film keeps each part in its list, also one with nothing that a film can take: nobody is asked for a newer film because of it', function () {
    $short = npShortPart(recordedSession($this->event, 'other'));
    expect(RecordingTrack::query()->where('recording_id', $short->id)->count())->toBe(1);
    $film = ($this->stored)();

    expect($film->recordings)->toEqual([$this->first->cuid => 0, $short->cuid => null])
        ->and(npTeam()['next'])->toBeNull();
    npPublish();
    expect(npTeam()['next'])->toBeNull();
});

test('a part that the film never had does not stop the replay from being made again without a person, also after its files are gone', function (bool $isTheFilmMakerAway) {
    ($this->stored)();
    npPublish();
    $this->travel(28)->days();
    $later = recordedSession($this->event, 'other', 'member');
    // An older part: its files go in less than two days
    $old = recordedSession($this->event, 'member');
    $old->update(['ended_at' => now()->subDays(28)->subHours(12)]);
    $isTheFilmMakerAway ?: npShortPart($old);
    // The first session keeps its files for the time of this test
    $this->first->update(['ended_at' => now()]);
    npCall('POST')->assertOk();
    if ($isTheFilmMakerAway) {
        $this->films->isAway = true;
        ($this->minute)();
        $this->travel(2)->days();
        ($this->minute)();
        $this->films->isAway = false;
        $this->travel(15)->minutes();
    }
    $next = ($this->stored)();
    expect($next->recordings)->toHaveKeys([$this->first->cuid, $later->cuid, $old->cuid])
        ->and($next->recordings[$old->cuid])->toBeNull();
    npCall('PATCH', ['published' => true])->assertOk();
    $this->travel(2)->days();
    ($this->minute)();
    expect($old->refresh()->parts_deleted_at)->not->toBeNull()->and($later->refresh()->parts_deleted_at)->toBeNull();

    npCall('DELETE', path: '/api/v1/user/recordings/'.$this->event->cuid, reader: 'other')->assertOk();
    $now = Replay::query()->sole();
    expect($now->state)->toBe(KnowiiReplayState::Waiting)->and($now->goes_at)->toBeNull()
        ->and(($this->stored)()->published_at)->not->toBeNull();
})->with(['the film maker was away' => true, 'nothing of it could be used' => false]);

test('a newer film whose recordings all go while it waits fails as the time is over, and the replay of now stays', function () {
    ($this->stored)();
    npPublish();
    $later = recordedSession($this->event, 'other');
    npCall('POST')->assertOk();
    // While it waits, the block says until when its first recording stays
    expect(npTeam()['next']['recording_until'])->toBe($this->first->ended_at->copy()->addDays(30)->toJSON());
    // Nobody gets an order: the step of the time alone says it
    config()->set('films.url', null);
    $this->travel(31)->days();
    ($this->minute)();

    expect(npTeam()['next'])->toMatchArray(['state' => 'failed', 'reason' => 'expired', 'can_be_made' => false])
        ->and(npTeam()['state'])->toBe('ready')
        ->and($later->refresh()->parts_deleted_at)->not->toBeNull();
});

test('a new try reads the parts that it would have now, not the ones of the try that failed', function () {
    ($this->stored)();
    npPublish();
    recordedSession($this->event, 'other');
    npCall('POST')->assertOk();
    Replay::query()->where('is_next', true)->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'broken']);
    $this->travel(1)->minutes();
    recordedSession($this->event, 'owner');

    expect(npTeam()['next']['parts'])->toHaveCount(3);
});

test('a person who deleted their account and is in neither film is not named as one who is only in the replay of now', function () {
    ($this->stored)();
    npPublish();
    recordedSession($this->event, 'owner');
    npCall('POST')->assertOk();
    ($this->stored)();
    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['member']->id), ['replays' => 'leave']);

    expect(npTeam()['next']['deleted_people'])->toBe(0);
});

test('the team hears on an open page that the files of a later recording are checked: a newer replay can be asked for', function () {
    ($this->stored)();
    npPublish();
    Event::fake([ReplayChanged::class]);
    recordedSession($this->event, 'other');

    Event::assertDispatched(ReplayChanged::class);
});

test('no newer replay is offered where this server makes no films', function () {
    ($this->stored)();
    npPublish();
    recordedSession($this->event, 'other');
    expect(npTeam()['next'])->not->toBeNull();
    config()->set('films.url', null);

    expect(npTeam()['next'])->toBeNull();
});

test('a replay with as many parts as a film can have gets no newer one, and its page says so', function () {
    ($this->stored)();
    npPublish();
    $later = recordedSession($this->event, 'other');
    $has = static fn (int $count, array $more = []) => Replay::query()->sole()->update(['recordings' => [test()->first->cuid => 0, ...array_fill_keys(array_map(static fn (int $at): string => 'part'.$at, range(2, $count)), 1000), ...$more]]);

    $has(FilmOrder::MOST_RECORDINGS - 1);
    expect(npTeam())->toMatchArray(['is_full' => false])->and(npTeam()['next'])->not->toBeNull();
    // Also when the later one is in the list already, because it did not get in
    foreach ([[], [$later->cuid => null]] as $more) {
        $has(FilmOrder::MOST_RECORDINGS, $more);
        expect(npTeam())->toMatchArray(['is_full' => true, 'next' => null]);
        npCall('POST')->assertUnprocessable()->assertJsonPath('message', MakeNextReplay::FULL_MESSAGE);
    }
    $list = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->event->space->cuid]).'?scope=past';
    expect(Replay::query()->count())->toBe(1)
        ->and(npCall('GET', path: $list)->assertOk()->json('data.0.replay.team'))->toMatchArray(['state' => 'ready', 'is_full' => false]);

    // Nobody can use it any more, so nothing is said about it
    $later->update(['size_bytes' => 0, 'parts_deleted_at' => now()]);
    expect(npTeam())->toMatchArray(['is_full' => false, 'next' => null]);
});
