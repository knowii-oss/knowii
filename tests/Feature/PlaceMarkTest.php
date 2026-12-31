<?php

use App\ApiRoutes;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Uploads\ComparesStorage;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\StorageUnavailableException;
use App\Models\Community;
use App\Models\CourseMaterial;
use App\Models\LooseFile;
use App\Models\Replay;
use App\Models\Space;
use App\Models\StoragePlace;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\PlacedFile;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlaceState;
use Illuminate\Config\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * A place knows itself by its mark (#1943, ADR 0100). The rules, for each state of a disk and each use of a file: nothing is written beside
 * the disk, nothing is deleted, nobody says "stored" or "not there" when it is not true, and the rest of the site works. The second disk
 * is a real one (Tests\OtherDisk).
 */

beforeEach(function () {
    foreach (['public', 'local', 'replays'] as $disk) {
        Storage::fake($disk);
    }
    OtherDisk::open();

    $this->c = communityWithMembers();
    $this->course = StorageFiles::space($this->c['community'], KnowiiSpaceType::Course);
    DB::table('communities')->where('id', $this->c['community']->id)->update(['course_files_place' => 'disk2', 'films_place' => 'disk2']);
    $this->actingAs($this->c['owner']);
    // A file and a film that are there, and one of each whose file is gone for sure
    [$this->file, $this->goneFile] = [StorageFiles::material($this->c['owner'], $this->course), StorageFiles::material($this->c['owner'], $this->course)];
    [$this->film, $this->goneFilm] = [placeFilm($this->c['community']), placeFilm($this->c['community'])];
    unlink(OtherDisk::root().'/'.$this->goneFile->path);
    unlink(OtherDisk::root().'/'.$this->goneFilm->path);
});

afterEach(fn () => OtherDisk::clean());

/**
 * A film as its writer will store it: the door says where it goes
 */
function placeFilm(Community $community): Replay
{
    $film = StorageFiles::film(StorageFiles::event($community));
    $bytes = (string) Storage::disk('replays')->get((string) $film->path);
    Storage::disk('replays')->delete((string) $film->path);
    $new = FilePlaces::forNew($community, KnowiiFileKind::Films, (string) $film->path);
    expect($new->write($bytes))->toBeTrue();
    $film->update(['disk' => $new->place]);
    $new->named();

    return $film;
}

function placeMaterialPath(Space $space, ?CourseMaterial $material = null, string $suffix = ''): string
{
    $params = [ApiRoutes::PARAM_COMMUNITY => $space->community->cuid, ApiRoutes::PARAM_SPACE => $space->cuid];

    return ($material === null
        ? ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MATERIALS, $params)
        : ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MATERIAL, [...$params, ApiRoutes::PARAM_MATERIAL => $material->cuid])).$suffix;
}

function placeFilmPath(Replay $film): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [ApiRoutes::PARAM_COMMUNITY => $film->event->community->cuid, ApiRoutes::PARAM_SPACE => $film->event->space->cuid, ApiRoutes::PARAM_EVENT => $film->event->cuid]);
}

/**
 * What the disk of a place can be, by its name: what an operator, a server or a backup does to it, and what stays possible. `opens`: a
 * file that is in the folder. `knows`: "it is not there" is true
 *
 * @return array<string, array{make: Closure(): mixed, opens: bool, writes: bool, knows: bool}>
 */
