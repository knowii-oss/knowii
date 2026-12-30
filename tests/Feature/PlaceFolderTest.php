<?php

use App\Exceptions\StorageUnavailableException;
use App\Models\StoragePlace;
use App\Support\Files\FilePlaces;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlaceState;
use App\Support\Files\StorageCheck;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\OtherDisk;

/*
 * The facts of the folder of an added place (#1943, ADR 0100), on a real second disk: is it a disk of its own, does a path stay in it, and
 * is a file surely not there
 */

beforeEach(function () {
    $this->root = OtherDisk::open();
    $this->outside = OtherDisk::folder().'/outside';
    File::ensureDirectoryExists($this->outside.'/lesson');
    file_put_contents($this->outside.'/lesson/secret.pdf', 'not of this place');
    File::ensureDirectoryExists($this->root.'/course-materials/c1/m1');
    file_put_contents($this->root.'/course-materials/c1/m1/a.pdf', 'of this place');
});

afterEach(function () {
    OtherDisk::clean();
    File::deleteDirectory(storage_path('framework/testing/places'));
});

test('a place is a disk of its own, and a folder on the disk of the server is not', function () {
    expect(PlaceFolder::of('disk2')->isADiskOfItsOwn())->toBeTrue();

    $folder = storage_path('framework/testing/places/disk3');
    File::ensureDirectoryExists($folder);
    config()->set('filesystems.disks.disk3', ['driver' => 'local', 'root' => $folder]);
    expect(PlaceFolder::of('disk3')->isADiskOfItsOwn())->toBeFalse()
        // The disk is there, and it is mounted one level above the place
        ->and(PlaceFolder::of('disk3')->problem())->toBeNull();

    // An operator moved the images to the other disk with a link: a place on that disk shares it
    config()->set('filesystems.disks.public.root', $this->outside);
    expect(PlaceFolder::of('disk2')->isADiskOfItsOwn())->toBeFalse()->and(PlaceFolder::of('nowhere'))->toBeNull();
});

test('a folder that leads to the files of the instance, or to another place, is no place', function (Closure $to, string $words) {
    $target = $to->call($this);
    File::ensureDirectoryExists($target);
    File::deleteDirectory($this->root);
    symlink($target, $this->root);

    expect(PlaceFolder::of('disk2')->problem())->toContain($words)->and(PlaceState::of('disk2'))->opens->toBeFalse()->writes->toBeFalse()->knows->toBeFalse();
})->with([
    'the images' => [fn () => config('filesystems.disks.public.root'), 'leads to'],
    'the folder of the application' => [fn () => storage_path('app/framework-test'), 'leads to the folder storage/app'],
    'what the web server sends' => [fn () => public_path(), 'leads to the folder that the web server sends'],
    'a folder above it' => [fn () => dirname(public_path()), 'leads to'],
    'another added place' => [function () {
        config()->set('filesystems.disks.disk3', ['driver' => 'local', 'root' => OtherDisk::root('disk3')]);
        config()->set('filesystems.places.disk3', ['films']);

        return OtherDisk::root('disk3');
    }, 'leads to the place "disk3"'],
]);

test('a link in a place that leads out of it gives no file, takes none and loses none', function (string $link, string $path) {
    $full = $this->root.'/'.$link;
    File::ensureDirectoryExists(dirname($full));
    symlink($this->outside.(str_ends_with($link, '.pdf') ? '/lesson/secret.pdf' : ''), $full);
    $before = OtherDisk::everythingIn($this->outside);

    expect(fn () => FilePlaces::find('disk2', $path))->toThrow(StorageUnavailableException::class)
        ->and(FilePlaces::pathOnThisServer('disk2', $path))->toBeNull()
        ->and(FilePlaces::whyNot('disk2', $path))->toContain('leads out of the place')
        ->and(FilePlaces::deleteFiles('disk2', [$path]))->toBeFalse()
        // The folder of an item goes with the links that are in it, and never with what they lead to
        ->and(FilePlaces::deleteFolderOn('disk2', dirname($path)))->toBe(! is_link($this->root.'/course-materials/c2'))
        ->and(OtherDisk::everythingIn($this->outside))->toBe($before);
    // The lists leave the link out, and they still give the rest
    $files = array_map(static fn ($file): string => $file->path(), iterator_to_array(FilePlaces::files('disk2', 'course-materials'), false));
    expect($files)->toBe(['course-materials/c1/m1/a.pdf']);
})->with([
    'a folder of a community' => ['course-materials/c2', 'course-materials/c2/lesson/secret.pdf'],
    'a file' => ['course-materials/c1/m2/secret.pdf', 'course-materials/c1/m2/secret.pdf'],
]);

test('a delete of a folder never goes into a link that is in it', function () {
    symlink($this->outside, $this->root.'/course-materials/c1/m1/more');
    $before = OtherDisk::everythingIn($this->outside);

    expect(FilePlaces::deleteFolderOn('disk2', 'course-materials/c1/m1'))->toBeTrue()->and(is_dir($this->root.'/course-materials/c1/m1'))->toBeFalse()
        ->and(OtherDisk::everythingIn($this->outside))->toBe($before)->not->toBe([]);
});

