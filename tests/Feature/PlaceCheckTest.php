<?php

use App\Actions\Files\CheckPlace;
use App\Actions\Files\ListPlaces;
use App\Contracts\Files\ChecksPlaces;
use App\Contracts\Files\ListsPlaces;
use App\Enums\KnowiiSpaceType;
use App\Models\StoragePlace;
use App\Support\AdvisoryLocks;
use App\Support\ByteSizes;
use App\Support\Files\FilePlaces;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlaceTrial;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * `storage:check` (#1943, ADR 0100) on a real second disk: a place opens when everything works, and a check that stops leaves nothing. The
 * large file is a small one here
 */

beforeEach(function () {
    app()->instance(ChecksPlaces::class, new CheckPlace(64 * 1024));
    OtherDisk::settings();
    $this->root = OtherDisk::root();
    $this->check = fn (bool $take = false): ?string => app(ChecksPlaces::class)->check('disk2', $take)['problem'];
});

afterEach(fn () => OtherDisk::clean());

test('the first check opens a place, and the next ones change nothing', function () {
    $this->artisan('storage:check', ['place' => 'disk2'])->expectsOutputToContain('The place "disk2" is open: ')->expectsOutputToContain('Next: STORAGE_COURSE_FILES=disk2')->assertSuccessful();

    $row = StoragePlace::query()->sole();
    expect($row->only('name', 'holds', 'problem'))->toBe(['name' => 'disk2', 'holds' => 'private-files', 'problem' => null])
        ->and(PlaceMark::read($this->root)->is($row->mark))->toBeTrue()->and(array_keys(OtherDisk::everythingIn($this->root)))->toBe([PlaceMark::FILE])
        ->and(FilePlaces::whyNot('disk2', 'films/a/b.mp4'))->toBeNull();

    $this->travel(1)->hours();
    $row->update(['problem' => 'a problem of yesterday', 'problem_at' => now(), 'problem_from' => 'container-1']);
    $this->artisan('storage:check', ['place' => 'disk2'])->doesntExpectOutputToContain('Next: ')->assertSuccessful();
    expect($row->fresh()->only('mark', 'problem', 'problem_at', 'problem_from'))->toBe(['mark' => $row->mark, 'problem' => null, 'problem_at' => null, 'problem_from' => null])
        ->and($row->fresh()->opened_at->equalTo($row->opened_at))->toBeTrue();
});

test('what is no place says why, and nothing is written', function (string $name, Closure $make, string $words) {
    $make->call($this);

    $this->artisan('storage:check', ['place' => $name])->expectsOutputToContain($words)->assertFailed();
    expect(StoragePlace::query()->count())->toBe(0)->and(OtherDisk::everythingIn($this->root))->toBe([]);
})->with([
    'an unknown name' => ['disk9', fn () => null, 'The place "disk9" is not in the settings. STORAGE_PLACES has: disk2.'],
    'a place of today' => ['public', fn () => null, 'The place "public" is one of the places that each instance has'],
    'a wrong setting' => ['disk2', fn () => OtherDisk::settings(['STORAGE_DISK2_TYPE' => 'nfs']), 'STORAGE_DISK2_TYPE is "nfs"'],
    'no folder' => ['disk2', fn () => rmdir($this->root), 'is not there. Is its disk mounted? With Docker, KNOWII_PLACES_DIR in .env is the whole path of the folder above the disk'],
]);

test('a folder on the disk of the server is refused, also when the operator takes it', function (bool $take) {
    $folder = OtherDisk::onTheServer();
    config()->set('filesystems.disks.disk2.root', $folder);
    if ($take) {
        PlaceMark::make($folder, 'of a backup');
    }
    $before = OtherDisk::everythingIn($folder);

    expect(($this->check)($take))->toContain('is not a disk of its own')->toContain("must be mounted at the folder of the place itself ({$folder}), not above it")
        ->and(OtherDisk::everythingIn($folder))->toBe($before)->and(StoragePlace::query()->count())->toBe(0);
})->with([false, true]);

test('a server with one disk goes on with the files of a backup and their mark, and says it', function () {
    ($this->check)();
    $folder = OtherDisk::onTheServer();
    File::copyDirectory($this->root, $folder);
    config()->set('filesystems.disks.disk2.root', $folder);

    $this->artisan('storage:check', ['place' => 'disk2'])->expectsOutputToContain('is open, and it is on the disk of the server')->assertSuccessful();
});

test('a user who cannot write reads the command for the server', function () {
    chmod($this->root, 0555);

    expect(($this->check)())->toContain('no folder can be made there (Permission denied)')->toContain('sudo chown '.posix_geteuid().':'.posix_getegid())
        ->and(StoragePlace::query()->count())->toBe(0)->and(OtherDisk::everythingIn($this->root))->toBe([]);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can write in each folder');

test('a disk that does not take the large file is not opened, and keeps no file of the check', function () {
    pcntl_signal(SIGXFSZ, SIG_IGN);
    $hard = posix_getrlimit()['hard filesize'];
    $hard = is_int($hard) ? $hard : POSIX_RLIMIT_INFINITY;
    // The file is never read back in the memory of this test, so it can have its real size of 2 MB
    app()->instance(ChecksPlaces::class, new CheckPlace(2 * 1024 * 1024));
    posix_setrlimit(POSIX_RLIMIT_FSIZE, 1536 * 1024, $hard);
    try {
        $problem = ($this->check)();
    } finally {
        posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
    }

    expect($problem)->toContain('it did not take a file of 2 MB')->toContain(' free. Look at it with findmnt, df and dmesg.')
        ->and(OtherDisk::everythingIn($this->root))->toBe([])->and(StoragePlace::query()->count())->toBe(0);
});

test('a check takes away what an older one left, and never follows a link', function () {
    mkdir($this->root.'/'.PlaceTrial::FOLDER);
    file_put_contents($this->root.'/'.PlaceTrial::FOLDER.'/large', 'half');
    expect(($this->check)())->toBeNull()->and(array_keys(OtherDisk::everythingIn($this->root)))->toBe([PlaceMark::FILE]);

    $other = OtherDisk::folder().'/other';
    mkdir($other);
    file_put_contents($other.'/small', 'of somebody else');
    symlink($other, $this->root.'/'.PlaceTrial::FOLDER);
    expect(($this->check)())->toBeNull()->and($other.'/small')->toBeFile()->and(array_keys(OtherDisk::everythingIn($this->root)))->toBe([PlaceMark::FILE]);
});

test('a later check that fails keeps the place in the list, with its problem', function () {
    ($this->check)();
    $row = StoragePlace::query()->sole();
    DB::table('communities')->where('id', communityWithMembers()['community']->id)->update(['films_place' => 'disk2']);
    OtherDisk::goAway();

    expect(($this->check)())->toContain('has no mark')->and($row->fresh()->problem)->toContain('has no mark')->and($row->fresh()->problem_from)->toBe(gethostname())
        ->and($row->fresh()->mark)->toBe($row->mark)->and($row->fresh()->opened_at->equalTo($row->opened_at))->toBeTrue()->and(OtherDisk::everythingIn($this->root))->toBe([]);
});

test('an operator takes a folder after its number of files, and only with a yes', function (Closure $make) {
    ($this->check)();
    $c = communityWithMembers();
    DB::table('communities')->update(['course_files_place' => 'disk2']);
    $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);
    [$there, $gone] = [StorageFiles::material($c['owner'], $course), StorageFiles::material($c['owner'], $course)];
    unlink($this->root.'/'.$gone->path);
    $make->call($this);
    expect(FilePlaces::whyNot('disk2', (string) $there->path))->not->toBeNull()->and(($this->check)())->not->toBeNull();
    $before = OtherDisk::everythingIn($this->root);

    $question = 'Take this folder as the place "disk2"? The instance writes and deletes there from now on.';
    $this->artisan('storage:check', ['place' => 'disk2', '--take' => true])->expectsOutputToContain('The folder has 1 of the 2 files')->expectsConfirmation($question, 'no')->assertFailed();
    expect(OtherDisk::everythingIn($this->root))->toBe($before);

    $this->artisan('storage:check', ['place' => 'disk2', '--take' => true])->expectsConfirmation($question, 'yes')->assertSuccessful();
    expect(FilePlaces::whyNot('disk2', (string) $there->path))->toBeNull()->and(FilePlaces::find('disk2', (string) $there->path))->not->toBeNull()
        ->and(PlaceMark::read($this->root)->isOfThisInstance())->toBeTrue()->and(StoragePlace::query()->sole()->problem)->toBeNull();
})->with([
    'the database is older than the first check' => fn () => StoragePlace::query()->delete(),
    'the archive has no mark' => fn () => unlink($this->root.'/'.PlaceMark::FILE),
    'the mark is half a file' => fn () => file_put_contents($this->root.'/'.PlaceMark::FILE, '{"mark'),
    'the mark is another one' => fn () => PlaceMark::replace($this->root, 'another'),
    'the instance has a new address' => fn () => config()->set('app.url', 'https://new.example.org'),
]);

test('nobody takes the disk of another place, or a place of another group', function () {
    ($this->check)();
    OtherDisk::settings([], 'disk2', 'disk3');
    copy($this->root.'/'.PlaceMark::FILE, OtherDisk::root('disk3').'/'.PlaceMark::FILE);
    expect(app(ChecksPlaces::class)->check('disk3')['problem'])->toContain('--take')
        ->and(app(ChecksPlaces::class)->check('disk3', true)['problem'])->toContain('has the mark of the place "disk2"')->and(StoragePlace::query()->pluck('name')->all())->toBe(['disk2'])
        ->and(FilePlaces::whyNot('disk2', 'films/a/b.mp4'))->toBeNull();

    StoragePlace::query()->update(['holds' => 'images']);
    expect(($this->check)(true))->toContain('A group never changes');
});

test('a check that stops in its middle leaves no mark, and an old mark stays', function () {
    StoragePlace::creating(static fn () => throw new RuntimeException('the database is gone'));
    expect(fn () => ($this->check)())->toThrow(RuntimeException::class, 'the database is gone')->and(OtherDisk::everythingIn($this->root))->toBe([]);
    StoragePlace::flushEventListeners();

    // The disk does not take the new mark
    ($this->check)();
    config()->set('app.url', 'https://new.example.org');
    $before = OtherDisk::everythingIn($this->root);
    symlink('/dev/full', $this->root.'/'.PlaceMark::FILE.'.new');
    expect(($this->check)(true))->toContain('did not take the file with its mark')->and(OtherDisk::everythingIn($this->root))->toBe($before);
});

test('a second check at the same time waits for nobody, writes nothing, and calls no disk wrong', function () {
    ($this->check)();
    $before = [OtherDisk::everythingIn($this->root), StoragePlace::query()->sole()->getAttributes()];
    config(['database.connections.second_check' => config('database.connections.'.config('database.default'))]);
    $other = DB::connection('second_check');
    $other->select('select pg_advisory_lock(?, ?)', [AdvisoryLocks::PLACE_CHECK, 0]);
    try {
        expect(($this->check)())->toBe('Another check of a place runs. Start this one again when it is done.')->and(($this->check)(true))->toContain('Another check')
            ->and([OtherDisk::everythingIn($this->root), StoragePlace::query()->sole()->getAttributes()])->toBe($before);
    } finally {
        // Before the end of the connection: PostgreSQL frees the lock of a closed one a moment later
        $other->select('select pg_advisory_unlock(?, ?)', [AdvisoryLocks::PLACE_CHECK, 0]);
        DB::purge('second_check');
    }
    // A check that ends lets the next one run, also one that failed
    config()->set('app.url', 'https://new.example.org');
    expect(($this->check)())->toContain('only reads there');
    $other = DB::connection('second_check');
    expect($other->selectOne('select pg_try_advisory_lock(?, ?) as locked', [AdvisoryLocks::PLACE_CHECK, 0])->locked)->toBeTrue();
    DB::purge('second_check');
});

test('the trial says which step does not work, and keeps no file', function (string $at, Closure $break, string $words) {
    $folder = $this->root.'/'.PlaceTrial::FOLDER;
    $answer = PlaceTrial::run(PlaceFolder::of('disk2'), 1024 * 1024, static function (string $step) use ($at, $break, $folder): void {
        if ($step === $at) {
            $break($folder);
        }
    });

    expect($answer['problem'])->toContain($words);
    @unlink($folder.'/other');
    @rmdir($folder);
    expect(OtherDisk::everythingIn($this->root))->toBe([]);
})->with([
    'another byte comes back' => ['read', fn (string $folder) => file_put_contents($folder.'/large', 'x', FILE_APPEND), 'a file that was read back is not the one that was written'],
    'a file is not in the list' => ['list', fn (string $folder) => unlink($folder.'/small'), 'its list of files is not complete'],
    'a delete does not work' => ['delete', fn (string $folder) => touch($folder.'/other'), 'a file cannot be deleted there'],
]);

test('root does not check a disk for the user of the application', function () {
    app()->instance(ChecksPlaces::class, new CheckPlace(1024 * 1024, user: 0));

    expect(($this->check)())->toContain('Run this command as the user of the application, not as root')->toContain("sudo -u '#".fileowner(storage_path('app'))."' php artisan storage:check disk2")
        ->and(StoragePlace::query()->count())->toBe(0)->and(OtherDisk::everythingIn($this->root))->toBe([]);
})->skip(fn (): bool => fileowner(storage_path('app')) === 0, 'The user of the application is root here');

test('a name that nothing uses can have a new disk, and one that has a file cannot', function () {
    ($this->check)();
    $mark = StoragePlace::query()->sole()->mark;
    $c = communityWithMembers();
    DB::table('communities')->where('id', $c['community']->id)->update(['films_place' => 'disk2']);
    unlink($this->root.'/'.PlaceMark::FILE);
    expect(($this->check)())->toContain('its folder has no mark')->and(StoragePlace::query()->sole()->mark)->toBe($mark);

    DB::table('communities')->update(['films_place' => 'replays']);
    expect(($this->check)())->toBeNull()->and(StoragePlace::query()->sole()->mark)->not->toBe($mark)->and(PlaceMark::read($this->root)->is(StoragePlace::query()->sole()->mark))->toBeTrue();
});

test('one disk is one place, also with two folders', function () {
    ($this->check)();
    OtherDisk::settings([], 'disk2', 'disk3');

    expect(app(ChecksPlaces::class)->check('disk3')['problem'])->toBe('The place "disk3" is on the same disk as the place "disk2". One disk is one place.')
        ->and(OtherDisk::everythingIn(OtherDisk::root('disk3')))->toBe([])
        // The one that is open stays open, and a later check of it says nothing about the other name
        ->and(($this->check)())->toBeNull();
});

test('--take names the instance whose mark is in the folder, and nobody takes it without an answer', function () {
    PlaceMark::make($this->root, 'theirs');
    $theirs = str_replace(PlaceMark::here(), 'https://garden.example.org', (string) file_get_contents($this->root.'/'.PlaceMark::FILE));
    file_put_contents($this->root.'/'.PlaceMark::FILE, $theirs);
    $sentence = 'Its mark names https://garden.example.org, and this instance is '.PlaceMark::here().'.';

    expect(($this->check)())->toContain('that the database does not know. '.$sentence);
    StoragePlace::query()->create(['name' => 'disk2', 'holds' => 'private-files', 'mark' => 'ours', 'opened_at' => now()]);
    expect(($this->check)())->toContain('the mark of another place. '.$sentence);
    $this->artisan('storage:check', ['place' => 'disk2', '--take' => true])->expectsOutputToContain($sentence)->expectsConfirmation('Take this folder as the place "disk2"? The instance writes and deletes there from now on.', 'no')->assertFailed();
    expect(Artisan::call('storage:check', ['place' => 'disk2', '--take' => true, '--no-interaction' => true]))->toBe(1)->and(Artisan::output())->toContain('Nothing changed.');

    expect(file_get_contents($this->root.'/'.PlaceMark::FILE))->toBe($theirs)->and(StoragePlace::query()->sole()->mark)->toBe('ours');

    // Without a folder there is nothing to take, so there is no question
    rename($this->root, $this->root.'.away');
    $this->artisan('storage:check', ['place' => 'disk2', '--take' => true])->expectsOutputToContain('is not there. Is its disk mounted?')->assertFailed();
});

test('the list says what is at each place, what names it, and when it can go', function () {
    $this->artisan('storage:places')->expectsOutputToContain('is closed until its check: php artisan storage:check disk2')->assertSuccessful();
    ($this->check)();
    // The list changes nothing, also not the problem of a place that is away
    OtherDisk::goAway();
    [$row, $files] = [StoragePlace::query()->sole()->getAttributes(), OtherDisk::everythingIn(OtherDisk::folder())];
    $this->artisan('storage:places')->expectsOutputToContain('its folder has no mark')->assertSuccessful();
    expect(StoragePlace::query()->sole()->getAttributes())->toBe($row)->and(OtherDisk::everythingIn(OtherDisk::folder()))->toBe($files);
    OtherDisk::comeBack();
    $this->artisan('storage:places')->expectsOutputToContain('Nothing names the place "disk2": no file, no community and no setting for new communities. When storage:compare lists no file there, its name can go out of STORAGE_PLACES.')->assertSuccessful();

    $c = communityWithMembers();
    DB::table('communities')->where('id', $c['community']->id)->update(['course_files_place' => 'disk2']);
    StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course));
    $line = static fn (string $name): array => array_find(app(ListsPlaces::class)->list(), static fn (array $place): bool => $place['name'] === $name) ?? [];
    expect($line('disk2'))->toMatchArray(['isAdded' => true, 'state' => 'open', 'files' => 1, 'bytes' => 20 * 1024 + 9, 'communities' => 1, 'settings' => [], 'canGo' => false])->and($line('disk2')['freeBytes'])->toBeGreaterThan(0)
        ->and($line('local'))->toMatchArray(['isAdded' => false, 'state' => 'open', 'canGo' => false]);
    $this->artisan('storage:places')->expectsOutputToContain('1 community sends its new files of courses to another place than a new community does.')->assertSuccessful();

    // Each thing that names it keeps it: a row of a file, a community, a setting
    DB::table('communities')->update(['course_files_place' => 'local']);
    expect($line('disk2'))->toMatchArray(['files' => 1, 'communities' => 0, 'canGo' => false]);
    DB::table('course_materials')->delete();
    expect($line('disk2')['canGo'])->toBeTrue();
    DB::table('communities')->where('id', $c['community']->id)->update(['films_place' => 'disk2']);
    expect($line('disk2'))->toMatchArray(['files' => 0, 'communities' => 1, 'canGo' => false]);
    DB::table('communities')->update(['films_place' => 'replays']);
    config()->set('filesystems.places_of_new_communities', ['films' => 'disk2']);
    expect($line('disk2'))->toMatchArray(['settings' => ['STORAGE_FILMS'], 'canGo' => false]);

    $address = config('app.url');
    // Other programs write on these disks: the command shows one list, and the test reads the same one
    $table = function () use ($line): Closure {
        $places = new ListPlaces;
        $this->mock(ListsPlaces::class)->shouldReceive(['list' => $places->list(), 'communitiesElsewhere' => $places->communitiesElsewhere()]);

        return static function (string $name) use ($line): string {
            // A server that never had a film has no folder for them
            ['freeBytes' => $free, 'totalBytes' => $total] = $line($name);

            return $free === null || $total === null ? '' : ByteSizes::inWords($free).' of '.ByteSizes::inWords($total);
        };
    };
    // A new address of the instance: it only reads. A disk that is away: the free space of its folder is the one of the server
    config()->set('app.url', 'https://new.example.org');
    expect($line('disk2'))->toMatchArray(['state' => 'only reads'])->and($line('disk2')['freeBytes'])->toBeGreaterThan(0);
    OtherDisk::goAway();
    expect($line('disk2'))->toMatchArray(['state' => 'closed', 'freeBytes' => null, 'totalBytes' => null, 'settings' => ['STORAGE_FILMS']]);
    // A setting that sends nothing there is not in the line, and still keeps the name
    OtherDisk::settings(['STORAGE_DISK2_TYPE' => 'nfs']);
    config()->set('filesystems.places_of_new_communities', ['films' => 'disk2']);
    expect($line('disk2'))->toMatchArray(['settings' => [], 'canGo' => false]);

    // A place that left the settings while a community names it
    DB::table('communities')->where('id', $c['community']->id)->update(['films_place' => 'disk9']);
    expect($line('disk9'))->toMatchArray(['isAdded' => true, 'state' => 'closed', 'communities' => 1, 'canGo' => false]);
    $space = $table();
    $this->artisan('storage:places')->expectsTable(['Place', 'State', 'Files', 'Size', 'Space left', 'New files of'], [
        ['public', 'open', '0', '0 KB', $space('public'), '1 community'],
        ['local', 'open', '0', '0 KB', $space('local'), '1 community'],
        ['replays', 'open', '0', '0 KB', $space('replays'), ''],
        ['disk2', 'closed', '0', '0 KB', '', ''],
        ['disk9', 'closed', '0', '0 KB', '', '1 community'],
    ]);
    OtherDisk::comeBack();
    OtherDisk::settings();
    config()->set('app.url', $address);
    config()->set('filesystems.places_of_new_communities', ['course_files' => 'disk2', 'films' => 'disk2']);
    $space = $table();
    $this->artisan('storage:places')->expectsTable(['Place', 'State', 'Files', 'Size', 'Space left', 'New files of'], [
        ['public', 'open', '0', '0 KB', $space('public'), '1 community'],
        ['local', 'open', '0', '0 KB', $space('local'), '1 community'],
        ['replays', 'open', '0', '0 KB', $space('replays'), ''],
        ['disk2', 'open', '0', '0 KB', $space('disk2'), 'new ones (STORAGE_COURSE_FILES), new ones (STORAGE_FILMS)'],
        ['disk9', 'closed', '0', '0 KB', '', '1 community'],
    ])->assertSuccessful();
    // Its files are lost for nobody: the check says how to have them back. A name that nothing knows is a typing mistake
    $this->artisan('storage:check', ['place' => 'disk9'])->expectsOutputToContain('Write it in STORAGE_PLACES again: files are there.')->assertFailed();
    config()->set('filesystems.added_places', []);
    $this->artisan('storage:check', ['place' => 'disk8'])->expectsOutputToContain('The place "disk8" is not in the settings. STORAGE_PLACES is empty. Is it in .env already? With Docker, make the containers again (up -d --wait).')->assertFailed();
});