function placeStates(): array
{
    $mark = static fn (string $text): int|false => file_put_contents(OtherDisk::root().'/'.PlaceMark::FILE, $text);
    $row = static fn (array $values): int => DB::table('storage_places')->update($values);

    return [
        'the disk is right' => ['make' => static fn () => null, 'opens' => true, 'writes' => true, 'knows' => true],
        'the disk is not mounted: its folder is there and empty' => ['make' => static fn () => OtherDisk::goAway(), 'opens' => false, 'writes' => false, 'knows' => false],
        'there is no folder' => ['make' => static fn () => rename(OtherDisk::root(), OtherDisk::root().'.away'), 'opens' => false, 'writes' => false, 'knows' => false],
        'the disk of another place is there' => ['make' => static fn () => $row(['mark' => 'another']), 'opens' => true, 'writes' => false, 'knows' => false],
        'a new and empty disk with a mark of its own is there' => ['make' => static function () {
            OtherDisk::goAway();
            PlaceMark::make(OtherDisk::root(), 'new');
        }, 'opens' => false, 'writes' => false, 'knows' => false],
        'the mark is gone' => ['make' => static fn () => unlink(OtherDisk::root().'/'.PlaceMark::FILE), 'opens' => true, 'writes' => false, 'knows' => false],
        'the mark is an empty file' => ['make' => static fn () => $mark(''), 'opens' => true, 'writes' => false, 'knows' => false],
        'the mark is half a file' => ['make' => static fn () => $mark('{"mark":"abc'), 'opens' => true, 'writes' => false, 'knows' => false],
        'the mark is another kind of text' => ['make' => static fn () => $mark('{"mark":["a"],"address":7}'), 'opens' => true, 'writes' => false, 'knows' => false],
        'the database is from before the first check' => ['make' => static fn () => DB::table('storage_places')->delete(), 'opens' => true, 'writes' => false, 'knows' => false],
        'the instance has another address, or is a copy' => ['make' => static fn () => config()->set('app.url', 'https://copy.example.org'), 'opens' => true, 'writes' => false, 'knows' => true],
        'its group changed in the settings' => ['make' => static fn () => OtherDisk::settings(['STORAGE_DISK2_HOLDS' => 'images']), 'opens' => false, 'writes' => false, 'knows' => false],
        'its group is another one in the database' => ['make' => static fn () => $row(['holds' => 'images']), 'opens' => true, 'writes' => false, 'knows' => false],
        'its type is wrong in the settings' => ['make' => static fn () => OtherDisk::settings(['STORAGE_DISK2_TYPE' => 'nfs']), 'opens' => false, 'writes' => false, 'knows' => false],
        'its name left the settings' => ['make' => static fn () => OtherDisk::settings([], 'disk3'), 'opens' => false, 'writes' => false, 'knows' => false],
        'its folder leads to the files of the instance' => ['make' => static function () {
            rename(OtherDisk::root(), OtherDisk::root().'.away');
            // The folder of the test, and not the one of the application
            config()->set('filesystems.disks.local.root', Storage::disk('local')->path(''));
            symlink(rtrim(Storage::disk('local')->path(''), '/'), OtherDisk::root());
            copy(OtherDisk::root().'.away/'.PlaceMark::FILE, OtherDisk::root().'/'.PlaceMark::FILE);
        }, 'opens' => false, 'writes' => false, 'knows' => false],
    ];
}

/**
 * Every file of the instance, at each place and in the folder of a disk that is away
 */
function placeFiles(): array
{
    $files = [];
    foreach ([OtherDisk::folder(), ...array_map(static fn (string $disk): string => Storage::disk($disk)->path(''), ['public', 'local', 'replays'])] as $folder) {
        $files[$folder] = OtherDisk::everythingIn($folder);
    }

    return $files;
}

test('each use of a file gives a true answer, whatever is with the disk', function (string $state) {
    ['make' => $make, 'opens' => $opens, 'writes' => $writes, 'knows' => $knows] = placeStates()[$state];
    $make();
    $before = placeFiles();
    $rows = static fn (): array => [DB::table('course_materials')->pluck('path', 'id')->all(), DB::table('replays')->pluck('path', 'id')->all()];
    [$materials, $films] = $rows();
    $closed = static fn ($answer) => $answer->assertStatus(503)->assertJsonPath('metadata.reason', 'storage_unavailable')->assertHeader('Retry-After');

    // A download and a film: the file that is there, and the one that is gone
    foreach ([[$this->file, $this->goneFile, static fn (CourseMaterial $file): string => placeMaterialPath($file->space, $file, '/download')], [$this->film, $this->goneFilm, placeFilmPath(...)]] as [$there, $gone, $path]) {
        $answer = $this->get($path($there), ['Accept' => 'application/json']);
        $opens ? $answer->assertOk() : $closed($answer);
        $answer = $this->get($path($gone), ['Accept' => 'application/json']);
        $knows ? $answer->assertNotFound() : $closed($answer);
    }

    // An upload: a row and its file, or none of both
    $answer = $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json']);
    if ($writes) {
        $material = CourseMaterial::query()->where('cuid', $answer->assertCreated()->json('data.cuid'))->firstOrFail();
        expect($material->disk)->toBe('disk2')->and(OtherDisk::root().'/'.$material->path)->toBeFile();

        return;
    }
    $closed($answer)->assertJsonPath('message', StorageUnavailableException::CANNOT_STORE);
    expect($rows())->toBe([$materials, $films])->and(placeFiles())->toBe($before);

    // The comparison and the lists: "not compared", or what is really missing
    $compare = $this->travel(2)->days(fn () => app(ComparesStorage::class)->compare());
    $knows
        ? expect($compare)->toMatchArray(['missing_files' => 2, 'files_without_row' => 0])->not->toHaveKey('not_compared')
        : expect($compare)->toMatchArray(['missing_files' => 0, 'files_without_row' => 0])->toHaveKey('not_compared.disk2');

    // The export stops, or it says which ones are gone
    $export = Artisan::call('communities:export', ['slug' => $this->c['community']->slug, '--with-films' => true]);
    expect($export)->toBe($knows ? 0 : 1);
    if (! $knows) {
        expect(Artisan::output())->toContain('The export stopped, and there is no export file')->toContain('"disk2"')
            ->and(Storage::disk('local')->files('exports'))->toBe([]);
    }
    Storage::disk('local')->deleteDirectory('exports');

    // A delete: the row goes, the file stays, and a line has it until the place is open. A line that waits for its place counts no try
    $this->deleteJson(placeMaterialPath($this->course, $this->file))->assertNoContent();
    app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community']);
    expect(CourseMaterial::query()->count())->toBe(0)->and(placeFiles()[OtherDisk::folder()])->toBe($before[OtherDisk::folder()]);
    expect(LooseFile::query()->where('place', 'disk2')->stillThere()->where('tries', 0)->pluck('path')->all())
        ->toContain(dirname((string) $this->file->path).'/', "course-materials/{$this->c['community']->cuid}/", "films/{$this->c['community']->cuid}/");
})->with(array_keys(placeStates()));

