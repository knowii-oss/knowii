<?php

namespace App\Support\Rooms;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A room of the media server
 */
final readonly class MediaRoom
{
    /**
     * The longest name that the media server takes
     */
    public const int NAME_MAX_LENGTH = 256;

    /**
     * @param  string  $mark  What everybody in the room reads about it (MediaServer::markRoom)
     */
    public function __construct(public string $name, public CarbonImmutable $madeAt, public string $mark = '') {}

    /**
     * The media server would make a room without a name: both implementations of the contract refuse it here
     *
     * @throws InvalidArgumentException
     */
    public static function checkName(string $room): void
    {
        if ($room === '' || strlen($room) > self::NAME_MAX_LENGTH || ! mb_check_encoding($room, 'UTF-8')) {
            throw new InvalidArgumentException('The name of a room has 1 to '.self::NAME_MAX_LENGTH.' characters.');
        }
    }

    /**
     * For the media server, 0 people means a room without a limit
     *
     * @throws InvalidArgumentException
     */
    public static function checkSize(int $maxPeople): void
    {
        if ($maxPeople < 1) {
            throw new InvalidArgumentException('A room is for 1 person or more.');
        }
    }
}
