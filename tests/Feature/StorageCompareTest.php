<?php

use App\Actions\Uploads\CompareStorage;
use App\Contracts\Uploads\ComparesStorage;
use App\Enums\KnowiiSpaceType;
use App\Models\Upload;
use App\Support\CommunityResourceFiles;
use App\Support\UploadFiles;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * Each night the rows of the files are compared with the disks (#1909, ADR 0089): it logs, and it changes nothing
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $course = StorageFiles::space($this->c['community'], KnowiiSpaceType::Course);
    $this->image = StorageFiles::image($this->c['owner'], $this->c['community']);
    $this->material = StorageFiles::material($this->c['owner'], $course);
    $this->article = StorageFiles::article(StorageFiles::space($this->c['community'], KnowiiSpaceType::Resources));
    $this->film = StorageFiles::film(StorageFiles::event($this->c['community']));
    // The files have the time of the machine
    $this->travel(2)->days();
    Log::spy();
});

function storageCompare(): array
{
    return array_values(app(ComparesStorage::class)->compare());
}

/**
 * Everything that the comparison could change
 */
function storageCompareState(): array
{
    return [
        DB::table('uploads')->orderBy('id')->get()->all(), DB::table('course_materials')->orderBy('id')->get()->all(), DB::table('community_resources')->orderBy('id')->get()->all(), DB::table('replays')->orderBy('id')->get()->all(),
        collect(['public', 'local', 'replays'])->flatMap(fn (string $disk) => collect(Storage::disk($disk)->allFiles())->mapWithKeys(fn (string $path): array => [$disk.':'.$path => md5((string) Storage::disk($disk)->get($path))]))->all(),
    ];
}

test('the files of each kind and their rows are the same', function () {
    expect(storageCompare())->toBe([0, 0, 0]);

    Log::shouldHaveReceived('info')->with('The storage and the files are the same');
    Log::shouldNotHaveReceived('warning');
});

test('a row without its file is found, for each kind of file', function () {
    Storage::disk('public')->delete(UploadFiles::paths($this->image->path, $this->image->sizes));
    Storage::disk('local')->delete($this->material->path);
    Storage::disk('public')->deleteDirectory(CommunityResourceFiles::imagesFolder($this->article->cuid));
    Storage::disk('replays')->delete((string) $this->film->path);

    expect(storageCompare())->toBe([4, 0, 0]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['missing_files'] === 4
        && $context['examples']['missing_files'] === [$this->image->path, $this->material->path, $this->film->path, CommunityResourceFiles::imagesFolder($this->article->cuid)]);
});

test('a file without its row is found, for each kind of file, and an image counts once with its versions', function () {
    DB::table('uploads')->delete();
    DB::table('course_materials')->delete();
    DB::table('community_resources')->delete();
    DB::table('replays')->delete();

    expect(storageCompare())->toBe([0, 4, 0]);
});

test('the files of a community that is gone are found', function () {
    Storage::disk('public')->put('uploads/gonecommunity/2026/01/one.webp', 'x');
    touch(Storage::disk('public')->path('uploads/gonecommunity/2026/01/one.webp'), now()->subDays(3)->getTimestamp());

    expect(storageCompare())->toBe([0, 1, 0]);
});

test('the rows of a disk that is not the one of new files are compared too', function () {
    Storage::fake('archive');
    config()->set('filesystems.places.archive', ['images', 'course_files', 'films']);
    DB::table('uploads')->update(['disk' => 'archive']);
    DB::table('course_materials')->update(['disk' => 'archive']);
    DB::table('replays')->update(['disk' => 'archive']);

    // The files are on the disks of new files, where no row names them any more
    expect(storageCompare())->toBe([3, 3, 0]);
});

test('a row with another size than its files is found, for each kind of file', function () {
    Storage::disk('public')->delete(UploadFiles::sizePath($this->image->path, 640));
    DB::table('course_materials')->update(['size_bytes' => 1]);
    DB::table('community_resources')->where('id', $this->article->id)->update(['captured_images_bytes' => 1]);
    DB::table('replays')->update(['size_bytes' => 1]);

    expect(storageCompare())->toBe([0, 0, 4]);
});

test('an image that is not measured yet has no size to compare, but its file must be there', function () {
    DB::table('uploads')->update(['stored_bytes' => null]);
    expect(storageCompare())->toBe([0, 0, 0]);

    Storage::disk('public')->delete(UploadFiles::paths($this->image->path, $this->image->sizes));
    expect(storageCompare())->toBe([1, 0, 0]);
});

test('what is younger than one day is left out', function () {
    $young = Upload::create([...$this->image->only(['community_id', 'user_id', 'disk', 'mime_type', 'width', 'height', 'size_bytes', 'alt', 'sizes']), 'path' => 'uploads/x/young.webp', 'stored_bytes' => 1_000_000]);
    Storage::disk('public')->put('uploads/x/new.webp', 'x');
    touch(Storage::disk('public')->path('uploads/x/new.webp'), now()->subHours(23)->getTimestamp());
    expect(storageCompare())->toBe([0, 0, 0]);

    $this->travel(2)->days();
    expect(storageCompare())->toBe([1, 1, 0])->and($young->fresh())->not->toBeNull();
});

test('it changes no row and no file', function () {
    Storage::disk('local')->delete($this->material->path);
    DB::table('community_resources')->delete();
    DB::table('uploads')->update(['stored_bytes' => 1_000_000]);
    $before = storageCompareState();

    expect(storageCompare())->toBe([1, 1, 1]);
    DB::enableQueryLog();
    app(CompareStorage::class)->compare();

    expect(storageCompareState())->toEqual($before)
        ->and(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([]);
});

test('it runs each night, and shows the numbers', function () {
    $event = collect(app(Schedule::class)->events())->sole(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'storage:compare'));
    expect($event->expression)->toBe('10 4 * * *')->and($event->withoutOverlapping)->toBeTrue()->and($event->onOneServer)->toBeTrue();

    $this->artisan('storage:compare')->expectsTable(['Difference', 'Count'], [['Rows without a file', 0], ['Files without a row', 0], ['Rows with another size', 0]])->assertSuccessful();
});