test('a file that is there and that the disk does not give is no empty answer, and not "not there"', function () {
    // The name of a file can stay in the memory of the server after its disk died
    $paths = [OtherDisk::root().'/'.$this->file->path, OtherDisk::root().'/'.$this->film->path];
    array_map(static fn (string $path): bool => chmod($path, 0), $paths);
    if (is_readable($paths[0])) {
        $this->markTestSkipped('This user of the server reads every file.');
    }

    foreach ([placeMaterialPath($this->course, $this->file, '/download'), placeFilmPath($this->film)] as $path) {
        $this->get($path, ['Accept' => 'application/json'])->assertStatus(503)->assertJsonPath('metadata.reason', 'storage_unavailable');
    }
    $this->artisan('communities:export', ['slug' => $this->c['community']->slug])
        ->expectsOutput('The export stopped, and there is no export file: it needs files that are at the place "disk2". The place "disk2" is open, and it does not give the file '.$this->file->path
            .'. Look at its disk with dmesg, at the rights of this file and its folders, and for a link in its path. Repair this first, then start the export again.')->assertFailed();
    array_map(static fn (string $path): bool => chmod($path, 0600), $paths);
});

test('a download that breaks in the middle names its place in the log', function () {
    $path = OtherDisk::root().'/'.$this->file->path;
    $answer = (new PlacedFile(Storage::disk('disk2'), 'disk2', (string) $this->file->path))->download('a.pdf', []);
    // The answer has its size already, and the disk gives a part only
    file_put_contents($path, 'a part');
    $named = (string) $this->file->path;
    Log::spy();

    ob_start();
    $answer->sendContent();

    expect(ob_get_clean())->toBe('a part');
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'A place did not take or give a file' && $context['place'] === 'disk2' && str_contains($context['problem'], $named))->once();
});

test('a full work folder of an export is not the fault of the place of the file', function () {
    $file = new PlacedFile(Storage::disk('disk2'), 'disk2', (string) $this->file->path);

    // This device of Linux is always full
    expect(fn () => $file->copyTo('/dev/full'))->toThrow(RuntimeException::class, 'the disk of its work folder is full');
});

test('an export stops when a disk goes away after its films were found, and writes no file', function () {
    DB::table('course_materials')->delete();
    // The first film is on the server, so the archive has a part when the second one stops it
    Storage::disk('replays')->put((string) $this->film->path, (string) file_get_contents(OtherDisk::root().'/'.$this->film->path));
    $this->film->update(['disk' => 'replays']);
    file_put_contents(OtherDisk::root().'/'.$this->goneFilm->path, 'the second film');
    // The export looks at the disk for the film, and goes on with other rows: the disk leaves then, before the archive takes the film
    [$isFound, $isAway] = [false, false];
    DB::listen(static function (QueryExecuted $query) use (&$isFound, &$isAway): void {
        if (str_contains($query->sql, 'storage_places')) {
            $isFound = true;
        } elseif ($isFound && ! $isAway) {
            $isAway = true;
            OtherDisk::goAway();
        }
    });
    Log::spy();

    $this->artisan('communities:export', ['slug' => $this->c['community']->slug, '--with-films' => true])
        ->expectsOutputToContain('it needs files that are at the place "disk2". The place "disk2" is closed: this is not the place that holds your files')->assertFailed();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => $message === 'An export stopped at a place that is closed' && $context['place'] === 'disk2');
});

