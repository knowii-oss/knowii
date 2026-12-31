<?php

use App\Actions\Communities\ExportCommunity;
use App\Actions\Users\ExportUser;
use App\Contracts\Files\SettlesFiles;
use App\Exceptions\BusinessException;
use App\Support\ExportFolder;
use App\Support\Films\MediaDisk;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\HookedDisk;

/**
 * The work folder of an export: only the user of the application opens it, it stays as long as the export works, and it goes after a stop
 */
function exportWork(string $path = ''): string
{
    return Storage::disk(ExportFolder::DISK)->path(ExportFolder::DIRECTORY.'/work'.$path);
}

/**
 * @return list<string> Each file and folder below the folder of the exports, without the empty folder of the work
 */
function exportFiles(): array
{
    return array_values(array_diff([...Storage::disk(ExportFolder::DISK)->allFiles(ExportFolder::DIRECTORY), ...Storage::disk(ExportFolder::DISK)->allDirectories(ExportFolder::DIRECTORY)], ['exports/work']));
}

function exportMode(string $path): string
{
    clearstatcache();

    return decoct(fileperms($path) & 0777);
}

/**
 * Another process makes the export, and gets this signal in the middle: some of its files are written
 *
 * @param  Closure(): string  $export
 * @return int The number of the process
 */
function exportInAnotherProcess(Closure $export, int $signal): int
{
    $child = pcntl_fork();
    if ($child !== 0) {
        return $child;
    }
    try {
        // The connection of the test stays open: it belongs to the first process
        $pdo = DB::connection()->getPdo();
        DB::connection()->setPdo(null)->setReadPdo(null);
        DB::reconnect();
        $isSent = false;
        DB::listen(static function (QueryExecuted $query) use ($signal, &$isSent): void {
            if (! $isSent && str_contains($query->sql, 'from "reactions"')) {
                $isSent = true;
                posix_kill(getmypid(), $signal);
            }
        });
        $export();
        // It is over. Nothing of the test runs a second time here
        posix_kill(getmypid(), SIGUSR1);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
    }
    posix_kill(getmypid(), SIGUSR2);
    exit;
}

/**
 * @return array<string, Closure(array<string, mixed>): string>
 */
function exportsOfEachKind(): array
{
    return [
        'a community' => static fn (array $c): string => app(ExportCommunity::class)->export($c['community']->fresh()),
        'an account' => static fn (array $c): string => app(ExportUser::class)->export($c['member']->fresh()),
    ];
}

beforeEach(fn () => Storage::fake(ExportFolder::DISK));

afterEach(fn () => HookedDisk::forget());

test('the files of an export that was stopped go', function (string $what, int $signal, string $by) {
    withoutTestTransaction(function () use ($what, $signal, $by): void {
        $c = communityWithMembers();
        $export = static fn (): string => exportsOfEachKind()[$what]($c);
        $ofTheSystem = glob(sys_get_temp_dir().'/knowii-export-*');
        pcntl_waitpid(exportInAnotherProcess($export, $signal), $status);
        expect(pcntl_wtermsig($status))->toBe($signal);

        // What the stop left is for the user of the application alone, and in no other folder
        [$folder] = glob(exportWork('/*'));
        expect(exportMode($folder))->toBe('700')->and(exportMode(exportWork()))->toBe('700')->and(glob($folder.'/*.json'))->not->toBe([])
            ->and(glob(sys_get_temp_dir().'/knowii-export-*'))->toBe($ofTheSystem)
            ->and(Storage::disk(ExportFolder::DISK)->files(ExportFolder::DIRECTORY))->toBe([]);

        Log::spy();
        $archive = null;
        $by === 'the scheduler' ? Artisan::call('storage:settle') : $archive = $export();
        expect(exportFiles())->toBe($archive === null ? [] : ['exports/'.basename($archive)]);
        Log::shouldHaveReceived('warning')->with('An export stopped before its end: its files are gone', ['exports' => 1])->once();
    });
})->with(array_keys(exportsOfEachKind()))->with(['kill -9' => SIGKILL, 'a restart' => SIGTERM])->with(['the scheduler', 'the next export']);