test('a folder that nobody can read, and a link to nothing, do not say that a file is missing', function () {
    $folder = PlaceFolder::of('disk2');
    expect($folder->isWithout('course-materials/c1/m1/b.pdf'))->toBeTrue()->and($folder->isWithout('films/c1/a.mp4'))->toBeTrue()
        ->and($folder->isWithout('course-materials/c1/m1/a.pdf'))->toBeFalse();

    symlink($this->outside.'/nothing', $this->root.'/course-materials/c1/m1/b.pdf');
    expect($folder->isWithout('course-materials/c1/m1/b.pdf'))->toBeFalse()
        ->and(fn () => FilePlaces::find('disk2', 'course-materials/c1/m1/b.pdf'))->toThrow(StorageUnavailableException::class);

    chmod($this->root.'/course-materials/c1', 0);
    expect($folder->isWithout('course-materials/c1/m1/a.pdf'))->toBeFalse()
        ->and(fn () => FilePlaces::find('disk2', 'course-materials/c1/m1/a.pdf'))->toThrow(StorageUnavailableException::class)
        ->and(FilePlaces::deleteFolderOn('disk2', 'course-materials/c1/m1'))->toBeFalse()
        ->and(fn () => iterator_to_array(FilePlaces::files('disk2', 'course-materials')))->toThrow(StorageUnavailableException::class);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can read each folder');

test('opening a place makes no folder', function () {
    OtherDisk::goAway();
    rmdir(OtherDisk::root());
    PlaceState::of('disk2');
    FilePlaces::pathOnThisServer('disk2', 'films');
    FilePlaces::deleteFolder('films/c1', 'disk2');

    expect(is_dir(OtherDisk::root()))->toBeFalse();
});

test('a mark is made once, and another one takes its place only when it is whole', function () {
    $folder = $this->outside;
    expect(PlaceMark::make($folder, 'one'))->toBeTrue()->and(PlaceMark::make($folder, 'two'))->toBeFalse()->and(PlaceMark::read($folder)->is('one'))->toBeTrue()
        ->and(PlaceMark::read($folder)->isOfThisInstance())->toBeTrue()->and(decoct(fileperms($folder.'/'.PlaceMark::FILE) & 0777))->toBe('644');

    // The disk refuses the new one: the old one stays
    symlink('/dev/full', $folder.'/'.PlaceMark::FILE.'.new');
    expect(PlaceMark::replace($folder, 'two'))->toBeFalse()->and(PlaceMark::read($folder)->is('one'))->toBeTrue()->and(File::files($folder, true))->toHaveCount(1);

    expect(PlaceMark::replace($folder, 'two'))->toBeTrue()->and(PlaceMark::read($folder)->is('two'))->toBeTrue()->and(PlaceMark::read($folder)->is('one'))->toBeFalse()
        ->and(File::files($folder, true))->toHaveCount(1);

    // The address is the one of the instance, however an operator writes it
    config()->set('app.url', mb_strtoupper(config()->string('app.url')).'/');
    expect(PlaceMark::read($folder)->isOfThisInstance())->toBeTrue();
});

test('a container that sees another folder says it once an hour, and the health check of another one shows it for a day', function () {
    Log::spy();
    OtherDisk::goAway();
    foreach (range(1, 3) as $ignored) {
        FilePlaces::whyNot('disk2', 'films/c1/a.mp4');
    }
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'A place of files is closed' && $context['from'] === gethostname())->once();
    $row = StoragePlace::query()->where('name', 'disk2')->sole();
    expect($row->problem)->toContain('its folder has no mark')->and($row->problem_from)->toBe(gethostname());

    // The disk is back here. The other container still sees the empty folder
    OtherDisk::comeBack();
    $row->update(['problem_from' => 'container-3f2a']);
    expect(StorageCheck::problem())->toContain('container-3f2a found another state')->toContain('php artisan storage:check disk2');
    $this->travel(25)->hours();
    expect((string) StorageCheck::problem())->not->toContain('container-3f2a');
});

test('two containers with two folders under one name: the wrong one changes nothing', function () {
    $wrong = OtherDisk::folder().'/wrong';
    mkdir($wrong);
    $before = OtherDisk::everythingIn($this->root);
    config()->set('filesystems.disks.disk2.root', $wrong);
    Storage::forgetDisk('disk2');

    expect(FilePlaces::whyNot('disk2', 'films/c1/a.mp4'))->toContain('its folder has no mark')->and(FilePlaces::deleteFolderOn('disk2', 'course-materials/c1/m1'))->toBeFalse()
        ->and(OtherDisk::everythingIn($wrong))->toBe([])->and(OtherDisk::everythingIn($this->root))->toBe($before);

    config()->set('filesystems.disks.disk2.root', $this->root);
    Storage::forgetDisk('disk2');
    expect(FilePlaces::whyNot('disk2', 'films/c1/a.mp4'))->toBeNull();
});

test('a wrong setting never stops the start, with and without a stored configuration', function (string $places, string $type) {
    $cache = OtherDisk::folder().'/config.php';
    $env = ['STORAGE_PLACES' => $places, 'STORAGE_DISK2_TYPE' => $type, 'STORAGE_DISK2_HOLDS' => 'nothing', 'APP_CONFIG_CACHE' => $cache];
    $show = static fn (): string => Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', 'config:show', 'filesystems.added_places'])->throw()->output();

    $fresh = $show();
    Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', 'config:cache'])->throw();
    expect($cache)->toBeFile()->and($show())->toBe($fresh);
})->with([['disk2,,disk2, Disk 3,public', 'nfs'], ['true', 'false'], ['disk2', '']]);
