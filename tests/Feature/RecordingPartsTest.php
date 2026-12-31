<?php

use App\Contracts\Events\DeletesEvents;
use App\Contracts\Retention\PrunesExpiredData;
use App\Contracts\Users\DeletesAccounts;
use App\Jobs\CheckRecordingParts;
use App\Models\LooseFile;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingParts;
use App\Support\StorageUse;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Spatie\Backup\Tasks\Backup\FileSelection;

/*
 * The files of the recordings (#1939, ADR 0094, 0095 and 0101): a file stays only with an account and a proof of the yes for its list. It
 * goes with the account, the event and its time.
 */

beforeEach(function () {
    Sleep::fake();
    $this->session = recordingSetUp($this, 'host', 'member', 'other');
    $this->disk = Storage::disk(RecordingList::DISK);
    $this->names = fn (Recording $recording): array => array_values(array_diff(array_map(basename(...), $this->disk->files('recordings/'.$recording->cuid)), [RecordingList::NAME]));
});

/**
 * A recording with the yes of these people, which is over, before its files are compared
 *
 * @param  list<string>  $people
 * @return array{Recording, int} The recording, and the number of a list with these people
 */
function recordingOver(array $people): array
{
    foreach ($people as $person) {
        recordingAnswer($person, true)->assertOk();
    }
    $recording = recordingRuns();
    Bus::fake([CheckRecordingParts::class]);
    roomCall('DELETE', '/recording', 'host')->assertOk();
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    new UniqueLock(Cache::store())->release(new CheckRecordingParts($recording->cuid));
    $recording->refresh();

    return [$recording, $recording->first_list];
}

test('a file without a proof for its list goes, and nothing of its person stays in the list', function () {
    [$recording, $list] = recordingOver(['member', 'other']);
    recordingFiles($recording, [['member', $list, 700], ['other', $list + 1000, 50], ['host', $list, 60], ['member', 0, 70]]);
    $this->disk->put("recordings/{$recording->cuid}/unknown.mkv", 'x');
    foreach ([1, 2] as $run) {
        RecordingParts::check($recording->refresh());

        expect(($this->names)($recording))->toBe(['t1-1.mkv'])
            ->and(RecordingTrack::query()->toBase()->get(['user_id', 'kind', 'start_ms', 'end_ms', 'file', 'size_bytes'])->map(static fn (stdClass $row): array => (array) $row)->all())->toBe([
                ['user_id' => $this->c['member']->id, 'kind' => 'microphone', 'start_ms' => 100, 'end_ms' => 9000, 'file' => 't1-1.mkv', 'size_bytes' => 700],
            ])
            ->and([$recording->refresh()->size_bytes, $recording->parts_checked_at !== null])->toBe([700, true])
            // Nothing of the others is stored, so there is nothing to prove
            ->and(RecordingPerson::query()->pluck('user_id')->unique()->all())->toBe([$this->c['member']->id]);
        $text = $this->disk->get("recordings/{$recording->cuid}/list.jsonl");
        // The names of the tracks as the list writes them: an identifier can start with the same two signs
        expect($text)->toContain($this->c['member']->cuid)->not->toContain($this->c['other']->cuid)->not->toContain($this->c['host']->cuid)->not->toMatch('/"t[23]\b/');
        $read = RecordingList::read($recording->cuid);
        expect($read->isComplete())->toBeTrue()->and($read->parts)->toHaveCount(1)->and($read->speaking[0]['people'])->toBe([$this->c['member']->cuid])
            ->and($read->switches)->toHaveCount(2);
    }
});

test('the check runs by itself after the end', function () {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    recordingFiles($recording, [['member', $recording->first_list, 700], ['other', $recording->first_list, 50]]);
    roomCall('DELETE', '/recording', 'host')->assertOk();

    expect($recording->refresh()->parts_checked_at)->not->toBeNull()->and($recording->size_bytes)->toBe(700);
});

