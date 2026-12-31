<?php

use App\Contracts\Files\ChecksPlaces;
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
    File::deleteDirectory(storage_path('app/framework-test'));
});

test('a place is a disk of its own, and a folder on the disk of the server is not', function () {
    expect(PlaceFolder::of('disk2')->isADiskOfItsOwn())->toBeTrue();

    $folder = OtherDisk::onTheServer('disk3');
    config()->set('filesystems.disks.disk3', ['driver' => 'local', 'root' => $folder]);
    expect(PlaceFolder::of('disk3')->isADiskOfItsOwn())->toBeFalse()
        // The disk is there, and it is mounted one level above the place
        ->and(PlaceFolder::of('disk3')->problem())->toBeNull();

    // An operator moved the images to the other disk with a link: a place on that disk shares it
    config()->set('filesystems.disks.public.root', $this->outside);
    expect(PlaceFolder::of('disk2')->isADiskOfItsOwn())->toBeFalse()->and(PlaceFolder::of('nowhere'))->toBeNull();
});

test('each folder of the instance is on the disk of the server, also when they are on three', function (string $folder) {
    // The place is a plain folder. Only this folder of the instance is on the same disk
    $place = OtherDisk::onTheServer('disk3');
    config()->set('filesystems.disks.disk3', ['driver' => 'local', 'root' => $place]);
    foreach (['public', 'local', 'replays'] as $disk) {
        config()->set("filesystems.disks.{$disk}.root", $this->outside);
    }
    $storage = OtherDisk::folder().'/storage';
    File::ensureDirectoryExists($storage.'/app');
    File::ensureDirectoryExists($storage.'/places');
    [$before, $application] = [storage_path(), base_path()];
    app()->useStoragePath($storage);
    app()->setBasePath(OtherDisk::folder());
    try {
        expect(PlaceFolder::of('disk3')->isADiskOfItsOwn())->toBeTrue();
        if ($folder === 'the application') {
            app()->setBasePath($application);
        } else {
            rmdir($storage.'/'.$folder);
            symlink($place, $storage.'/'.$folder);
        }
        expect(PlaceFolder::of('disk3')->isADiskOfItsOwn())->toBeFalse();
    } finally {
        app()->setBasePath($application);
        app()->useStoragePath($before);
    }
})->with(['the application', 'app', 'places']);

test('a wrong new place never closes the right one', function () {
    mkdir($this->root.'/films');
    config()->set('filesystems.added_places.disk3', ['holds' => 'private-files', 'problem' => null]);
    config()->set('filesystems.disks.disk3', ['driver' => 'local', 'root' => OtherDisk::root('disk3')]);
    symlink($this->root.'/films', OtherDisk::root('disk3'));
    expect(PlaceState::of('disk3')->problem)->toContain('leads into the place "disk2".')->and(PlaceState::of('disk2')->problem)->toBeNull();

    // The same folder under two names: the mark says whose it is
    unlink(OtherDisk::root('disk3'));
    symlink($this->root, OtherDisk::root('disk3'));
    expect(PlaceState::of('disk3')->writes)->toBeFalse()->and(PlaceState::of('disk2')->problem)->toBeNull();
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
        config()->set('filesystems.added_places.disk3', ['holds' => 'private-files', 'problem' => null]);

        return OtherDisk::root('disk3').'/films';
    }, 'leads into the place "disk3"'],
]);

