<?php

namespace App\Support\Rooms;

use InvalidArgumentException;

/**
 * What the recorder may store of one connection (#1939, ADR 0101). A shared screen and its sound are named by their own tracks, so
 * a permission never goes over to the next screen
 */
final readonly class RecordedPerson
{
    /**
     * As media/internal/api/api.go reads them
     */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

    private const int MOST_SCREENS = 4;

    /**
     * @param  string  $session  The connection (MediaPerson): a yes never counts for another one
     * @param  list<string>  $screens  The tracks of the shared screen and of its sound
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $session,
        public string $person,
        public bool $microphone = false,
        public bool $camera = false,
        public array $screens = [],
    ) {
        foreach ([$session, $person, ...$screens] as $name) {
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException('A connection, a person and a track have a name of 1 to 64 letters, digits, "_" and "-".');
            }
        }
        if (count($screens) > self::MOST_SCREENS) {
            throw new InvalidArgumentException('A person shares '.self::MOST_SCREENS.' tracks of a screen or less.');
        }
    }
}
