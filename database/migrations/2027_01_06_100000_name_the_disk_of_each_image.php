<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The row of an image names its disk (#1945), as the rows of an upload, a course file and a film do:
 *
 * - `users.avatar_disk`, next to the path of the avatar;
 * - `resources.cover_image_disk` and `resources.favicon_disk`, next to the paths of the cover and of the icon;
 * - `community_resources.captured_images_disk`: one disk for all the images of the captured article. An article without an
 *   image names none.
 *
 * The images of before are on the disk that the setting names. A name that the configuration does not have stops the migration
 * before its first change. A check then holds that an image has a disk. It is added
 * `NOT VALID`, then validated in a step of its own (the model is add_notice_to_chat_messages), and the rows are filled again
 * in between, for an image that came after the first time. Each step can run again, so a run that stopped goes on.
 *
 * The way back stops before its first change when a row names another disk than the setting.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /**
     * Table, column of the disk, the rows that have an image
     */
    private const array DISKS = [
        ['users', 'avatar_disk', 'avatar_path IS NOT NULL'],
        ['resources', 'cover_image_disk', 'cover_image_path IS NOT NULL'],
        ['resources', 'favicon_disk', 'favicon_path IS NOT NULL'],
        // Null bytes: not measured yet (`uploads:measure`), so there can be images
        ['community_resources', 'captured_images_disk', 'captured_images_bytes IS DISTINCT FROM 0'],
    ];

    public function up(): void
    {
        $disk = self::diskOfTheSetting();
        if (config('filesystems.disks.'.$disk) === null) {
            throw new RuntimeException("The disk \"{$disk}\" (UPLOADS_DISK) is not in config/filesystems.php. Set UPLOADS_DISK to the disk that holds the images, then run the migration again. Nothing is changed yet.");
        }

        foreach (self::DISKS as [$table, $column, $hasImage]) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS {$column} varchar(255)");
            $fill = static fn (): int => DB::update("UPDATE {$table} SET {$column} = ? WHERE {$column} IS NULL AND {$hasImage}", [$disk]);

            $fill();
            $check = "{$table}_{$column}_check";
            if (! DB::table('pg_constraint')->whereRaw('conrelid = ?::regclass', [$table])->where('conname', $check)->exists()) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$check} CHECK ({$column} IS NOT NULL OR NOT ({$hasImage})) NOT VALID");
            }
            $fill();
            DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$check}");
        }
    }

    public function down(): void
    {
        // The code of before finds every image on the disk of the setting
        $disk = self::diskOfTheSetting();
        foreach (self::DISKS as [$table, $column]) {
            if (Schema::hasColumn($table, $column) && DB::table($table)->where($column, '!=', $disk)->exists()) {
                throw new RuntimeException("Images of the table \"{$table}\" are on another disk than \"{$disk}\" (UPLOADS_DISK), and the version of before finds none of them there. Move them to this disk first. Nothing is changed yet.");
            }
        }

        // The check of a column goes with it
        foreach (self::DISKS as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} DROP COLUMN IF EXISTS {$column}");
        }
    }

    private static function diskOfTheSetting(): string
    {
        // The second name is the one of a stored configuration of before (`php artisan config:cache`)
        $disk = config('filesystems.settings_of_before.UPLOADS_DISK') ?? config('filesystems.uploads_disk');

        return is_string($disk) && $disk !== '' ? $disk : 'public';
    }
};
