<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use App\Models\LooseFile;
use Illuminate\Support\Facades\DB;

/**
 * What names a place now (#1943, ADR 0100): the rows of files, and the communities whose new files go there. A place that something names
 * must stay in the settings.
 *
 * WARNING: each column of the database that names a place is here, `loose_files.place` too. PlacesInUseTest compares them
 */
final class PlacesInUse
{
    /**
     * The columns of the rows that have a file: table, column with the place, column with the bytes, column with the path. The images of an
     * article have a folder and no path
     */
    public const array FILES = [
        ['uploads', 'disk', 'stored_bytes', 'path'],
        ['course_materials', 'disk', 'size_bytes', 'path'],
        ['replays', 'disk', 'size_bytes', 'path'],
        ['community_resources', 'captured_images_disk', 'captured_images_bytes', null],
        ['resources', 'cover_image_disk', null, 'cover_image_path'],
        ['resources', 'favicon_disk', null, 'favicon_path'],
        ['users', 'avatar_disk', null, 'avatar_path'],
    ];

    /**
     * The number of rows and communities that name each place. A row can have more than one file: an image has its smaller versions
     *
     * @return array<string, array{files: int, bytes: int, communities: int}>
     */
    public static function all(): array
    {
        $all = [];
        $add = static function (string $place, int $files, int $bytes, int $communities) use (&$all): void {
            $all[$place] = ['files' => ($all[$place]['files'] ?? 0) + $files, 'bytes' => ($all[$place]['bytes'] ?? 0) + $bytes, 'communities' => ($all[$place]['communities'] ?? 0) + $communities];
        };
        foreach (self::FILES as [$table, $column, $bytes]) {
            $rows = DB::table($table)->whereNotNull($column)->groupBy($column)
                ->selectRaw("{$column} as place, count(*) as files, ".($bytes === null ? '0' : "coalesce(sum({$bytes}), 0)").' as bytes')->get();
            /** @var object{place: string, files: int, bytes: int|numeric-string} $row */
            foreach ($rows as $row) {
                $add($row->place, $row->files, (int) $row->bytes, 0);
            }
        }
        // A file that still has to go, or that somebody adds: nobody can delete it at a place that left the settings
        /** @var object{place: string, files: int} $row */
        foreach (LooseFile::query()->whereNull('gone_at')->toBase()->groupBy('place')->selectRaw('place, count(*) as files')->get() as $row) {
            $add($row->place, $row->files, 0, 0);
        }
        // One community counts once at a place, also when two of its kinds go there
        $columns = array_values(array_filter(array_map(static fn (KnowiiFileKind $kind): ?string => $kind->column(), KnowiiFileKind::cases())));
        foreach (DB::table('communities')->select($columns)->selectRaw('count(*) as communities')->groupBy($columns)->get() as $row) {
            /** @var non-empty-array<string, string|int> $places */
            $places = (array) $row;
            $communities = (int) $places['communities'];
            unset($places['communities']);
            foreach (array_unique($places) as $place) {
                $add((string) $place, 0, 0, $communities);
            }
        }

        return $all;
    }

    /**
     * What names a place, in words: "12 files and 1 community". Null: nothing
     *
     * @param  array{files: int, bytes: int, communities: int}|null  $use
     */
    public static function inWords(?array $use): ?string
    {
        $words = array_filter([
            ($use['files'] ?? 0) > 0 ? number_format($use['files']).($use['files'] === 1 ? ' file' : ' files') : null,
            ($use['communities'] ?? 0) > 0 ? number_format($use['communities']).($use['communities'] === 1 ? ' community' : ' communities') : null,
        ]);

        return $words === [] ? null : implode(' and ', $words);
    }
}