test('a link in a place that leads out of it gives no file, takes none and loses none', function (string $link, string $path) {
    $full = $this->root.'/'.$link;
    File::ensureDirectoryExists(dirname($full));
    symlink($this->outside.(str_ends_with($link, '.pdf') ? '/lesson/secret.pdf' : ''), $full);
    $before = OtherDisk::everythingIn($this->outside);

    expect(fn () => FilePlaces::find('disk2', $path))->toThrow(StorageUnavailableException::class)
        ->and(FilePlaces::pathOnThisServer('disk2', $path))->toBeNull()
        ->and(FilePlaces::whyNot('disk2', $path))->toContain('leads out of the place')
        ->and(placeTake('disk2', $path))->toContain('leads out of the place')
        // The folder of an item goes with the links that are in it, and never with what they lead to
        ->and(placeTake('disk2', dirname($path).'/') === null)->toBe(! is_link($this->root.'/course-materials/c2'))
        ->and(OtherDisk::everythingIn($this->outside))->toBe($before);
    // No list of what is outside. The lists above it leave the link out, and they still give the rest
    if (is_link($this->root.'/course-materials/c2')) {
        expect(fn () => FilePlaces::folders('disk2', 'course-materials/c2'))->toThrow(StorageUnavailableException::class);
    }
    $files = array_map(static fn ($file): string => $file->path(), iterator_to_array(FilePlaces::files('disk2', 'course-materials'), false));
    expect($files)->toBe(['course-materials/c1/m1/a.pdf']);
})->with([
    'a folder of a community' => ['course-materials/c2', 'course-materials/c2/lesson/secret.pdf'],
    'a file' => ['course-materials/c1/m2/secret.pdf', 'course-materials/c1/m2/secret.pdf'],
]);

test('a delete of a folder never goes into a link that is in it', function () {
    symlink($this->outside, $this->root.'/course-materials/c1/m1/more');
    $before = OtherDisk::everythingIn($this->outside);

    expect(placeTake('disk2', 'course-materials/c1/m1/'))->toBeNull()->and(is_dir($this->root.'/course-materials/c1/m1'))->toBeFalse()
        ->and(OtherDisk::everythingIn($this->outside))->toBe($before)->not->toBe([]);
});