test('an export that still works keeps its files, however long it takes', function (string $what) {
    withoutTestTransaction(function () use ($what): void {
        $c = communityWithMembers();
        $export = static fn (): string => exportsOfEachKind()[$what]($c);
        $child = exportInAnotherProcess($export, SIGSTOP);
        try {
            pcntl_waitpid($child, $status, WUNTRACED);
            expect(pcntl_wifstopped($status))->toBeTrue();
            [$folder] = glob(exportWork('/*'));
            $files = glob($folder.'/*');
            exec('touch -d "30 days ago" '.escapeshellarg($folder).' '.implode(' ', array_map(escapeshellarg(...), $files)));

            Artisan::call('storage:settle');
            Artisan::call('retention:prune');
            $second = $export();
            expect(ExportFolder::deleteStopped())->toBe(0)->and(glob(exportWork('/*')))->toBe([$folder])->and(glob($folder.'/*'))->toBe($files);
            // Below, the archive is the one of the first export
            unlink($second);
        } finally {
            posix_kill($child, SIGCONT);
            pcntl_waitpid($child, $status);
        }

        expect(pcntl_wtermsig($status))->toBe(SIGUSR1)->and(exportFiles())->toHaveCount(1);
        $zip = new ZipArchive;
        expect($zip->open(Storage::disk(ExportFolder::DISK)->path(exportFiles()[0]), ZipArchive::CHECKCONS))->toBeTrue()->and($zip->numFiles)->toBeGreaterThan(5);
    });
})->with(array_keys(exportsOfEachKind()));

test('an export leaves its archive only, and only the user of the application reads it', function (string $what) {
    // A folder that somebody made by hand, for everybody
    mkdir(Storage::disk(ExportFolder::DISK)->path(ExportFolder::DIRECTORY), 0755);
    $archive = exportsOfEachKind()[$what](communityWithMembers());

    expect(exportFiles())->toBe(['exports/'.basename($archive)])->and(exportMode($archive))->toBe('600')->and(exportMode(exportWork()))->toBe('700');
})->with(array_keys(exportsOfEachKind()));

test('an export that ends with an error leaves nothing', function (string $what) {
    $c = communityWithMembers();
    DB::listen(static fn (QueryExecuted $query) => str_contains($query->sql, 'from "reactions"') ? throw new RuntimeException('The database went away') : null);

    expect(fn () => exportsOfEachKind()[$what]($c))->toThrow(RuntimeException::class, 'The database went away')->and(exportFiles())->toBe([]);
})->with(array_keys(exportsOfEachKind()));

test('a folder that has no lock yet, or whose lock somebody deleted, goes too', function () {
    mkdir(exportWork('/abc'), 0700, true);
    file_put_contents(exportWork('/abc/posts.json'), 'x');

    expect(ExportFolder::deleteStopped())->toBe(1)->and(exportFiles())->toBe([])->and(ExportFolder::deleteStopped())->toBe(0);
});

test('a cleaner that comes while an export takes its lock costs this export nothing', function () {
    $disk = HookedDisk::use(ExportFolder::DISK);
    $times = 0;
    HookedDisk::$beforeALock = static function (string $lock) use (&$times): bool {
        // Another process had the lock for a moment, and took the folder away
        $times++ === 0 && File::deleteDirectory(dirname($lock));

        return true;
    };
    $folder = ExportFolder::open();
    expect($times)->toBe(2)->and(is_dir($folder->path))->toBeTrue()->and(ExportFolder::deleteStopped())->toBe(0);
    $folder->close();
    expect($disk->allFiles())->toBe([]);
});

test('a disk without locks takes no export, and keeps no folder of it', function () {
    $disk = HookedDisk::use(ExportFolder::DISK);
    HookedDisk::$beforeALock = static fn (): bool => false;

    expect(fn () => ExportFolder::open())->toThrow(RuntimeException::class, 'have locks (flock)')->and($disk->allDirectories())->toBe(['exports', 'exports/work']);
});

