<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each community has a place for its images, one for the files of its courses and one for its films (#1943, ADR 0100). The communities
 * that exist get the places that their files have today.
 *
 * The defaults stay: the version of before writes a community without these columns, and an update that fails goes back to it. The
 * names are literals: the code changes over time, a migration must not.
 *
 * It stops before its first change when a row names a disk that cannot give its file, or when a setting of before still has a value of
 * its own. So every file of the instance can be opened after the update, or the operator reads what to do.
 */
return new class extends Migration
{
    /**
     * Table, column of the disk, the kind of the files
     */
    private const array FILES = [
        ['uploads', 'disk', 'images'],
        ['community_resources', 'captured_images_disk', 'images'],
        ['users', 'avatar_disk', 'pictures'],
        ['resources', 'cover_image_disk', 'pictures'],
        ['resources', 'favicon_disk', 'pictures'],
        ['course_materials', 'disk', 'course_files'],
        ['replays', 'disk', 'films'],
    ];

    /**
     * The kinds that ask for a right. A place holds them, or the others
     */
    private const array PRIVATE_KINDS = ['course_files', 'films'];

    /**
     * The settings that nothing reads any more, with the value of the examples, and what else to do
     */
    private const array SETTINGS = [
        'UPLOADS_DISK' => ['public', 'Take this line out of .env.'],
        'COURSE_MATERIALS_DISK' => ['local', 'Take this line out of .env.'],
        'UPLOADS_PUBLIC_URL' => ['', 'Write this origin in CSP_IMG_SRC, and in CSP_MEDIA_SRC when films come from there, and take this line out of .env.'],
    ];

    public function up(): void
    {
        if (! config()->has('filesystems.places')) {
            throw new RuntimeException('The configuration has no list "places": it is the one of the release before. Run php artisan config:clear, then run the migrations again. '
                .'When this message comes again, config/filesystems.php is the file of before: take the one of this release, and add your disks to it. This step changed nothing.');
        }

        $problems = [...self::placesOfTwoGroups(), ...self::filesElsewhere(), ...self::settingsInUse()];
        if ($problems !== []) {
            throw new RuntimeException("The files of this instance need a decision before this version can start. This step changed nothing.\n- "
                .implode("\n- ", $problems)."\nThe steps are in SELF_HOSTING.md, \"The places of the files\". Then run the migrations again.");
        }

        Schema::table('communities', static function (Blueprint $table) {
            $table->string('images_place', 64)->default('public');
            $table->string('course_files_place', 64)->default('local');
            $table->string('films_place', 64)->default('replays');
        });
    }

    public function down(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->dropColumn(['images_place', 'course_files_place', 'films_place']);
        });
    }

    /**
     * @return list<string>
     */
    private static function filesElsewhere(): array
    {
        $problems = [];
        foreach (self::FILES as [$table, $column, $kind]) {
            /** @var array<string, int> $disks */
            $disks = DB::table($table)->whereNotNull($column)->groupBy($column)->orderBy($column)->selectRaw("{$column} AS disk, count(*) AS files")->pluck('files', 'disk')->all();
            foreach ($disks as $disk => $files) {
                $driver = config("filesystems.disks.{$disk}.driver");
                $problem = match (true) {
                    // The web server and the application send these files from a folder
                    $driver !== null && $driver !== 'local' && $kind !== 'course_files' => 'it is not on this server. This version sends only files of courses from there: copy these files to the server.',
                    ! in_array($kind, self::places()[$disk] ?? [], true) => "this disk is no place for {$kind} in the list \"places\" of config/filesystems.php.",
                    $driver === null => 'the list "disks" of config/filesystems.php does not have it.',
                    default => null,
                };
                if ($problem !== null) {
                    $problems[] = "{$files} rows of \"{$table}\" name the disk \"{$disk}\" ({$column}), and {$problem}";
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function placesOfTwoGroups(): array
    {
        $problems = [];
        foreach (self::places() as $place => $kinds) {
            $private = array_intersect($kinds, self::PRIVATE_KINDS);
            if ($place === 'public' && $private !== []) {
                $problems[] = 'The place "public" of config/filesystems.php holds '.implode(', ', $kinds).'. It is for images and pictures only: files of courses and films have a private place.';
            } elseif ($private !== [] && count($private) < count($kinds)) {
                $problems[] = "The place \"{$place}\" of config/filesystems.php holds ".implode(', ', $kinds).'. A place holds course_files and films, or images and pictures, and never both.';
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function settingsInUse(): array
    {
        $problems = [];
        foreach (self::SETTINGS as $name => [$usual, $step]) {
            $value = config("filesystems.settings_of_before.{$name}");
            if ($value !== null && $value !== '' && $value !== $usual) {
                $problems[] = $name.' is '.json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).", and nothing reads this setting any more. {$step}";
            }
        }

        return $problems;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function places(): array
    {
        /** @var array<string, list<string>> $places */
        $places = config()->array('filesystems.places');

        return $places;
    }
};