test('an export with a film alone stops at a closed place, and when the disk goes away behind the film', function (Closure $goes) {
    DB::table('course_materials')->delete();
    DB::table('replays')->where('id', $this->goneFilm->id)->delete();
    $goes();

    $this->artisan('communities:export', ['slug' => $this->c['community']->slug, '--with-films' => true])->expectsOutputToContain('The export stopped, and there is no export file: it needs files that are at the place "disk2"')->assertFailed();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
})->with([
    'closed' => [fn () => OtherDisk::goAway()],
    'behind the film' => [fn () => placeWhile('path', static fn () => is_dir(OtherDisk::root().'.away') ? null : OtherDisk::goAway())],
]);

test('a disk that gives a part of a file gives no copy', function () {
    $whole = Storage::disk('disk2');
    $part = Mockery::mock($whole)->makePartial();
    $part->shouldReceive('readStream')->andReturnUsing(static function () {
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'half');
        rewind($stream);

        return $stream;
    });
    $copy = OtherDisk::folder().'/copy';

    expect(fn () => (new PlacedFile($part, 'disk2', (string) $this->file->path))->copyTo($copy))->toThrow(StorageUnavailableException::class);
    $gone = Mockery::mock($whole)->makePartial();
    $gone->shouldReceive('readStream')->andReturnNull();
    expect(fn () => (new PlacedFile($gone, 'disk2', (string) $this->file->path))->copyTo($copy))->toThrow(StorageUnavailableException::class);
    // The library has an error of its own for a file that is not there any more
    foreach (['size' => static fn (PlacedFile $file): int => $file->size(), 'copy' => static fn (PlacedFile $file): bool => $file->copyTo($copy)] as $use) {
        expect(fn () => $use(new PlacedFile($whole, 'disk2', (string) $this->goneFile->path)))->toThrow(StorageUnavailableException::class);
    }
    expect((new PlacedFile($whole, 'disk2', (string) $this->file->path))->copyTo($copy))->toBeTrue()
        ->and(md5_file($copy))->toBe(md5_file(OtherDisk::root().'/'.$this->file->path));
});

test('the file of a delete waits while its disk is away, and the comparison says at night what it did not compare', function () {
    // Somebody deletes a file while the disk is away
    OtherDisk::goAway();
    $this->deleteJson(placeMaterialPath($this->course, $this->file))->assertNoContent();
    DB::table('course_materials')->delete();
    DB::table('replays')->delete();
    Log::spy();
    $this->travel(2)->days();
    $this->artisan('storage:compare')->expectsOutputToContain('Not compared: disk2. The place "disk2" is closed')->assertExitCode(1);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $message === 'The storage and the files were not compared at each place' && str_contains($context['disk2'], 'is closed'));
    Log::shouldNotHaveReceived('info', ['The storage and the files are the same']);

    OtherDisk::comeBack();
    // The film lost its row without a delete of the application. The file of the course has a line, so it is no difference
    $this->artisan('storage:compare')->expectsOutput('Files without a row at the place "disk2":')->expectsOutput('  '.$this->film->path)->assertSuccessful();
    expect(app(ComparesStorage::class)->compare()['at_added_places'])->toBe(['disk2' => ['files_without_row' => [$this->film->path]]]);
    $this->artisan('storage:settle')->assertSuccessful();
    expect(OtherDisk::root().'/'.$this->file->path)->not->toBeFile()->and(OtherDisk::root().'/'.$this->film->path)->toBeFile();
});

test('the comparison names the files that a backup did not have', function () {
    $this->travel(2)->days();

    expect(app(ComparesStorage::class)->compare()['at_added_places'])->toBe(['disk2' => ['missing_files' => [$this->goneFile->path, $this->goneFilm->path]]]);
    $this->artisan('storage:compare')->expectsOutput('Rows without a file at the place "disk2":')->expectsOutput('  '.$this->goneFile->path)->expectsOutput('  '.$this->goneFilm->path)->assertSuccessful();
});

test('a copy of the instance names no file of the first one as a file to delete', function () {
    // The first instance got a file after its database was copied
    DB::table('course_materials')->delete();
    DB::table('replays')->where('id', $this->goneFilm->id)->delete();
    config()->set('app.url', 'https://copy.example.org');
    $this->travel(2)->days();

    expect(app(ComparesStorage::class)->compare())->toHaveKey('only_read.disk2')->not->toHaveKey('at_added_places');
    $this->artisan('storage:compare')->expectsOutputToContain('Files without a row at the place "disk2" can be files of another instance, so they have no list. The place "disk2" belongs to')
        ->doesntExpectOutputToContain((string) $this->file->path)->assertSuccessful();
});

