<?php

use App\Models\StoragePlace;
use App\Support\ByteSizes;
use App\Support\Files\StorageCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\OtherDisk;

/*
 * The line `storage` of `app:health` (#1943, ADR 0100): the added places. It is a warning, so a place that is closed never stops a start or
 * an update
 */

/**
 * @return array{name: string, status: string, problem: ?string}|null
 */
function storageLine(): ?array
{
    Artisan::call('app:health', ['--json' => true]);

    return array_find(json_decode(Artisan::output(), true)['checks'], static fn (array $check): bool => $check['name'] === 'storage');
}

afterEach(fn () => OtherDisk::clean());

test('an instance with the places of today has no line', function () {
    expect(storageLine())->toBeNull();
    $this->artisan('app:health', ['--only' => 'storage'])->expectsOutputToContain('This instance has no other disk (STORAGE_PLACES is empty), and there is nothing to say about its files.')->assertSuccessful();
});

test('a wrong setting is a warning that names it, and it never stops an update', function () {
    OtherDisk::settings(['STORAGE_PLACES' => 'disk2,Disk3', 'STORAGE_DISK2_TYPE' => 'nfs']);

    expect(storageLine())->toMatchArray(['status' => 'warn'])
        ->and(storageLine()['problem'])->toContain('STORAGE_DISK2_TYPE is "nfs"')->toContain('STORAGE_PLACES has the name "Disk3"');

    // Only the checks that this computer can pass, with the line of the places: the exit code of a full run looks at them alone
    Artisan::call('app:health', ['--json' => true]);
    $checks = collect(json_decode(Artisan::output(), true)['checks'])->keyBy('name');
    expect($checks['storage']['status'])->toBe('warn')->and($checks->where('status', 'fail')->keys()->all())->not->toContain('storage');
    // Asked by its name, it fails as the others
    $this->artisan('app:health', ['--only' => 'storage'])->expectsOutputToContain('FAIL storage: ')->assertFailed();
});

test('a place that nobody checked is closed, and the line says the command', function () {
    OtherDisk::settings();

    expect(storageLine()['problem'])->toContain('php artisan storage:check disk2');
});

test('a name that is wrong shows also when no other place is there', function () {
    OtherDisk::settings(['STORAGE_PLACES' => 'Disk3']);

    expect(config('filesystems.added_places'))->toBe([])->and(storageLine())->toMatchArray(['status' => 'warn'])->and(storageLine()['problem'])->toContain('STORAGE_PLACES has the name "Disk3"');
});

test('a database that does not answer has a line of its own, and stops no other check', function () {
    StoragePlace::addGlobalScope('gone', static fn () => throw new RuntimeException('the database is gone'));
    try {
        expect(StorageCheck::applies())->toBeFalse()->and(storageLine())->toBeNull();
    } finally {
        StoragePlace::clearBootedModels();
    }
    // The question whether there is something to check asks the database too
    $before = DB::getDefaultConnection();
    config()->set('database.connections.nowhere', [...config()->array("database.connections.{$before}"), 'host' => '127.0.0.1', 'port' => 1]);
    DB::setDefaultConnection('nowhere');
    try {
        expect(StorageCheck::applies())->toBeFalse();
    } finally {
        DB::setDefaultConnection($before);
    }
});

test('a place that is open shows what will stop it: the disk of the server, a user without rights, little space', function () {
    $root = OtherDisk::open();
    chmod($root, 0555);
    if (posix_geteuid() !== 0) {
        expect(storageLine()['problem'])->toContain('takes no new file: the user of the application cannot write in');
    }
    chmod($root, 0755);

    $folder = OtherDisk::onTheServer();
    File::copyDirectory($root, $folder);
    config()->set('filesystems.disks.disk2.root', $folder);
    expect(storageLine()['problem'])->toContain('is open, and it is on the disk of the server')->and(StorageCheck::warning('disk2'))->toContain('New files fill the disk of the server.');
});

test('little free space is a warning with its number', function () {
    OtherDisk::open();
    $free = (int) disk_free_space(OtherDisk::root());

    expect(StorageCheck::warning('disk2', $free + ByteSizes::GB))->toContain(' free. When it is full, it takes no new file.')->and(StorageCheck::warning('disk2', 1))->toBeNull();
});

test('a problem that this server found and that is over is in no line', function () {
    OtherDisk::open();
    $row = StoragePlace::query()->sole();
    $row->update(['problem' => 'of an hour ago', 'problem_at' => now(), 'problem_from' => gethostname()]);
    expect((string) StorageCheck::problem())->not->toContain('of an hour ago');
    $row->update(['problem_from' => 'container-1']);
    expect(StorageCheck::problem())->toContain('of an hour ago');
});

test('a place that left the settings, and that nothing names, has no line', function () {
    OtherDisk::open();
    OtherDisk::settings([], 'disk3');
    config()->set('filesystems.added_places', []);
    expect(StoragePlace::query()->exists())->toBeTrue()->and(StorageCheck::applies())->toBeFalse()->and(storageLine())->toBeNull();

    DB::table('communities')->where('id', communityWithMembers()['community']->id)->update(['films_place' => 'disk2']);
    expect(storageLine()['problem'])->toContain('The place "disk2" is not in the settings, and 1 community names it.');
});
