<?php

use App\Actions\Communities\ExportCommunity;
use App\Actions\Users\ExportUser;
use App\Support\ExportFolder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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
    posix_kill(getmypid(), SIGABRT);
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
            exec('touch -d "3 days ago" '.escapeshellarg($folder).' '.implode(' ', array_map(escapeshellarg(...), $files)));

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