test('a disk that gives an error in place of the first byte gives no file', function () {
    // A folder in place of the file: it opens, and the system gives an error for its first byte, as a disk that died
    $path = OtherDisk::root().'/'.$this->file->path;
    unlink($path);
    mkdir($path);
    expect(fn () => FilePlaces::find('disk2', (string) $this->file->path))->toThrow(StorageUnavailableException::class);

    config()->set('filesystems.disks.disk2.root', '/proc/self');

    expect(is_file('/proc/self/mem'))->toBeTrue()->and(PlaceFolder::of('disk2')->gives('mem'))->toBeFalse()->and(PlaceFolder::of('disk2')->gives('status'))->toBeTrue()->and(PlaceFolder::of('disk2')->gives('nothing'))->toBeFalse();
});

test('a mark that cannot be read is not called the mark of another place', function (string $text) {
    file_put_contents(OtherDisk::root().'/'.PlaceMark::FILE, $text);
    expect(PlaceState::of('disk2')->problem)->toContain('its mark (.knowii-place.json) cannot be read. Look at the disk')->not->toContain('another place');
})->with(['', '{"mark":"abc', '{"mark":["a"],"address":7}']);

test('a mark that the disk does not give is there, and each user of the server can read a new one', function () {
    $mark = OtherDisk::root().'/'.PlaceMark::FILE;
    // The check can run as another user than the web server, with a narrow umask
    $before = umask(0077);
    PlaceMark::replace(OtherDisk::root(), 'new');
    umask($before);
    expect(fileperms($mark) & 0777)->toBe(0644);

    chmod($mark, 0);
    if (is_readable($mark)) {
        $this->markTestSkipped('This user of the server reads every file.');
    }
    expect(PlaceState::of('disk2')->problem)->toContain('its mark (.knowii-place.json) cannot be read. Look at the disk');
});

test('a place that is closed says it in the log once, and each use of a file finds it', function (Closure $use) {
    OtherDisk::goAway();
    Log::spy();
    foreach ([1, 2] as $time) {
        rescue(fn () => $use($this), null, false);
    }

    Log::shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context): bool => $message === 'A place of files is closed' && $context['place'] === 'disk2');
    expect(StoragePlace::query()->sole()->problem)->toContain('its folder has no mark');
})->with([
    'a list' => [fn () => FilePlaces::folders('disk2', 'films')],
    'the question of a row that goes' => [fn () => FilePlaces::knows('disk2')],
    'an upload' => [fn ($test) => $test->post(placeMaterialPath($test->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])],
    'a download' => [fn ($test) => $test->get(placeMaterialPath($test->course, $test->file, '/download'), ['Accept' => 'application/json'])],
]);

test('a community takes its folders with it at each place, and no other folder', function () {
    $folder = 'films/'.$this->c['community']->cuid;
    $other = communityWithMembers();
    DB::table('communities')->where('id', $other['community']->id)->update(['films_place' => 'disk2']);
    $film = placeFilm($other['community']);
    // Files that no row names: a film that was half made, at the place of today, at the one of new films and at one of before
    OtherDisk::settings([], 'disk2', 'disk3');
    config()->set('filesystems.disks.disk3', ['driver' => 'local', 'root' => OtherDisk::root('disk3')]);
    PlaceMark::make(OtherDisk::root('disk3'), 'three');
    StoragePlace::query()->create(['name' => 'disk3', 'holds' => 'private-files', 'mark' => 'three', 'opened_at' => now()]);
    DB::table('communities')->where('id', $this->c['community']->id)->update(['films_place' => 'disk3', 'images_place' => 'disk3', 'course_files_place' => 'disk3']);
    foreach (['disk2', 'disk3', 'replays'] as $place) {
        Storage::disk($place)->put($folder.'/half.mp4', 'x');
    }
    $others = [['public', 'uploads/'], ['disk3', 'uploads/'], ['local', 'course-materials/'], ['disk3', 'course-materials/']];
    foreach ($others as [$place, $kind]) {
        Storage::disk($place)->put($kind.$this->c['community']->cuid.'/half.tmp', 'x');
    }

    app(DeletesCommunities::class)->delete($this->c['owner'], $this->c['community']);

    foreach (['disk2', 'disk3', 'replays'] as $place) {
        expect(Storage::disk($place)->exists($folder))->toBeFalse();
    }
    foreach ($others as [$place, $kind]) {
        expect(Storage::disk($place)->exists($kind.$this->c['community']->cuid))->toBeFalse($place.' '.$kind);
    }
    expect(OtherDisk::root().'/'.$film->path)->toBeFile();
});

