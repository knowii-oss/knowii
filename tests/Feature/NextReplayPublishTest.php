<?php

use App\Actions\Events\SaveReplay;
use App\ApiRoutes;
use App\Contracts\Events\MakesNextReplays;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Spaces\DeletesSpaces;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaysOfAccount;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\ConflictException;
use App\Models\Notification;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\Space;
use App\Models\User;
use App\Support\Files\LooseFiles;
use App\Support\Films\FilmMessages;
use App\Support\Films\MediaDisk;
use App\Support\LargestFiles;
use App\Support\NotificationAccess;
use App\Support\Removals\RemovalLine;
use App\Support\Removals\RemovalList;
use App\Support\Rooms\RecordingParts;
use App\Support\StorageUse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

// A newer replay beside the one of now (ADR 0104, point 19), for everything that reads both rows. `member` and `other` are in the published
// replay of the first session, `other` and `owner` in the later session: `owner` is in the newer film alone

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
    $this->film = ($this->stored)();
    app(SavesReplays::class)->save(nppUser('host'), $this->event->fresh(), ['published' => true]);
    $this->film->refresh();
    $this->later = recordedSession($this->event, 'other', 'owner');
    $this->ready = function (): Replay {
        app(MakesNextReplays::class)->make(nppUser('host'), $this->event->fresh());

        return ($this->stored)();
    };
});

function nppUser(string $who): User
{
    return User::query()->findOrFail(test()->c[$who]->id);
}

function nppPublish(): void
{
    app(MakesNextReplays::class)->publish(nppUser('host'), test()->event->fresh(), ['published' => true]);
}

/** @return list<string> The keys of the lines about films of the host, without the id of the event */
function nppLines(): array
{
    return Notification::query()->where('user_id', test()->c['host']->id)->where('kind', 'event_recording')->orderBy('id')->pluck('dedupe_key')
        ->map(static fn (string $key): string => (string) preg_replace('/:\d+$/', '', $key))->all();
}

test('a removal that is not done holds the publication, also for a person who is only in the newer film', function () {
    ($this->ready)();
    RemovalList::write(RemovalLine::account($this->c['owner']->cuid, false, KnowiiReplaysOfAccount::TakeOut, []));

    expect(nppPublish(...))->toThrow(ConflictException::class, SaveReplay::NOT_RESTORED_MESSAGE)
        ->and(Replay::query()->count())->toBe(2);
});

test('a publication stops the film maker at once when the film of before is in the making', function () {
    ($this->ready)();
    // The film of the members is made again, from other files than before
    RecordingTrack::query()->where('recording_id', $this->first->id)->where('user_id', $this->c['member']->id)->delete();
    $this->film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now(), 'disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null]);
    ($this->minute)();
    expect($this->films->busy())->toBe($this->film->cuid)->and(Storage::disk('media-films')->allDirectories())->toBe([$this->film->cuid]);

    nppPublish();

    expect($this->films->busy())->toBe('')->and(Storage::disk('media-films')->allDirectories())->toBe([]);
});

test('to ask for a newer film and to delete it tells the people who run the event, and nobody else', function () {
    Event::fake([ReplayChanged::class, SpaceContentChanged::class]);

    app(MakesNextReplays::class)->make(nppUser('host'), $this->event->fresh());
    Event::assertDispatchedTimes(ReplayChanged::class, 1);
    app(MakesNextReplays::class)->drop(nppUser('host'), $this->event->fresh());

    Event::assertDispatchedTimes(ReplayChanged::class, 2);
    Event::assertNotDispatched(SpaceContentChanged::class);
});

test('"Delete the replay" takes the recordings also when a link took the place of the film and a newer film has its row', function () {
    ($this->ready)();
    RecordingParts::deleteFolder($this->first->cuid);
    app(TakesPeopleOut::class)->takeOutOneself(nppUser('other'), $this->event->cuid);
    app(SavesReplays::class)->save(nppUser('host'), $this->event->fresh(), ['url' => 'https://video.example.com/cut']);
    expect(Replay::query()->count())->toBe(2)->and($this->later->refresh()->parts_deleted_at)->toBeNull();

    app(RemovesReplays::class)->remove(nppUser('host'), $this->event->fresh());
    ($this->minute)();

    expect($this->later->refresh()->parts_deleted_at)->not->toBeNull()->and(Replay::query()->count())->toBe(0);
});

test('the page of a link does not send the team to remove it while a newer replay is there, because the recordings would go too', function () {
    RecordingParts::deleteFolder($this->first->cuid);
    ($this->ready)();
    app(TakesPeopleOut::class)->takeOutOneself(nppUser('member'), $this->event->cuid);
    app(SavesReplays::class)->save(nppUser('host'), $this->event->fresh(), ['url' => 'https://video.example.com/cut']);
    $team = fn (): array => $this->actingAs(nppUser('host'), 'web')->getJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [
        ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->event->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid,
    ]))->assertOk()->json('data.team');
    expect($team()['next']['state'])->toBe('ready')->and($team()['is_recorded'])->toBeFalse();

    // Without the newer one, the recording that is left makes a replay once the link is gone
    app(MakesNextReplays::class)->drop(nppUser('host'), $this->event->fresh());
    expect($team()['is_recorded'])->toBeTrue();
});

test('a change of the replay of now leaves the line about the newer film', function () {
    ($this->ready)();
    expect(nppLines())->toBe(['event_recording:next']);

    app(SavesReplays::class)->save(nppUser('host'), $this->event->fresh(), ['published' => false]);

    expect(nppLines())->toContain('event_recording:next');
});