test('a folder that nobody can read, and a link to nothing, do not say that a file is missing', function () {
    $folder = PlaceFolder::of('disk2');
    expect($folder->isWithout('course-materials/c1/m1/b.pdf'))->toBeTrue()->and($folder->isWithout('films/c1/a.mp4'))->toBeTrue()
        ->and($folder->isWithout('course-materials/c1/m1/a.pdf'))->toBeFalse();

    symlink($this->outside.'/nothing', $this->root.'/course-materials/c1/m1/b.pdf');
    expect($folder->isWithout('course-materials/c1/m1/b.pdf'))->toBeFalse()
        ->and(fn () => FilePlaces::find('disk2', 'course-materials/c1/m1/b.pdf'))->toThrow(StorageUnavailableException::class)
        // A new file would go where the link leads
        ->and(FilePlaces::whyNot('disk2', 'course-materials/c1/m1/b.pdf'))->toContain('leads out of the place');

    chmod($this->root.'/course-materials/c1', 0);
    expect($folder->isWithout('course-materials/c1/m1/a.pdf'))->toBeFalse()
        ->and(fn () => FilePlaces::find('disk2', 'course-materials/c1/m1/a.pdf'))->toThrow(StorageUnavailableException::class)
        ->and(placeTake('disk2', 'course-materials/c1/m1/'))->toBeString()
        ->and(fn () => iterator_to_array(FilePlaces::files('disk2', 'course-materials')))->toThrow(StorageUnavailableException::class)
        // The folder is there, or nobody knows it: no empty list
        ->and(fn () => FilePlaces::folders('disk2', 'course-materials/c1'))->toThrow(StorageUnavailableException::class)
        ->and(fn () => FilePlaces::folders('disk2', 'course-materials/c1/m1'))->toThrow(StorageUnavailableException::class)
        ->and(FilePlaces::folders('disk2', 'films'))->toBe([]);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can read each folder');

test('what another program deleted is missing at once', function () {
    $link = $this->root.'/course-materials/c1/m1/link.pdf';
    symlink($this->outside.'/nothing', $link);
    $folder = PlaceFolder::of('disk2');
    // PHP keeps its last answer about a link, and it does not see what another program does after it. The program starts to work at the end
    // of its input, and pclose() waits for its end
    $program = popen('read end; rm '.escapeshellarg($link), 'w');
    $isThere = is_link($link);
    pclose($program);
    $isOld = is_link($link);
    $isWithout = $folder->isWithout('course-materials/c1/m1/link.pdf');

    expect([$isThere, $isOld, $isWithout])->toBe([true, true, true]);
});

test('opening a place makes no folder', function () {
    OtherDisk::goAway();
    rmdir(OtherDisk::root());
    PlaceState::of('disk2');
    FilePlaces::pathOnThisServer('disk2', 'films');
    placeTake('disk2', 'films/c1/');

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
    $line = static fn (string $message, array $context): bool => $message === 'A place of files is closed' && $context['from'] === gethostname();
    Log::shouldHaveReceived('error')->withArgs($line)->once();
    $this->travel(61)->minutes();
    FilePlaces::whyNot('disk2', 'films/c1/a.mp4');
    Log::shouldHaveReceived('error')->withArgs($line)->twice();
    $row = StoragePlace::query()->where('name', 'disk2')->sole();
    expect($row->problem)->toContain('its folder has no mark')->and($row->problem_from)->toBe(gethostname());

    // The disk is back here. The other container still sees the empty folder
    OtherDisk::comeBack();
    $row->update(['problem_from' => 'container-3f2a']);
    expect(StorageCheck::problem())->toContain('container-3f2a found another state')->toContain('php artisan storage:check disk2');
    $this->travel(25)->hours();
    expect((string) StorageCheck::problem())->not->toContain('container-3f2a');
});

test('after a check that found the place right, a server that still sees another folder says it again', function () {
    $row = StoragePlace::query()->where('name', 'disk2')->sole();
    OtherDisk::goAway();
    FilePlaces::whyNot('disk2', 'films/c1/a.mp4');
    OtherDisk::comeBack();
    expect(app(ChecksPlaces::class)->check('disk2')['problem'])->toBeNull()->and($row->fresh()->problem)->toBeNull();

    OtherDisk::goAway();
    FilePlaces::whyNot('disk2', 'films/c1/a.mp4');
    expect($row->fresh()->problem)->toContain('its folder has no mark');
});

test('two containers with two folders under one name: the wrong one changes nothing', function () {
    $wrong = OtherDisk::folder().'/wrong';
    mkdir($wrong);
    $before = OtherDisk::everythingIn($this->root);
    config()->set('filesystems.disks.disk2.root', $wrong);
    Storage::forgetDisk('disk2');

    expect(FilePlaces::whyNot('disk2', 'films/c1/a.mp4'))->toContain('its folder has no mark')->and(placeTake('disk2', 'course-materials/c1/m1/'))->toBeString()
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

test('the settings of an operator reach the application, with and without a stored configuration', function () {
    $env = ['STORAGE_PLACES' => 'disk2,Bad', 'STORAGE_DISK2_TYPE' => 'local', 'STORAGE_COURSE_FILES' => 'disk2', 'STORAGE_FILMS' => 'disk2', 'STORAGE_IMAGES' => 'pictures', 'APP_CONFIG_CACHE' => OtherDisk::folder().'/config.php'];
    $run = static fn (string ...$command): string => Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', ...$command])->throw()->output();
    $code = 'echo json_encode(array_intersect_key(config("filesystems"), array_flip(["added_places", "place_problems", "places", "places_of_new_communities"])) + ["disk" => config("filesystems.disks.disk2")]);';

    $fresh = json_decode($run('tinker', '--execute='.$code), true);
    expect($fresh)->toMatchArray([
        'added_places' => ['disk2' => ['holds' => 'private-files', 'problem' => null]],
        'places' => ['public' => ['images', 'pictures'], 'local' => ['course_files'], 'replays' => ['films'], 'disk2' => ['course_files', 'films']],
        'places_of_new_communities' => ['course_files' => 'disk2', 'films' => 'disk2', 'images' => 'pictures'],
    ])->and($fresh['place_problems'])->toHaveCount(1)->and($fresh['place_problems'][0])->toContain('"Bad"')
        ->and($fresh['disk'])->toMatchArray(['driver' => 'local', 'root' => base_path('storage/places/disk2')]);
    $run('config:cache');
    expect(json_decode($run('tinker', '--execute='.$code), true))->toBe($fresh);
});