test('a disk that goes away in the middle of a delete is no try', function () {
    Storage::disk('disk2')->put('films/a/b.mp4', 'x');
    placeWhile('delete', static fn () => OtherDisk::goAway());

    LooseFiles::going(['disk2' => ['films/a/b.mp4']]);

    $line = LooseFile::query()->sole();
    expect([$line->tries, $line->problem, $line->gone_at])->toBe([0, null, null]);
});

test('the rest of the site works while a disk is away', function () {
    OtherDisk::goAway();
    $other = communityWithMembers();
    $course = StorageFiles::space($other['community'], KnowiiSpaceType::Course);

    $this->actingAs($other['owner']);
    $answer = $this->post(placeMaterialPath($course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])->assertCreated();
    $this->get(placeMaterialPath($course, CourseMaterial::query()->where('cuid', $answer->json('data.cuid'))->firstOrFail(), '/download'))->assertOk();
    // The community whose disk is away: its pages, its lists, its texts and its images
    $this->actingAs($this->c['owner']);
    $this->getJson(placeMaterialPath($this->course))->assertOk()->assertJsonCount(2, 'data');
    $this->get('/community/'.$this->c['community']->slug)->assertOk();
    expect(StorageFiles::image($this->c['member'], $this->c['community'])->disk)->toBe('public');
});

test('a disk that comes back has all its files, and nothing was written into its empty folder', function () {
    $before = OtherDisk::everythingIn(OtherDisk::root());
    OtherDisk::goAway();
    $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])->assertStatus(503);
    expect(fn () => placeFilm($this->c['community']))->toThrow(StorageUnavailableException::class);

    expect(OtherDisk::comeBack())->toBe([])->and(OtherDisk::everythingIn(OtherDisk::root()))->toBe($before);
    $this->get(placeMaterialPath($this->course, $this->file, '/download'))->assertOk();
    $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])->assertCreated();
});

/**
 * A disk that lets something happen before each act of the application, as a cable that a person pulls out
 */
function placeWhile(string $method, Closure $happens): void
{
    $disk = Storage::disk('disk2');
    Storage::set('disk2', new class($disk, $method, $happens) extends LocalFilesystemAdapter
    {
        public function __construct(LocalFilesystemAdapter $disk, private readonly string $method, private readonly Closure $happens)
        {
            parent::__construct($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
        }

        private function now(string $method): void
        {
            if ($method === $this->method) {
                ($this->happens)();
            }
        }

        #[Override]
        public function readStream($path)
        {
            $this->now('readStream');

            return parent::readStream($path);
        }

        #[Override]
        public function path($path): string
        {
            $this->now('path');

            return parent::path($path);
        }

        #[Override]
        public function putFileAs($path, $file, $name = null, $options = []): string|false
        {
            $this->now('before putFileAs');
            // The bytes until here are at the real disk, and the ones after it go nowhere
            $answer = parent::putFileAs($path, $file, $name, $options);
            $this->now('putFileAs');

            return $answer;
        }

        #[Override]
        public function size($path): int
        {
            $size = parent::size($path);
            $this->now('size');

            return $size;
        }

        #[Override]
        public function exists($path): bool
        {
            $this->now('exists');

            return parent::exists($path);
        }

        #[Override]
        public function delete($paths): bool
        {
            $this->now('delete');

            return parent::delete($paths);
        }

        #[Override]
        public function deleteDirectory($directory): bool
        {
            $this->now('deleteDirectory');

            return parent::deleteDirectory($directory);
        }

        #[Override]
        public function directories($directory = null, $recursive = false): array
        {
            $this->now('directories');

            return parent::directories($directory, $recursive);
        }
    });
}

test('a disk that goes away before the end of an upload gives no row, and leaves nothing in its empty folder', function (string $method) {
    placeWhile($method, static fn () => is_dir(OtherDisk::root().'.away') ? null : OtherDisk::goAway());

    $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])
        ->assertStatus(503)->assertJsonPath('message', StorageUnavailableException::CANNOT_STORE);

    expect(CourseMaterial::query()->count())->toBe(2)->and(OtherDisk::comeBack())->toBe([]);
})->with(['before putFileAs', 'putFileAs', 'size']);

test('a file whose disk goes away after it was found is not missing and not empty', function (string $method, Closure $path) {
    placeWhile($method, static fn () => is_dir(OtherDisk::root().'.away') ? null : OtherDisk::goAway());

    $this->get($path($this), ['Accept' => 'application/json'])->assertStatus(503)->assertJsonPath('message', StorageUnavailableException::CANNOT_OPEN);
    expect(StoragePlace::query()->sole()->problem)->toContain('its folder has no mark');
})->with([
    'a download' => ['readStream', fn ($test): string => placeMaterialPath($test->course, $test->file, '/download')],
    'a film' => ['path', fn ($test): string => placeFilmPath($test->film)],
]);

