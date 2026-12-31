<?php

namespace App\Enums;

/**
 * Why a replay waits for its film, or has none (#1939): `replays.failed_reason`. A film that waits for the reason of a machine counts no try
 *
 * WARNING: aligned with replays_reason_check (2027_01_14_100000_add_the_film_to_replays)
 */
enum KnowiiFilmProblem: string
{
    /**
     * It waits: the server or the storage of the community has too little space
     */
    case NoSpace = 'no_space';
    /**
     * It waits: the film maker does not answer
     */
    case NoAnswer = 'no_answer';
    /**
     * It waits: the place of the films does not answer
     */
    case NoPlace = 'no_place';
    /**
     * It waits for the next try, or no try is left
     */
    case Broken = 'broken';
    /**
     * No file of the recording can be read, or nobody is in it
     */
    case Empty = 'empty';
    /**
     * The files of the recording were deleted before the film was there
     */
    case Expired = 'expired';

    /**
     * The words of the film maker: `disk`, `empty` and `broken`. A newer one can say another word
     */
    public static function ofWord(string $word): self
    {
        return match ($word) {
            'disk' => self::NoSpace,
            'empty' => self::Empty,
            default => self::Broken,
        };
    }
}