test('a person has a line about the replay of now and one about the newer film', function () {
    app(SavesReplays::class)->save(nppUser('host'), $this->event->fresh(), ['published' => false]);
    FilmMessages::tell($this->film->id);
    $ofNow = nppLines();
    expect($ofNow)->toHaveCount(1);

    ($this->ready)();

    expect(nppLines())->toBe([...$ofNow, 'event_recording:next']);
});

test('the line about a newer film stays for the team as long as that film waits for them', function () {
    ($this->ready)();

    NotificationAccess::prune(Notification::query()->where('user_id', $this->c['host']->id));

    expect(nppLines())->toBe(['event_recording:next']);
});

test('a replay that begins again takes the newer film that failed and the line about it', function (bool $isFailedLater) {
    app(MakesNextReplays::class)->make(nppUser('host'), $this->event->fresh());
    Replay::query()->where('is_next', true)->sole()->update(['state' => KnowiiReplayState::Waiting, 'tries' => 2]);
    ($this->minute)();
    $this->films->fails(Replay::query()->where('is_next', true)->sole()->cuid, KnowiiFilmProblem::Broken);
    ($this->minute)();
    expect(nppLines())->toBe(['event_recording:next']);

    Replay::query()->update(['state' => KnowiiReplayState::Failed, 'failed_reason' => 'broken', 'disk' => null, 'path' => null, 'published_at' => null]);
    $this->travel(5)->minutes();
    recordedSession($this->event, 'member');
    Replay::query()->where('is_next', true)->toBase()->update(['updated_at' => $isFailedLater ? now() : now()->subHour()]);
    ($this->minute)();

    expect(Replay::query()->sole()->is_next)->toBeFalse()->and(nppLines())->toBe([]);
})->with(['it failed before the session' => false, 'it failed while the session was recorded' => true]);

test('the export of a community with films holds the film of now, and not the newer one', function () {
    Storage::fake('local');
    ($this->ready)();
    // Room for the film of now, and not for one byte more
    $this->partialMock(MediaDisk::class, fn ($disk) => $disk->shouldReceive('freeBytes')->andReturn(MediaDisk::MIN_FREE_BYTES + $this->film->size_bytes));

    expect(Artisan::call('communities:export', ['slug' => $this->c['community']->slug, '--with-films' => true]))->toBe(0);
    $zip = new ZipArchive;
    $zip->open(trim(Artisan::output()));
    $films = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        if (str_starts_with((string) $zip->getNameIndex($index), 'files/replays/')) {
            $films[$zip->getNameIndex($index)] = $zip->getFromIndex($index);
        }
    }
    $readme = (string) $zip->getFromName('README.txt');
    $zip->close();

    expect($films)->toBe(["files/replays/{$this->event->cuid}.mp4" => Storage::disk('replays')->get((string) $this->film->path)])
        ->and($readme)->toContain('A newer replay of an event that is not published yet is left out too.');
});

test('both films count for the community, and both are among its largest files', function () {
    $community = $this->c['community']->fresh();
    [$before, $count] = [StorageUse::ofKinds($community)['replays'], StorageUse::countOfKinds($community)['replays']];
    $next = ($this->ready)();

    expect(StorageUse::ofKinds($community)['replays'])->toBe($before + $next->size_bytes)
        ->and(StorageUse::countOfKinds($community)['replays'])->toBe($count + 1)
        ->and(StorageUse::ofEach()[$community->id])->toBe(StorageUse::of($community))
        ->and(array_filter(LargestFiles::of($community, nppUser('owner')), static fn (mixed $file): bool => data_get($file, 'kind.value') === 'replays'))->toHaveCount(2);
});

test('a deleted space takes the file of the newer film with it', function () {
    ($this->ready)();

    app(DeletesSpaces::class)->delete(nppUser('owner'), Space::query()->findOrFail($this->event->space_id));

    expect(Storage::disk('replays')->allFiles())->toBe([])->and(Replay::query()->count())->toBe(0);
});

test('a file that the newer film names stays, whatever line says that it has to go', function () {
    $next = ($this->ready)();

    DB::transaction(static fn () => LooseFiles::goingOne($next->disk, $next->path));
    $this->travel(2)->hours();
    $this->artisan('storage:settle');

    expect(Storage::disk('replays')->exists((string) $next->path))->toBeTrue();
});

test('the compare of the files with the rows names the newer film when its file is not there', function () {
    Storage::disk('replays')->delete((string) ($this->ready)()->path);
    $this->travel(2)->days();

    $this->artisan('storage:compare')->expectsTable(['Difference', 'Count'], [['Rows without a file', 1], ['Files without a row', 0], ['Rows with another size', 0]])->assertSuccessful();
});

test('the team takes out a person who is only in the newer film', function () {
    $next = ($this->ready)();

    app(TakesPeopleOut::class)->takeOut(nppUser('host'), $this->event->fresh(), $this->c['owner']->cuid);

    expect($next->refresh())->state->toBe(KnowiiReplayState::Waiting)->path->toBeNull();
});

test('a check of the files keeps the yes of a person who is in the newer film alone', function () {
    ($this->ready)();
    RecordingParts::deleteFolder($this->later->cuid);
    $this->later->update(['parts_checked_at' => null]);

    RecordingParts::check($this->later->refresh());

    expect(RecordingPerson::query()->where('recording_id', $this->later->id)->where('user_id', $this->c['owner']->id)->exists())->toBeTrue();
});