test('a film behind a link in its place is not missing', function () {
    $film = OtherDisk::root().'/'.$this->film->path;
    rename($film, dirname($film).'/moved.mp4');
    symlink(dirname($film).'/moved.mp4', $film);

    $this->get(placeFilmPath($this->film), ['Accept' => 'application/json'])->assertStatus(503)->assertJsonPath('metadata.reason', 'storage_unavailable');
});

test('a disk that comes back between two looks does not make a file missing', function () {
    OtherDisk::goAway();
    // The first look is at the empty folder. The disk is mounted when the application asks for the place the next time
    $isLooking = false;
    placeWhile('exists', static function () use (&$isLooking): void {
        $isLooking = true;
    });
    app()->instance('config', new class(config()->all(), static function () use (&$isLooking): void {
        if ($isLooking && is_dir(OtherDisk::root().'.away')) {
            OtherDisk::comeBack();
        }
    }) extends Repository
    {
        public function __construct(array $all, private readonly Closure $then)
        {
            parent::__construct($all);
        }

        #[Override]
        public function get($key, $default = null)
        {
            if ($key === 'filesystems.added_places') {
                ($this->then)();
            }

            return parent::get($key, $default);
        }
    });

    expect(fn () => FilePlaces::find('disk2', (string) $this->file->path))->toThrow(StorageUnavailableException::class);
});

test('a file that its writer cannot take back is in the log, and it has a line', function () {
    // The disk does not take the whole file, says that the part is gone, and it is still there
    Storage::set('disk2', $disk = Mockery::mock(Storage::disk('disk2'))->makePartial());
    $disk->shouldReceive('size')->andReturn(1);
    $disk->shouldReceive('delete')->andReturnTrue();
    $path = "films/{$this->c['community']->cuid}/half.mp4";
    $new = FilePlaces::forNew($this->c['community'], KnowiiFileKind::Films, $path);
    Log::spy();
    expect(fn () => $new->write('a film'))->toThrow(StorageUnavailableException::class);

    Log::shouldHaveReceived('error')->with('A file that no row names can still be at its place', ['place' => 'disk2', 'path' => $path])->once();
    expect(LooseFile::query()->stillThere()->sole()->path)->toBe($path);
});

test('a refused file that stays on a disk that left goes when the disk is back', function () {
    placeWhile('putFileAs', static fn () => OtherDisk::goAway());
    $before = OtherDisk::everythingIn(OtherDisk::root());

    $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])->assertStatus(503);

    OtherDisk::comeBack();
    $stays = array_values(array_filter(array_keys(array_diff_key(OtherDisk::everythingIn(OtherDisk::root()), $before)), static fn (string $path): bool => str_ends_with($path, '.pdf')));
    expect($stays)->toHaveCount(1)->and(LooseFile::query()->stillThere()->sole()->path)->toBe(dirname($stays[0]).'/');

    $this->travel(2)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    expect(OtherDisk::everythingIn(OtherDisk::root()))->toEqual($before);
});

test('a file is stored when the disk itself says that it has it', function () {
    // Everything but the last question is right
    placeWhile('size', fn () => array_map(unlink(...), array_diff(glob(OtherDisk::root().'/course-materials/'.$this->c['community']->cuid.'/*/*') ?: [], [OtherDisk::root().'/'.$this->file->path])));
    $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])
        ->assertStatus(503)->assertJsonPath('message', StorageUnavailableException::CANNOT_STORE);
    expect(CourseMaterial::query()->count())->toBe(2)->and(PlaceFolder::of('disk2')->keep((string) $this->file->path, true))->toBeTrue()->and(PlaceFolder::of('disk2')->keep('nothing', true))->toBeFalse();

    // The system opens and reads this file, and refuses to keep it on a disk
    config()->set('filesystems.disks.disk2.root', '/proc/self');
    expect(PlaceFolder::of('disk2')->gives('status'))->toBeTrue()->and(PlaceFolder::of('disk2')->keep('status', true))->toBeFalse();
});

test('a film whose disk goes away after its last byte is not stored', function () {
    placeWhile('size', static fn () => OtherDisk::goAway());
    $new = FilePlaces::forNew($this->c['community'], KnowiiFileKind::Films, "films/{$this->c['community']->cuid}/new1.mp4");

    expect(fn () => $new->write('a film'))->toThrow(StorageUnavailableException::class)->and(OtherDisk::comeBack())->toBe([]);
});

