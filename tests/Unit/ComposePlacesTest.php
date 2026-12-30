<?php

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
        @mkdir(dirname($root.'/'.$file), 0755, true);
        file_put_contents($root.'/'.$file, 'x');
    }
    mkdir($root.'/storage/places/disk2/lost+found', 0);
    $select = static function (?string $names) use ($root): array {
        $files = [];
        foreach (FileSelection::create(PlaceSettings::foldersOfTheBackup($root, $names))->excludeFilesFrom([$root.'/vendor', $root.'/storage/framework', $root.'/storage/'.PlaceSettings::FOLDER])->selectedFiles() as $path) {
            if (is_file($path)) {
                $files[] = substr($path, strlen($root) + 1);
            }
        }
        sort($files);

        return $files;
    };

    try {
        expect($select('disk2'))->toBe(['.env', 'app/Code.php', 'storage/app/public/image.webp'])
            // Without a setting, the backup is the one of before
            ->and(PlaceSettings::foldersOfTheBackup($root, null))->toBe([$root])->and(PlaceSettings::foldersOfTheBackup($root, ''))->toBe([$root]);
        rmdir($root.'/storage/places/disk2/lost+found');
        expect($select(null))->toBe($select('disk2'));
    } finally {
        exec('rm -rf '.escapeshellarg($root));
    }
});

test('the configuration of the backup names the folder of the places', function () {
    expect(placesOfTheRepository('config/backup.php'))->toContain('...PlaceSettings::foldersOfTheBackup(base_path(), env(\'STORAGE_PLACES\')),')->toContain('storage_path(PlaceSettings::FOLDER),');
});
