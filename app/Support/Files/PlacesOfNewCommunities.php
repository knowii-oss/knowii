<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use App\Models\StoragePlace;

/**
 * Where the files of a new community go (#1943, ADR 0100): the settings STORAGE_COURSE_FILES and STORAGE_FILMS. It asks the settings and
 * the database, and never a disk: a new community waits for no disk, and it gets a place that passed its check also while this disk is
 * away. A wrong setting gives the place of today, and `app:health` says so.
 */
final class PlacesOfNewCommunities
{
    /**
     * The settings by their kind of file. WARNING: aligned with `places_of_new_communities` of config/filesystems.php
     */
    private const array SETTINGS = ['course_files' => 'STORAGE_COURSE_FILES', 'films' => 'STORAGE_FILMS', 'images' => 'STORAGE_IMAGES'];

    /**
     * The columns of `communities` that are not the ones of today
     *
     * @return array<string, string>
     */
    public static function columns(): array
    {
        $columns = [];
        foreach (self::named() as $kind => $place) {
            $column = KnowiiFileKind::from($kind)->column();
            if ($column !== null && self::problemOf($kind, $place) === null) {
                $columns[$column] = $place;
            }
        }

        return $columns;
    }

    /**
     * The settings that name this place, for the list of what still names it
     *
     * @param  bool  $onlyWorking  Without the ones that send nothing there, because something is wrong
     * @return list<string>
     */
    public static function settingsThatName(string $place, bool $onlyWorking = false): array
    {
        return array_values(array_intersect_key(self::SETTINGS, array_filter(self::named(), static fn (string $named, string $kind): bool => $named === $place && (! $onlyWorking || self::problemOf($kind, $place) === null), ARRAY_FILTER_USE_BOTH)));
    }

    /**
     * @return list<string>
     */
    public static function problems(): array
    {
        $named = self::named();

        return array_values(array_filter(array_map(self::problemOf(...), array_keys($named), $named)));
    }

    /**
     * What the operator wrote, by the kind of file
     *
     * @return array<string, string>
     */
    private static function named(): array
    {
        // During an update, the stored configuration can be the one of the release before
        /** @var array<string, string|bool|null> $settings */
        $settings = config('filesystems.places_of_new_communities', []);

        return array_filter(array_map(PlaceSettings::word(...), array_intersect_key($settings, self::SETTINGS)), static fn (string $place): bool => $place !== '');
    }

    private static function problemOf(string $kind, string $place): ?string
    {
        $setting = self::SETTINGS[$kind];
        /** @var array<string, array{holds: string, problem: ?string}> $added */
        $added = config()->array('filesystems.added_places', []);
        $row = isset($added[$place]) ? StoragePlace::query()->where('name', $place)->first(['holds']) : null;
        $why = match (true) {
            $kind === KnowiiFileKind::Images->value => 'and this version keeps images in storage/app/public',
            ! FilePlaces::has($place) => 'and STORAGE_PLACES does not have this name',
            ! in_array($place, FilePlaces::holding(KnowiiFileKind::from($kind)), true) => 'and this place holds other files',
            ! isset($added[$place]) => null,
            $added[$place]['problem'] !== null => 'and the settings of this place are wrong',
            $row === null => "and nobody checked this place: php artisan storage:check {$place}",
            $row->holds !== $added[$place]['holds'] => 'and this place holds other files since its first check',
            default => null,
        };

        return $why === null ? null : "{$setting} is ".json_encode(mb_strimwidth($place, 0, 40, '...'), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE).", {$why}. The files of new communities stay on the disk of the server.";
    }
}
