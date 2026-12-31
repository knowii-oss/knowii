<?php

use App\Support\ExportFolder;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlaceSettings;
use Spatie\Backup\Tasks\Backup\FileSelection;

/*
 * The folder of other disks (#1943, ADR 0100, SELF_HOSTING.md, "Another disk for the files"): each container of the application sees it, and
 * the image, the repository and `backup:run` leave it out
 */

function placesOfTheRepository(string $file): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);
}

test('each container with the files of the members has the folder of the other disks too', function () {
    $compose = placesOfTheRepository('compose.production.yaml');
    preg_match_all('/^( +)- storage:\/app\/storage\/app\n((?:\1.*\n)*)/m', $compose, $blocks);

    // The block of every service, and the one of the services with the volume of the recordings
    expect($blocks[2])->toHaveCount(2)->each->toContain("- '\${KNOWII_PLACES_DIR:-places}:/app/storage/places'\n")
        ->and($compose)->toMatch('/^volumes:\n(?:  .*\n)*  places:\n/m')
        ->and(substr_count($compose, 'storage:/app/storage/app'))->toBe(2);
    // A service with volumes of its own takes one of these two blocks. The database is the only other one
    preg_match_all('/^    volumes: ?(.*)$/m', $compose, $own);
    expect(array_count_values($own[1]))->toBe(['&with-media-work' => 1, '*with-media-work' => 2, '' => 1]);
});

test('the image has the folder, and the image and the repository have none of its files', function () {
    expect(placesOfTheRepository('Dockerfile'))->toMatch('/^RUN mkdir -p [^\n]*\bstorage\/places\b[^\n]*\\\\\n    && chown -R knowii:knowii storage /m')
        ->and(explode("\n", placesOfTheRepository('.dockerignore')))->toContain('storage/places/*')
        ->and(explode("\n", placesOfTheRepository('.gitignore')))->toContain('/storage/places');
});

test('the backup of the application leaves the other disks out, also one with a folder that only root can read', function () {
    $root = sys_get_temp_dir().'/knowii-backup-'.bin2hex(random_bytes(6));
    foreach (['app/Code.php', '.env', 'vendor/library.php', 'storage/app/public/image.webp', 'storage/framework/view.php', 'storage/places/disk2/films/film.mp4'] as $file) {
        is_dir(dirname($root.'/'.$file)) || mkdir(dirname($root.'/'.$file), 0755, true);
        file_put_contents($root.'/'.$file, 'x');
    }
    mkdir($root.'/storage/places/disk2/lost+found', 0);
    $select = static function () use ($root): array {
        $files = [];
        foreach (FileSelection::create(PlaceSettings::foldersOfTheBackup($root))->excludeFilesFrom([$root.'/vendor', $root.'/storage/framework', $root.'/storage/'.PlaceSettings::FOLDER])->selectedFiles() as $path) {
            if (is_file($path)) {
                $files[] = substr($path, strlen($root) + 1);
            }
        }
        sort($files);

        return $files;
    };

    try {
        // Whatever the settings say: a disk can be mounted after its name is gone from them
        $files = $select();
        expect($files)->toBe(['.env', 'app/Code.php', 'storage/app/public/image.webp'])->and(PlaceSettings::foldersOfTheBackup($root))->not->toContain($root);
        // Without another disk, and in a folder that this user cannot list, the backup is the one of before
        rmdir($root.'/storage/places/disk2/lost+found');
        exec('rm -rf '.escapeshellarg($root.'/storage/places/disk2'));
        expect(PlaceSettings::foldersOfTheBackup($root))->toBe([$root])->and($select())->toBe($files);
        mkdir($root.'/storage/places/disk2');
        chmod($root, 0311);
        expect(PlaceSettings::foldersOfTheBackup($root))->toBe(posix_geteuid() === 0 ? PlaceSettings::foldersOfTheBackup($root) : [$root]);
        chmod($root, 0755);
    } finally {
        exec('rm -rf '.escapeshellarg($root));
    }
});

test('an instance without the folder of the places gets the backup of before, and no warning, also not a hidden one', function () {
    $root = sys_get_temp_dir().'/knowii-backup-'.bin2hex(random_bytes(6));
    mkdir($root.'/storage', 0755, true);
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        expect(PlaceSettings::foldersOfTheBackup($root))->toBe([$root])->and($warnings)->toBe([]);
    } finally {
        restore_error_handler();
        rmdir($root.'/storage');
        rmdir($root);
    }
});

test('the backup of the guide looks for the mark of the disk by its name', function () {
    expect(placesOfTheRepository('SELF_HOSTING.md'))->toContain('test -f /srv/knowii-places/disk2/'.PlaceMark::FILE.' && sudo tar czf ');
});

test('the backup of the server leaves the exports out', function () {
    expect(placesOfTheRepository('deploy/server/knowii-backup.sh'))->toContain('--exclude /knowii/storage/'.ExportFolder::DIRECTORY.' ');
});

test('the configuration of the backup names the folder of the places', function () {
    expect(placesOfTheRepository('config/backup.php'))->toContain('...PlaceSettings::foldersOfTheBackup(base_path()),')->toContain('storage_path(PlaceSettings::FOLDER),');
});
