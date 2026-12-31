<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use Closure;

/**
 * The settings of more places for the files of the members (#1943, ADR 0100, SELF_HOSTING.md, "Another disk for the files"), read by
 * config/filesystems.php. Every other class with settings stops the start on a wrong value. This one never does: a wrong value closes its
 * place, with a problem in plain words for `app:health`, and the site goes on.
 */
final readonly class PlaceSettings
{
    /**
     * What an operator forgets after a change of .env
     */
    public const string READ_AGAIN = 'Is it in .env already? With Docker, make the containers again (up -d --wait). Without Docker, run php artisan config:cache.';

    /**
     * The folder below `storage/` that has one folder for each added place. WARNING: aligned with compose.production.yaml, the
     * Dockerfile and SELF_HOSTING.md
     */
    public const string FOLDER = 'places';

    /**
     * Letters and digits, with one letter at least: PHP makes a number of a key that is only digits
     */
    public const string NAME = '/\A(?=.{1,32}\z)(?=\d*[a-z])[a-z\d]+\z/';

    /**
     * Beside the places of today: the disk of the framework, and the word for "the places of today" in a later command
     */
    private const array TAKEN = ['s3', 'server'];

    private const string PRIVATE_FILES = 'private-files';

    private const string IMAGES = 'images';

    /**
     * @param  array<string, array{holds: string, problem: ?string}>  $places  By its name
     * @param  list<string>  $problems  What is wrong with a name that can be no place
     */
    private function __construct(public array $places, public array $problems) {}

    /**
     * @param  Closure(string): (string|bool|int|float|null)  $env
     */
    public static function read(Closure $env): self
    {
        $places = $problems = [];
        foreach (array_filter(array_map(trim(...), explode(',', self::word($env('STORAGE_PLACES')))), static fn (string $name): bool => $name !== '') as $name) {
            if (preg_match(self::NAME, $name) !== 1) {
                $problems[] = 'STORAGE_PLACES has the name '.self::shown($name).'. A name has small letters and digits, one letter at least, and 32 of them at most.';
            } elseif (in_array($name, [...array_keys(FilePlaces::OF_TODAY), ...self::TAKEN], true)) {
                $problems[] = "STORAGE_PLACES has the name \"{$name}\", which the instance uses itself. Take another one.";
            } else {
                $holds = self::word($env(self::setting($name, 'HOLDS')));
                $places[$name] = ['holds' => $holds === self::IMAGES ? self::IMAGES : self::PRIVATE_FILES, 'problem' => self::problem($name, self::word($env(self::setting($name, 'TYPE'))), $holds)];
            }
        }

        return new self($places, $problems);
    }

    /**
     * The name of a setting of a place: STORAGE_DISK2_TYPE
     */
    public static function setting(string $place, string $what): string
    {
        return 'STORAGE_'.strtoupper($place).'_'.$what;
    }

    /**
     * The value of a setting as a word: env() gives true and false for these words
     */
    public static function word(string|bool|int|float|null $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : trim((string) $value);
    }

    /**
     * The kinds of files that each added place holds, for the list `places`
     *
     * @return array<string, list<string>>
     */
    public function kinds(): array
    {
        return array_map(static fn (array $place): array => $place['holds'] === self::IMAGES
            ? [KnowiiFileKind::Images->value, KnowiiFileKind::Pictures->value]
            : [KnowiiFileKind::CourseFiles->value, KnowiiFileKind::Films->value], $this->places);
    }

    /**
     * The disks of the places without a problem. Opening one makes no folder, because a folder without its disk is not the place. A link
     * in it is left out of a list
     *
     * @param  string  $folder  The folder of the places: `storage/places`
     * @return array<string, array{driver: string, root: string, throw: bool, lazy_root_creation: bool, links: string}>
     */
    public function disks(string $folder): array
    {
        $disks = [];
        foreach ($this->places as $name => $place) {
            if ($place['problem'] === null) {
                $disks[$name] = ['driver' => 'local', 'root' => $folder.'/'.$name, 'throw' => false, 'lazy_root_creation' => true, 'links' => 'skip'];
            }
        }

        return $disks;
    }

    /**
     * What `backup:run` looks into. It walks through each folder before it leaves one out, and a disk has a folder that root alone can
     * read (`lost+found`): so when something is in the folder of the places, that folder is not in the walk at all. It asks the folder and
     * not the settings: a disk can still be mounted after its name is gone from them
     *
     * @param  string  $root  The folder of the application
     * @return list<string>
     */
    public static function foldersOfTheBackup(string $root): array
    {
        // Most instances have no folder of places: this runs with each start, so it asks first and gives no warning
        $names = static fn (string $folder): array => array_diff(is_readable($folder) ? @scandir($folder) ?: [] : [], ['.', '..']);
        $below = static fn (string $folder, string $without): array => array_values(array_map(static fn (string $name): string => $folder.'/'.$name, array_diff($names($folder), [$without])));

        $storage = $root.'/storage';

        return $names($storage.'/'.self::FOLDER) === [] || $names($root) === [] ? [$root] : [...$below($root, 'storage'), ...$below($storage, self::FOLDER)];
    }

    private static function problem(string $name, string $type, string $holds): ?string
    {
        return match (true) {
            $type === '' => self::setting($name, 'TYPE').' is empty. "local" is another disk of this server.',
            $type === 's3' => self::setting($name, 'TYPE').' is "s3". This version does not have a storage service yet: "local" is another disk of this server.',
            $type !== 'local' => self::setting($name, 'TYPE').' is '.self::shown($type).'. In this version it is "local", another disk of this server.',
            $holds === self::IMAGES => self::setting($name, 'HOLDS').' is "images". In this version, images stay in storage/app/public: "private-files" is for files of courses and films.',
            $holds !== '' && $holds !== self::PRIVATE_FILES => self::setting($name, 'HOLDS').' is '.self::shown($holds).'. In this version it is "private-files" (files of courses and films), or empty.',
            default => null,
        };
    }

    /**
     * A value that a person wrote, on one line and not too long
     */
    private static function shown(string $value): string
    {
        return json_encode(mb_strimwidth($value, 0, 40, '...'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '""';
    }
}