test('an export that ends well is never one that stopped', function () {
    $disk = HookedDisk::use(ExportFolder::DISK);
    $folder = ExportFolder::open();
    file_put_contents($folder->path.'/posts.json', 'x');
    $stopped = null;
    HookedDisk::$afterADelete = static function (string $path) use (&$stopped): void {
        if (basename($path) === '.lock') {
            HookedDisk::$afterADelete = null;
            $stopped = ExportFolder::deleteStopped();
        }
    };
    $folder->close();

    expect($stopped)->toBe(0)->and($disk->allDirectories('exports/work'))->toBe([]);
});

test('the archive leaves its folder when it is whole, and nobody else can read it before', function () {
    $folder = ExportFolder::open();
    expect(dirname($folder->archive()))->toBe($folder->path);
    file_put_contents($folder->archive(), 'zip');
    chmod($folder->archive(), 0644);
    expect(fn () => $folder->finish('no-folder/a.zip'))->toThrow(Exception::class)
        ->and(exportMode($folder->archive()))->toBe('600')->and(Storage::disk(ExportFolder::DISK)->files(ExportFolder::DIRECTORY))->toBe([]);
    $folder->finish('a.zip');
    $folder->close();
    expect(exportFiles())->toBe(['exports/a.zip']);
});

test('a folder that does not open stops no export and no storage:settle, and the ones after it go', function () {
    Log::spy();
    foreach (['aaa', 'bbb'] as $name) {
        mkdir(exportWork('/'.$name), 0700, true);
        touch(exportWork('/'.$name.'/posts.json'));
    }
    chmod(exportWork('/aaa'), 0);
    try {
        ExportFolder::open()->close();
        expect(is_dir(exportWork('/bbb')))->toBeFalse()->and(is_dir(exportWork('/aaa')))->toBeTrue();
        $this->artisan('storage:settle')->assertSuccessful();
        Log::shouldHaveReceived('error')->withArgs(fn (string $words, array $what): bool => str_starts_with($words, 'The files of an export that stopped do not go') && $what['folder'] === exportWork('/aaa'))->once();

        // Not even the list of the folders
        chmod(exportWork(), 0300);
        ExportFolder::open()->close();
        $this->artisan('storage:settle')->assertSuccessful();
    } finally {
        chmod(exportWork(), 0700);
        chmod(exportWork('/aaa'), 0700);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can read each folder');

test('the files of a stopped export go although storage:settle has no database', function () {
    mkdir(exportWork('/abc'), 0700, true);
    touch(exportWork('/abc/posts.json'));
    $this->mock(SettlesFiles::class, fn ($settles) => $settles->shouldReceive('settle')->andThrow(new RuntimeException('The database went away')));

    expect(fn () => Artisan::call('storage:settle'))->toThrow(RuntimeException::class, 'The database went away')->and(exportFiles())->toBe([]);
});

test('an export with films asks for the space after the files of a stopped one went', function () {
    $c = communityWithMembers();
    mkdir(exportWork('/abc'), 0700, true);
    touch(exportWork('/abc/archive.zip'));
    $this->partialMock(MediaDisk::class, fn ($disk) => $disk->shouldReceive('freeBytes')->andReturnUsing(fn (): int => MediaDisk::MIN_FREE_BYTES - (is_dir(exportWork('/abc')) ? 1 : 0)));

    expect(app(ExportCommunity::class)->export($c['community']->fresh(), withFilms: true))->toEndWith('.zip');
});

test('root makes no export for the user of the application', function () {
    expect(fn () => ExportFolder::open(user: 0))->toThrow(BusinessException::class, "sudo -u '#".fileowner(Storage::disk(ExportFolder::DISK)->path(''))."'")->and(exportFiles())->toBe([]);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user of the application is root here');

test('an export says where it cannot make its folder', function () {
    Storage::disk(ExportFolder::DISK)->makeDirectory(ExportFolder::DIRECTORY.'/work');
    chmod(exportWork(), 0500);
    try {
        expect(fn () => ExportFolder::open())->toThrow(RuntimeException::class, exportWork());
    } finally {
        chmod(exportWork(), 0700);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can write in each folder');

test('the backup of the application leaves the exports out', function () {
    expect(config('backup.backup.source.files.exclude'))->toContain(storage_path('app/'.ExportFolder::DIRECTORY));
});
