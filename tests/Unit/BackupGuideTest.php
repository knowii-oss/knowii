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

it('deletes the old files of each backup, and never the last good ones', function (int $daysOfDump, int $sizeOfDump, bool $isCleaned) {
    expect(preg_match('/^test -n .*knowii-db-.* -delete.*$/m', backupGuide(), $command))->toBe(1);
    $folder = sys_get_temp_dir().'/knowii-backups-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $now = time();
    $old = ['knowii-db-old.sql.gz', 'knowii-storage-old.tar.gz', 'knowii-disk2-old.tar.gz'];
    $kept = ['knowii-db-new.sql.gz', 'knowii-storage-six-days.tar.gz', 'notes.txt'];
    try {
        foreach ([...array_fill_keys($old, 8), 'knowii-db-new.sql.gz' => $daysOfDump, 'knowii-storage-six-days.tar.gz' => 6, 'notes.txt' => 30] as $name => $days) {
            file_put_contents($folder.'/'.$name, str_repeat('x', $name === 'knowii-db-new.sql.gz' ? $sizeOfDump : 5_000));
            touch($folder.'/'.$name, $now - $days * 86_400 - 60);
        }
        $run = new Process(['sh', '-c', $command[0]], $folder);
        $run->mustRun();
        $left = array_map(basename(...), glob($folder.'/*') ?: []);
    } finally {
        array_map(unlink(...), glob($folder.'/*') ?: []);
        rmdir($folder);
    }

    expect($left)->toEqualCanonicalizing($isCleaned ? $kept : [...$old, ...$kept])
        ->and($run->getOutput())->toBe($isCleaned ? '' : "Nothing deleted: is there a good dump of today?\n");
})->with([
    'a dump of today' => [0, 5_000, true],
    'no dump since two days' => [2, 5_000, false],
    // What gzip writes for a dump that failed
    'an empty dump' => [0, 20, false],
]);

it('deletes the old archives of the server on the day that it writes a new one', function () {
    preg_match_all('/^(\d+) (\d+) \* \* \* cd \S+ && php artisan (backup:\w+) /m', backupGuide(), $lines, PREG_SET_ORDER);

    expect(array_column($lines, 3))->toBe(['backup:run', 'backup:clean'])
        ->and((int) $lines[0][2])->toBeLessThan((int) $lines[1][2]);
});
