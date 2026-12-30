<?php

namespace Tests;

use App\Models\StoragePlace;
use App\Support\Files\PlaceMark;
use App\Support\Files\PlaceSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A place on another disk for the tests (#1943): a folder in /dev/shm, which is a real second disk of Linux, also in CI. No fake: the
 * disk, its folders and its space are the ones of the system. `clean` takes everything away, so call it after each test.
 */
final class OtherDisk
{
    private static ?string $folder = null;

    private static ?string $onTheServer = null;

    /**
     * The settings of an operator, as config/filesystems.php reads them, and a folder on the other disk for each place. Nothing is
     * checked yet
     *
     * @param  array<string, string>  $more  More settings
     */
    public static function settings(array $more = [], string ...$names): void
    {
        $names = $names === [] ? ['disk2'] : $names;
        $env = ['STORAGE_PLACES' => implode(',', $names), ...array_merge(...array_map(static fn (string $name): array => [PlaceSettings::setting($name, 'TYPE') => 'local'], $names)), ...$more];
        $settings = PlaceSettings::read(static fn (string $name): ?string => $env[$name] ?? null);
        $of = [...config()->array('filesystems.places')];
        foreach (array_keys(config()->array('filesystems.added_places', [])) as $before) {
            unset($of[$before]);
        }
        config()->set('filesystems.added_places', $settings->places);
        config()->set('filesystems.place_problems', $settings->problems);
        config()->set('filesystems.places', [...$of, ...$settings->kinds()]);
        foreach ($settings->disks(self::folder()) as $name => $disk) {
            config()->set("filesystems.disks.{$name}", $disk);
            Storage::forgetDisk($name);
            File::ensureDirectoryExists($disk['root']);
        }
    }

    /**
     * A place that passed its check: its mark is in its folder and in the database
     */
    public static function open(string $name = 'disk2'): string
    {
        self::settings([], $name);
        $mark = Str::random(40);
        PlaceMark::make(self::root($name), $mark);
        StoragePlace::query()->create(['name' => $name, 'holds' => 'private-files', 'mark' => $mark, 'opened_at' => now()]);

        return self::root($name);
    }

    public static function root(string $name = 'disk2'): string
    {
        return self::folder().'/'.$name;
    }

    /**
     * The disk is not mounted any more: the folder is there and empty
     */
    public static function goAway(string $name = 'disk2'): void
    {
        rename(self::root($name), self::root($name).'.away');
        mkdir(self::root($name));
    }

    /**
     * The disk is mounted again, over what is in the empty folder. Gives what somebody wrote there meanwhile
     *
     * @return list<string>
     */
    public static function comeBack(string $name = 'disk2'): array
    {
        $beside = self::everythingIn(self::root($name));
        File::deleteDirectory(self::root($name));
        rename(self::root($name).'.away', self::root($name));

        return array_keys($beside);
    }

    /**
     * Each file and folder below a folder, with the content of a file
     *
     * @return array<string, string>
     */
    public static function everythingIn(string $folder): array
    {
        $all = [];
        foreach (is_dir($folder) ? File::allFiles($folder, true) : [] as $file) {
            $all[$file->getRelativePathname()] = md5((string) file_get_contents($file->getPathname()));
        }
        foreach (is_dir($folder) ? File::directories($folder) : [] as $below) {
            $all[basename($below).'/'] = 'folder';
            foreach (self::everythingIn($below) as $path => $content) {
                $all[basename($below).'/'.$path] = $content;
            }
        }
        ksort($all);

        return $all;
    }

    public static function folder(): string
    {
        if (self::$folder === null) {
            self::$folder = '/dev/shm/knowii-places-'.getmypid().'-'.Str::lower(Str::random(6));
            mkdir(self::$folder, 0755);
        }

        return self::$folder;
    }

    /**
     * A folder for a place on the disk of the server, as without a second disk
     */
    public static function onTheServer(string $name = 'disk2'): string
    {
        self::$onTheServer ??= storage_path('framework/testing/places-'.getmypid());
        File::ensureDirectoryExists(self::$onTheServer.'/'.$name);

        return self::$onTheServer.'/'.$name;
    }

    public static function clean(): void
    {
        if (self::$onTheServer !== null) {
            File::deleteDirectory(self::$onTheServer);
            self::$onTheServer = null;
        }
        if (self::$folder !== null) {
            // A test can have taken the rights of a folder away
            exec('chmod -R u+rwx '.escapeshellarg(self::$folder).' 2>/dev/null');
            File::deleteDirectory(self::$folder);
            self::$folder = null;
        }
    }
}
