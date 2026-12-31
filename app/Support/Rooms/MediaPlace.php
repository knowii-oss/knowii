<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiMediaSource;
use InvalidArgumentException;

/**
 * The right of one person to be in one room (ADR 0092, point 3): what our server signs. It gives no right to act on others
 */
final readonly class MediaPlace
{
    /**
     * How long a place opens the room. The connection that it opened goes on after it
     */
    public const int SECONDS = 120;

    /**
     * After this time a place opens nothing: the media server accepts it for a minute more, for the clock of another server
     */
    public const int OPENS_SECONDS = self::SECONDS + 60;

    /**
     * @param  list<KnowiiMediaSource>  $sources  What the person may send. Empty: they only see and hear
     * @param  string  $id  The name of this place (#1939): the media server gives it back with the person, and the page cannot change it. "": it has none
     * @param  int|null  $hand  Since when the hand of the person is up (#1935), in milliseconds since 1970. Null: it is down
     *
     * @throws InvalidArgumentException
     */
    public function __construct(public string $room, public string $identity, public array $sources, public string $id = '', public ?int $hand = null)
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);
    }
}
