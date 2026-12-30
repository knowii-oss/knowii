<?php

namespace App\Support\Files;

use App\Models\StoragePlace;
use App\Support\ByteSizes;
use App\Support\Films\MediaDisk;

/**
 * The check `storage` of `app:health` (#1943, ADR 0100): the added places. An instance with the places of today only has no line. It is a
 * warning in a full run: a place that is closed never stops a start or an update.
 */
final class StorageCheck
{
    public const string NOTHING_TO_CHECK = 'This instance has the places of today only (STORAGE_PLACES is empty). Nothing was checked.';

    /**
     * How long the problem that another server or container found stays in the answer. A check of the place takes it away before
     */
    private const int HOURS = 24;

    /**
     * It never throws: a database that does not answer has a line of its own
     */
    public static function applies(): bool
    {
        return config()->array('filesystems.added_places', []) !== [] || self::settings() !== []
            // The settings can be gone while files are still at a place
            || rescue(static fn (): bool => PlacesOfNewCommunities::problems() !== [] || self::left() !== [], false, false);
    }

    /**
     * Every problem in one line, or null
     */
    public static function problem(): ?string
    {
        $problems = [...self::settings(), ...PlacesOfNewCommunities::problems()];
        $rows = StoragePlace::query()->get()->keyBy('name');
        foreach (array_keys(config()->array('filesystems.added_places', [])) as $name) {
            $problem = PlaceState::of($name)->problem;
            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }
            $warning = self::warning($name);
            if ($warning !== null) {
                $problems[] = $warning;
            }
            $row = $rows->get($name);
            if ($row?->problem !== null && $row->problem_at?->isAfter(now()->subHours(self::HOURS)) === true && $row->problem_from !== gethostname()) {
                // Another container can see another folder under this name
                $problems[] = "At {$row->problem_at->toDateTimeString()}, {$row->problem_from} found another state than this container: {$row->problem} When it is repaired, php artisan storage:check {$name} takes this line away.";
            }
        }
        foreach (self::left() as $name => $use) {
            $problems[] = "The place \"{$name}\" is not in the settings, and ".PlacesInUse::inWords($use).' '.($use['files'] + $use['communities'] === 1 ? 'names' : 'name').' it. Write it in STORAGE_PLACES again. '.PlaceSettings::READ_AGAIN;
        }

        return $problems === [] ? null : implode(' Also: ', array_map(static fn (string $problem): string => preg_match('/[.?!]\z/', $problem) === 1 ? $problem : $problem.'.', $problems));
    }

    /**
     * What is wrong with a place that is open
     *
     * @param  int  $enough  The free bytes without a warning
     */
    public static function warning(string $name, int $enough = MediaDisk::MIN_FREE_BYTES): ?string
    {
        $folder = PlaceFolder::of($name);
        $free = $folder?->freeBytes();

        return match (true) {
            $folder !== null && is_dir($folder->root) && ! is_writable($folder->root) => "The place \"{$name}\" takes no new file: the user of the application cannot write in {$folder->root}. php artisan storage:check {$name} says more.",
            $folder?->isADiskOfItsOwn() === false => "The place \"{$name}\" is open, and it is on the disk of the server: no other disk is mounted at {$folder->root}. New files fill the disk of the server.",
            $free !== null && $free < $enough => "The place \"{$name}\" has ".ByteSizes::inWords($free).' free. When it is full, it takes no new file.',
            default => null,
        };
    }

    /**
     * The places that left the settings while something names them
     *
     * @return array<string, array{files: int, bytes: int, communities: int}>
     */
    private static function left(): array
    {
        return array_filter(PlacesInUse::all(), static fn (int|string $name): bool => ! FilePlaces::has((string) $name), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return list<string>
     */
    private static function settings(): array
    {
        /** @var list<string> $problems */
        $problems = config()->array('filesystems.place_problems', []);

        return $problems;
    }
}