test('a file is not missing, and a delete is not done, when the disk goes away in between', function () {
    placeWhile('exists', static fn () => OtherDisk::goAway());
    expect(fn () => FilePlaces::find('disk2', (string) $this->file->path))->toThrow(StorageUnavailableException::class);
    OtherDisk::comeBack();

    placeWhile('directories', static fn () => OtherDisk::goAway());
    expect(fn () => FilePlaces::folders('disk2', 'course-materials'))->toThrow(StorageUnavailableException::class);
    OtherDisk::comeBack();

    // The files of a folder go first, then the disk leaves: nobody knows, so the answer is no "it is gone"
    foreach (['delete' => (string) $this->film->path, 'deleteDirectory' => dirname((string) $this->file->path).'/'] as $method => $path) {
        placeWhile($method, static fn () => OtherDisk::goAway());
        expect(FilePlaces::take('disk2', [$path])[$path])->toBeString();
        OtherDisk::comeBack();
        expect(OtherDisk::root().'/'.$this->film->path)->toBeFile();
    }
});

test('a list whose disk goes away after its first file is no list', function () {
    $list = FilePlaces::files('disk2', 'films');
    expect($list->valid())->toBeTrue();
    OtherDisk::goAway();

    expect(fn () => iterator_to_array($list))->toThrow(StorageUnavailableException::class);
});

test('a full disk takes no file and keeps no part of it, and its other files open and go', function () {
    $before = OtherDisk::everythingIn(OtherDisk::root());
    $file = StorageFiles::pdf(300);
    Log::spy();

    // The system itself refuses the bytes after the first 100 KB, and the part stays: as a disk without space
    pcntl_signal(SIGXFSZ, SIG_IGN);
    ['soft filesize' => $soft, 'hard filesize' => $hard] = posix_getrlimit();
    [$soft, $hard] = array_map(static fn (int|string $limit): int => is_int($limit) ? $limit : POSIX_RLIMIT_INFINITY, [$soft, $hard]);
    posix_setrlimit(POSIX_RLIMIT_FSIZE, 100 * 1024, $hard);
    try {
        expect(@file_put_contents(OtherDisk::folder().'/probe', str_repeat('0', 300 * 1024)))->toBeLessThan(300 * 1024);
        unlink(OtherDisk::folder().'/probe');
        $answer = $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => $file], ['Accept' => 'application/json']);
        $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => $file], ['Accept' => 'application/json'])->assertStatus(503);
    } finally {
        posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard);
    }

    $answer->assertStatus(503)->assertJsonPath('message', StorageUnavailableException::CANNOT_STORE);
    // The place is open, so only the log can say it: once in an hour, and not once for each file
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'A place did not take or give a file' && $context['place'] === 'disk2' && $context['problem'] !== '')->once();
    expect(CourseMaterial::query()->count())->toBe(2)->and(OtherDisk::everythingIn(OtherDisk::root()))->toBe($before);
    $this->get(placeMaterialPath($this->course, $this->file, '/download'))->assertOk();
    $this->deleteJson(placeMaterialPath($this->course, $this->file))->assertNoContent();
    expect(OtherDisk::root().'/'.$this->file->path)->not->toBeFile();
});

test('a reason is new once an hour, whatever file it is about', function () {
    expect(PlaceState::isNew('disk2', 'Unable to write a/b.pdf: no space'))->toBeTrue()->and(PlaceState::isNew('disk2', 'Unable to write c/d.pdf: no space'))->toBeFalse()
        ->and(PlaceState::isNew('disk2', 'Unable to write a/b.pdf: an error of the disk'))->toBeTrue()->and(PlaceState::isNew('disk3', 'Unable to write a/b.pdf: no space'))->toBeTrue();
    $this->travel(61)->minutes();
    expect(PlaceState::isNew('disk2', 'Unable to write c/d.pdf: no space'))->toBeTrue();
});

test('a place where no folder can be made refuses the file, and gives and deletes the others', function () {
    $file = OtherDisk::root().'/course-materials/'.$this->c['community']->cuid;
    rename($file, $file.'.moved');
    file_put_contents($file, 'a file where the folder of the community would be');

    $this->post(placeMaterialPath($this->course), ['kind' => 'file', 'title' => 'New', 'file' => StorageFiles::pdf()], ['Accept' => 'application/json'])->assertStatus(503);
    expect(CourseMaterial::query()->count())->toBe(2);
    $this->get(placeFilmPath($this->film))->assertOk();
    expect(FilePlaces::take('disk2', [(string) $this->film->path]))->toBe([$this->film->path => null])->and(OtherDisk::root().'/'.$this->film->path)->not->toBeFile();
});
