<?php

namespace App\Support\Files;

/**
 * The check `storage` of `app:health` (#1943, ADR 0100): the added places. An instance with the places of today only has no line. It is a
 * warning in a full run: a place that is closed never stops a start or an update.
 */
final class StorageCheck
{
    public const string NOTHING_TO_CHECK = 'This instance has the places of today only (STORAGE_PLACES is empty). Nothing was checked.';

    public static function applies(): bool
    {
        return config()->array('filesystems.added_places', []) !== [] || self::settings() !== [];
    }

    /**
     * Every problem in one line, or null
     */
    public static function problem(): ?string
    {
        $problems = self::settings();
        /** @var array<string, array{holds: string, problem: ?string}> $places */
        $places = config()->array('filesystems.added_places', []);
        foreach ($places as $name => $place) {
            $problems[] = $place['problem'] ?? "The place \"{$name}\" is closed until its check: php artisan storage:check {$name}";
        }

        return $problems === [] ? null : implode(' Also: ', array_map(static fn (string $problem): string => preg_match('/[.?!]\z/', $problem) === 1 ? $problem : $problem.'.', $problems));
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