test('the first check waits too while the files that the recorder stored are away', function () {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    $this->travel(2)->seconds();
    roomCall('DELETE', '/recording', 'host')->assertOk();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($recording->refresh()->size_bytes)->toBeGreaterThan(0)->and($recording->parts_checked_at)->toBeNull()->and($recording->people()->count())->toBe(1);

    recordingFiles($recording, [['member', $recording->first_list, 700]]);
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($recording->refresh()->size_bytes)->toBe(700)->and($recording->parts_checked_at)->not->toBeNull();
});

test('a recording that runs is left alone', function () {
    $recording = recordingRuns();
    recordingFiles($recording, [['other', 1]]);
    RecordingParts::check($recording);
    $this->artisan('rooms:settle')->assertSuccessful();

    expect(($this->names)($recording))->toBe(['t1-1.mkv']);
});

test('files without a list go', function () {
    [$recording] = recordingOver(['member']);
    $this->disk->put("recordings/{$recording->cuid}/t1-1.mkv", 'x');
    RecordingParts::check($recording);

    expect(($this->names)($recording))->toBe([])->and($recording->refresh()->size_bytes)->toBe(0);
});

test('the files of an account go with it, and the proof stays without the person', function () {
    [$recording, $list] = recordingOver(['member', 'other']);
    recordingFiles($recording, [['member', $list, 700], ['other', $list, 50]]);
    RecordingParts::check($recording);
    app(DeletesAccounts::class)->delete($this->c['member']->fresh(), ['password' => 'password']);

    expect(($this->names)($recording))->toBe(['t2-1.mkv'])
        ->and($recording->refresh()->size_bytes)->toBe(50)
        ->and($this->disk->get("recordings/{$recording->cuid}/list.jsonl"))->not->toContain($this->c['member']->cuid)
        ->and(RecordingPerson::query()->pluck('user_id')->all())->toEqualCanonicalizing([null, $this->c['other']->id])
        ->and(RecordingTrack::query()->pluck('user_id')->all())->toBe([$this->c['other']->id]);
});

test('the files of a person who goes while the recording runs are gone after it', function () {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    recordingFiles($recording, [['member', $recording->first_list]]);
    app(DeletesAccounts::class)->delete($this->c['member']->fresh(), ['password' => 'password']);
    roomCall('DELETE', '/recording', 'host')->assertOk();

    expect(($this->names)($recording))->toBe([])->and(RecordingTrack::query()->count())->toBe(0);
});

test('the account of the person who started it can go', function () {
    [$recording] = recordingOver(['member']);
    app(DeletesAccounts::class)->delete($this->c['host']->fresh(), ['password' => 'password']);

    // The event of the host stays, or goes with its recording
    expect(Recording::query()->whereKey($recording->id)->value('started_by_id'))->toBeNull();
});

test('the folder goes with the event, also while the recorder is in the room', function (bool $isOver) {
    if ($isOver) {
        [$recording, $list] = recordingOver(['member']);
    } else {
        $recording = recordingRuns();
        $list = $recording->first_list;
    }
    recordingFiles($recording, [['member', $list]]);
    app(DeletesEvents::class)->delete($this->c['host'], $this->event->fresh());

    expect(Recording::query()->count())->toBe(0)->and($this->disk->directories('recordings'))->toBe([])->and($this->media->rooms())->toBe([]);
})->with(['over' => true, 'running' => false]);

