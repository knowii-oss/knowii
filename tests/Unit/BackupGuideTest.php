<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
 * The commands of the backup in the guide, as a person copies them (SELF_HOSTING.md)
 */

function backupGuide(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/SELF_HOSTING.md');
}

/**
 * Runs a command of the guide in a folder with these files, by their age in days, and gives the names that are left
 *
 * @param  array<string, array{int, int}>  $files  the age in days and the size
 * @return array{list<string>, string}
 */
function runBackupGuide(string $command, array $files): array
{
    $folder = sys_get_temp_dir().'/knowii-backups-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $now = time();
    try {
        foreach ($files as $name => [$days, $size]) {
            file_put_contents($folder.'/'.$name, str_repeat('x', $size));
            touch($folder.'/'.$name, $now - $days * 86_400 - 60);
        }
        $run = new Process(['sh', '-c', $command], $folder);
        $run->mustRun();

        return [array_map(basename(...), glob($folder.'/*') ?: []), $run->getOutput()];
    } finally {
        array_map(unlink(...), glob($folder.'/*') ?: []);
        rmdir($folder);
    }
}

it('deletes the old archives of a disk, and never the last good ones', function (int $days, int $size, bool $isCleaned) {
    expect(preg_match('/^test -n .*knowii-disk2-.* -delete.*$/m', backupGuide(), $command))->toBe(1);
    $kept = ['knowii-disk2-new.tar.gz', 'knowii-disk2-six-days.tar.gz', 'notes.txt'];
    [$left, $said] = runBackupGuide($command[0], ['knowii-disk2-old.tar.gz' => [8, 5_000], 'knowii-disk2-new.tar.gz' => [$days, $size], 'knowii-disk2-six-days.tar.gz' => [6, 5_000], 'notes.txt' => [30, 5_000]]);

    expect($left)->toEqualCanonicalizing($isCleaned ? $kept : ['knowii-disk2-old.tar.gz', ...$kept])
        ->and($said)->toBe($isCleaned ? '' : "Nothing deleted: is there a good archive of today?\n");
})->with([
    'an archive of today' => [0, 5_000, true],
    'no archive since two days' => [2, 5_000, false],
    // What tar writes for an archive that failed
    'an empty archive' => [0, 20, false],
]);

it('deletes every file that the commands of before made by hand, and nothing else', function () {
    expect(preg_match('/^find .*knowii-db-.* -delete$/m', backupGuide(), $command))->toBe(1);
    $old = ['knowii-db-2026-12-01.sql.gz', 'knowii-storage-2026-12-31.tar.gz', 'knowii-disk2-2026-12-31.tar.gz'];
    [$left, $said] = runBackupGuide($command[0], array_fill_keys([...$old, 'knowii-backup.env', 'notes.tar.gz'], [0, 10]));

    expect($left)->toBe(['knowii-backup.env', 'notes.tar.gz'])
        ->and(array_filter($old, static fn (string $name): bool => ! str_contains($said, $name)))->toBe([]);
});

it('deletes the old archives of the server on the day that it writes a new one', function () {
    preg_match_all('/^(\d+) (\d+) \* \* \* cd \S+ && php artisan (backup:\w+) /m', backupGuide(), $lines, PREG_SET_ORDER);

    expect(array_column($lines, 3))->toBe(['backup:run', 'backup:clean'])
        ->and((int) $lines[0][2])->toBeLessThan((int) $lines[1][2]);
});
