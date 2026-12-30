<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiMediaSource;
use App\Models\RoomSession;
use Illuminate\Support\Facades\Cache;

/**
 * What a person of the team turned off for somebody in the last minute (#1934). A connection that broke off at that moment did not hear
 * it: the page reads it here before a microphone or a shared screen goes on again by itself. In the cache only, and for that person only
 */
final class RoomTurnedOff
{
    /**
     * Longer than a page can need to notice a lost connection and to come back with everything that was on
     */
    public const int SECONDS = 60;

    private const array WHAT = [KnowiiMediaSource::Microphone, KnowiiMediaSource::Screen];

    public static function note(RoomSession $session, string $cuid, KnowiiMediaSource $what): void
    {
        Cache::put(self::key($session, $cuid, $what), true, self::SECONDS);
    }

    /**
     * The person asked for it again
     */
    public static function forget(RoomSession $session, string $cuid, KnowiiMediaSource $what): void
    {
        Cache::forget(self::key($session, $cuid, $what));
    }

    /**
     * @return list<'microphone'|'screen'>
     */
    public static function of(RoomSession $session, string $cuid): array
    {
        $isNoted = static fn (KnowiiMediaSource $what): bool => Cache::has(self::key($session, $cuid, $what));

        return array_map(
            static fn (KnowiiMediaSource $what): string => $what === KnowiiMediaSource::Screen ? 'screen' : 'microphone',
            array_values(array_filter(self::WHAT, $isNoted)),
        );
    }

    private static function key(RoomSession $session, string $cuid, KnowiiMediaSource $what): string
    {
        return "rooms:turned-off:{$session->cuid}:{$cuid}:{$what->value}";
    }
}