test('a folder that does not open is no error of the delete, and it goes later', function () {
    [$recording, $list] = recordingOver(['member']);
    recordingFiles($recording, [['member', $list]]);
    $folder = $this->disk->path('recordings/'.$recording->cuid);
    $owner = $this->c['owner']->fresh();
    chmod($folder, 0);
    try {
        app(DeletesAccounts::class)->delete($owner, ['password' => 'password']);
    } finally {
        chmod($folder, 0755);
    }

    expect($owner->fresh())->toBeNull()->and(Recording::query()->count())->toBe(0)->and($this->disk->directories('recordings'))->toHaveCount(1)
        // The rest of the delete went on
        ->and(LooseFile::query()->count())->toBeGreaterThan(0)->and(LooseFile::query()->stillThere()->count())->toBe(0);
    $this->travel(11)->minutes();
    array_map(static fn (string $file): bool => touch($file, now()->subMinutes(11)->getTimestamp()), glob($folder.'/*') ?: []);
    RecordingParts::tidy();
    expect($this->disk->directories('recordings'))->toBe([]);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can open each folder');

test('a folder without a row goes when it is old and the recorder does not store in it', function () {
    $this->disk->put('recordings/recording0001/t1-1.mkv', 'x');
    $this->disk->put('recordings/recording0002/t1-1.mkv', 'x');
    touch($this->disk->path('recordings/recording0001/t1-1.mkv'), now()->subMinutes(11)->getTimestamp());
    touch($this->disk->path('recordings/recording0002/t1-1.mkv'), now()->subMinutes(9)->getTimestamp());
    $this->recorder->fail(1000);
    RecordingParts::tidy();
    expect($this->disk->directories('recordings'))->toHaveCount(2);
    $this->recorder->fail(0);
    RecordingParts::tidy();

    expect($this->disk->directories('recordings'))->toBe(['recordings/recording0002']);
});

test('the raw files go after their time, and the row and the proofs stay', function () {
    [$recording, $list] = recordingOver(['member']);
    recordingFiles($recording, [['member', $list]]);
    RecordingParts::check($recording);
    $this->travelTo($recording->refresh()->ended_at->addDays(30));
    expect(RecordingParts::prune(false))->toBe(0);
    $this->travel(1)->seconds();
    expect(app(PrunesExpiredData::class)->prune(true)['recording_parts'])->toBe(1)->and(($this->names)($recording))->toBe(['t1-1.mkv'])
        ->and(RecordingParts::prune(false))->toBe(1)->and(RecordingParts::prune(false))->toBe(0)
        ->and($this->disk->directories('recordings'))->toBe([])
        ->and($recording->refresh()->parts_deleted_at)->not->toBeNull()->and($recording->size_bytes)->toBe(0)
        ->and([RecordingTrack::query()->count(), RecordingPerson::query()->count()])->toBe([0, 1]);
});

test('a folder whose files had to go already goes later', function () {
    [$recording, $list] = recordingOver(['member']);
    recordingFiles($recording, [['member', $list]]);
    $recording->update(['parts_checked_at' => now(), 'parts_deleted_at' => now()]);
    foreach ($this->disk->allFiles('recordings') as $file) {
        touch($this->disk->path($file), now()->subMinutes(11)->getTimestamp());
    }
    RecordingParts::tidy();

    expect($this->disk->directories('recordings'))->toBe([]);
});

test('the moments of a no go with the files, also when nobody checked them', function (Closure $end) {
    [$recording, $list] = recordingOver(['member']);
    recordingFiles($recording, [['member', $list]]);
    $recording->update(['noes' => ['a' => [1, 2]]]);
    $end($recording);

    expect($recording->refresh())->parts_deleted_at->not->toBeNull()->noes->toBeNull();
})->with([
    'the replay is removed' => [fn (Recording $recording) => DB::transaction(static fn () => RecordingParts::removeWithReplay($recording->event))],
    'their time is over' => [function (Recording $recording): void {
        test()->travel(31)->days();
        RecordingParts::prune(false);
    }],
]);

test('a recording that never began leaves no proof', function () {
    recordingAnswer('member', true)->assertOk();
    roomCall('POST', '/recording', 'host')->assertCreated();
    expect(RecordingPerson::query()->count())->toBe(1);
    roomCall('DELETE', '/recording', 'host')->assertOk();

    expect(Recording::query()->sole()->state->value)->toBe('failed')->and(RecordingPerson::query()->count())->toBe(0);
});

test('the files count in the storage of the community', function () {
    $before = StorageUse::of($this->c['community']);
    [$recording, $list] = recordingOver(['member']);
    recordingFiles($recording, [['member', $list, 700]]);
    RecordingParts::check($recording);

    expect(StorageUse::of($this->c['community']))->toBe($before + 700);
});

test('the database refuses a recording that cannot be', function (array $values) {
    expect(fn () => DB::transaction(fn () => Recording::factory()->create(['room_session_id' => $this->session->id, ...$values])))->toThrow(QueryException::class);
})->with([
    'over, with the state of one that runs' => [['ended_at' => '2026-11-10 09:00:00']],
    'it stops without a reason' => [['state' => 'stopping']],
    'it runs without a beginning' => [['started_at' => null]],
    'files after their deletion' => [['size_bytes' => 5, 'parts_deleted_at' => '2026-11-10 09:00:00']],
]);

test('a refusal of the recorder names nobody whose files are gone', function () {
    [$recording, $list] = recordingOver(['member', 'other']);
    recordingFiles($recording, [['member', $list, 700], ['other', $list + 1000, 50]]);
    foreach (['member', 'other'] as $person) {
        $this->disk->append("recordings/{$recording->cuid}/list.jsonl", json_encode(['type' => 'refused', 'person' => $this->c[$person]->cuid, 'kind' => 'camera', 'cause' => 'codec', 'at' => 5])."\n");
    }
    RecordingParts::check($recording->refresh());

    expect($this->disk->get("recordings/{$recording->cuid}/list.jsonl"))->not->toContain($this->c['other']->cuid)
        ->and(substr_count((string) $this->disk->get("recordings/{$recording->cuid}/list.jsonl"), '"refused"'))->toBe(1);
});

test('the raw files go within a minute after their time, also when the recorder never said that it stopped', function (bool $answers) {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    recordingFiles($recording, [['member', $recording->first_list]]);
    if (! $answers) {
        $this->recorder->fail(100000);
    }
    roomCall('POST', '/end', 'host')->assertNoContent();
    $this->travel(30)->days();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($this->disk->exists("recordings/{$recording->cuid}/t1-1.mkv"))->toBeTrue();

    $this->travel(1)->minutes();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($this->disk->directories('recordings'))->toBe([])->and($recording->refresh()->size_bytes)->toBe(0);
})->with(['the recorder answers' => true, 'the recorder is away' => false]);

test('a folder without a row goes, also when the recordings are off', function (string $key, mixed $value) {
    config()->set($key, $value);
    $this->disk->put('recordings/recording0001/t1-1.mkv', 'x');
    touch($this->disk->path('recordings/recording0001/t1-1.mkv'), now()->subMinutes(11)->getTimestamp());
    $this->artisan('rooms:settle')->assertSuccessful();

    expect($this->disk->directories('recordings'))->toBe([]);
})->with(['the feature is off' => ['features.off', ['recordings']], 'without a recorder' => ['recorder.url', null]]);

test('after a restore, a recording without its files takes no storage, and an empty volume says nothing', function () {
    [$recording, $list] = recordingOver(['member']);
    recordingFiles($recording, [['member', $list, 700]]);
    RecordingParts::check($recording->refresh());
    $this->disk->deleteDirectory('recordings/'.$recording->cuid);
    RecordingParts::tidy();
    expect($recording->refresh()->size_bytes)->toBe(700);

    // The volume is the one of the recorder, and the folder is not there
    $this->disk->put(RecorderCheck::MARK, 'x');
    RecordingParts::tidy();
    expect($recording->refresh()->size_bytes)->toBe(0)->and($recording->tracks()->count())->toBe(0)->and($recording->parts_checked_at)->not->toBeNull();
});

test('a backup of the application holds no raw file of a recording, and no piece of a film', function (string $volume, string $name) {
    $folder = storage_path($volume.'/'.Str::lower(Str::random(24)));
    File::ensureDirectoryExists($folder);
    try {
        File::put($folder.'/'.$name, 'x');
        $source = config()->array('backup.backup.source.files');
        // Only the storage: to list the whole application takes long
        $files = iterator_to_array(FileSelection::create(storage_path())->excludeFilesFrom($source['exclude'])->selectedFiles(), false);

        expect($source['include'])->toContain(base_path())
            ->and(array_filter($files, static fn (string $file): bool => str_contains($file, $volume)))->toBe([]);
    } finally {
        File::deleteDirectory($folder);
    }
})->with(['the recorder' => ['media-work/recordings', 't1-1.mkv'], 'the film maker' => ['media-films', 'film.mp4']]);
