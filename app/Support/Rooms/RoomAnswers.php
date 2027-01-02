<?php

namespace App\Support\Rooms;

use App\Models\RoomSession;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What the people in a live room said about being recorded (#1939, ADR 0095 and 0101): one value of the cache for each person of a
 * session. Everything that is not a yes to the notice of today is a no, also a cache that is gone.
 *
 * An answer belongs to one place. Our server names each place that it signs, and a new place of the same person ends the answer of the
 * one before at once. So a yes on one device never counts for another one. One case is different: a person who is in the room with a yes,
 * and says yes at the door of a second device too. The first yes counts until the first device is out, because the second one can stay
 * at its door. A no of any of the two ends both at once.
 *
 * The page counts its answers. The one with the highest number of the place counts, in whatever order they arrive.
 *
 * Nobody else reads an answer: it is not on the media server, in no table, in no log and in no job. RecorderList gives the recorder the
 * people who said yes. The answers go with the session, and some minutes after the person.
 *
 * Never call it inside a transaction: the lock is a row when the cache is the database.
 */
final class RoomAnswers
{
    private const int LOCK_SECONDS = 10;

    private const int LOCK_WAIT_SECONDS = 3;

    /**
     * The highest number of an answer: far above what a person can press
     */
    public const int MOST_ANSWERS = 1_000_000;

    /**
     * How many places of a person keep their number
     */
    private const int MOST_PLACES = 10;

    /**
     * This person gets a new place: the answer of the one before is over, but not the yes of the place that they are in the room with,
     * when they said yes here too
     *
     * @param  bool|null  $isYes  What they answered at the door. Null: nothing
     * @param  bool  $isAgain  The page came back by itself after a lost connection: the yes is still the one of before
     * @param  string|null  $there  The place that they are in the room with now
     * @param  bool  $isMove  The same device goes to another room of the session (ADR 0106): what they said on it is still the one of before
     * @return array{string, RoomAnswer|null, bool|null} The name of the new place, the answer of the one before, and what counts now
     *
     * @throws LockTimeoutException
     */
    public static function begin(RoomSession $session, string $cuid, ?bool $isYes, bool $isAgain = false, ?string $there = null, bool $isMove = false): array
    {
        $before = null;
        $place = Str::lower(Str::random(24));
        self::inOrder($session, $cuid, static function () use ($session, $cuid, $place, &$isYes, $isAgain, $there, $isMove, &$before): void {
            $before = self::of($session, $cuid);
            $numbers = $before === null ? [] : self::numbersOf($before);
            // The place that this device had is the last one that was signed. A yes of another device is not for this one, and a no is for each
            $mine = $isMove ? $before?->for((string) array_key_last($numbers)) : $before;
            $isYes ??= $isMove ? $mine?->said() ?? ($before?->isYes === false ? false : null) : null;
            if ($isAgain && $before?->mayBeRepeated() !== true) {
                // Nobody pressed anything: a no on another device, or "Take me out" (#1941), stays
                $isYes = $isYes === true ? null : $isYes;
            }
            $agreedAt = ($isAgain || $isMove) && $mine?->mayBeRecorded() === true ? $mine->agreedAt : CarbonImmutable::now();
            // A page that comes back by itself is the same one: its connection of before is over
            $kept = $isAgain || $there === null ? null : $before?->for($there);
            self::write($session, $cuid, $isYes === true
                ? new RoomAnswer($place, 0, true, RecordingNotice::version(), $agreedAt, before: $numbers, kept: $kept?->mayBeRecorded() === true ? $kept : null)
                : new RoomAnswer($place, 0, $isYes, before: $numbers, isByTeam: $before?->isByTeam === true));
        });

        return [$place, $before, $isYes];
    }

    /**
     * Write an answer of this place. A yes is always to the notice of today: the caller compared the versions
     *
     * @param  bool  $isThere  The person is in the room with this place now. Another place that they got since is not used, and gives way
     * @param  bool  $isAgain  The page repeats a yes of before by itself: it never comes after a no of another place
     * @return bool False: the person has another place now, a newer answer of this place counts already, or the yes to repeat does not
     *              count any more
     *
     * @throws LockTimeoutException
     */
    public static function say(RoomSession $session, string $cuid, string $place, int $number, bool $isYes, ?RecordedScreen $screen = null, bool $isThere = false, bool $isAgain = false): bool
    {
        $isWritten = false;
        self::inOrder($session, $cuid, static function () use ($session, $cuid, $place, $number, $isYes, $screen, $isThere, $isAgain, &$isWritten): void {
            $before = self::of($session, $cuid);
            $numbers = $before === null ? [] : self::numbersOf($before);
            if ($number <= ($numbers[$place] ?? 0)) {
                return;
            }
            if ($before?->place !== $place && ! $isThere) {
                // The answer of another place stays. This number counts all the same: nothing older of this place comes after it
                if ($before !== null) {
                    self::write($session, $cuid, new RoomAnswer($before->place, $before->number, $before->isYes, $before->notice, $before->agreedAt, $before->screen, [...$before->before, $place => $number], $before->kept?->place === $place ? null : $before->kept, $before->isByTeam));
                }

                return;
            }
            $mine = $before?->for($place);
            if ($isYes && $isAgain && $mine?->mayBeRepeated() !== true) {
                return;
            }
            $isWritten = true;
            self::write($session, $cuid, $isYes
                // The time of the yes is the one of the first word, also when a shared screen changes
                ? new RoomAnswer($place, $number, true, RecordingNotice::version(), $mine?->mayBeRecorded() === true ? $mine->agreedAt : CarbonImmutable::now(), $screen, $numbers, $before?->place === $place ? $before->kept : null)
                : new RoomAnswer($place, $number, false, before: $numbers, isByTeam: $before?->isByTeam === true));
        });

        return $isWritten;
    }

    /**
     * A yes did not reach the recorder: it never begins later by itself
     *
     * @throws LockTimeoutException
     */
    public static function takeBack(RoomSession $session, string $cuid, string $place, int $number): void
    {
        self::inOrder($session, $cuid, static function () use ($session, $cuid, $place, $number): void {
            $now = self::of($session, $cuid);
            if ($now !== null && $now->place === $place && $now->number === $number) {
                self::write($session, $cuid, new RoomAnswer($place, $number, before: $now->before));
            }
        });
    }

    /**
     * A no of this person that comes from outside the room (#1941): for each place that they have, also one that they do not use yet
     *
     * @param  bool  $isByTeam  The people who run the event said it: the page of the person says so
     * @return CarbonImmutable|null When they said the last yes that ends here. Null: there was none
     *
     * @throws LockTimeoutException
     */
    public static function end(RoomSession $session, string $cuid, bool $isByTeam = false): ?CarbonImmutable
    {
        $last = null;
        self::inOrder($session, $cuid, static function () use ($session, $cuid, $isByTeam, &$last): void {
            $before = self::of($session, $cuid);
            if ($before !== null) {
                $last = max($before->agreedAt, $before->kept?->agreedAt);
                self::write($session, $cuid, new RoomAnswer($before->place, $before->number, false, before: self::numbersOf($before), isByTeam: $isByTeam));
            }
        });

        return $last;
    }

    public static function of(RoomSession $session, string $cuid): ?RoomAnswer
    {
        return self::ofAll($session, [$cuid])[$cuid] ?? null;
    }

    /**
     * @param  list<string>  $cuids
     * @return array<string, RoomAnswer>
     */
    public static function ofAll(RoomSession $session, array $cuids): array
    {
        $keys = [];
        foreach ($cuids as $cuid) {
            $keys[self::key($session, $cuid)] = $cuid;
        }
        $answers = [];
        foreach ($keys === [] ? [] : Cache::many(array_keys($keys)) as $key => $stored) {
            $answer = null;
            // The yes that is kept comes first: it is a part of the answer. Null: it is not an answer of ours
            foreach ([is_array($stored) ? $stored['kept'] ?? null : null, $stored] as $one) {
                if (! is_array($one) || ! is_string($one['place'] ?? null) || ! is_int($one['number'] ?? null)) {
                    $answer = null;

                    continue;
                }
                $at = $one['at'] ?? null;
                $screen = is_array($one['screen'] ?? null) ? $one['screen'] : [];
                [$recording, $track, $sound] = [$screen[0] ?? null, $screen[1] ?? null, $screen[2] ?? null];
                $answer = new RoomAnswer(
                    $one['place'],
                    $one['number'],
                    is_bool($one['yes'] ?? null) ? $one['yes'] : null,
                    is_string($one['notice'] ?? null) ? $one['notice'] : '',
                    is_int($at) ? CarbonImmutable::createFromTimestampMsUTC($at) : null,
                    is_string($recording) && is_string($track) ? new RecordedScreen($recording, $track, is_string($sound) ? $sound : null) : null,
                    array_filter(is_array($one['before'] ?? null) ? $one['before'] : [], static fn ($number, $place): bool => is_int($number) && is_string($place), ARRAY_FILTER_USE_BOTH),
                    $answer,
                    ($one['team'] ?? null) === true,
                );
            }
            if ($answer !== null) {
                $answers[$keys[$key]] = $answer;
            }
        }

        return $answers;
    }

    /**
     * These people are there: their answers stay as long as they do
     *
     * @param  list<string>  $cuids
     */
    public static function keep(RoomSession $session, array $cuids): void
    {
        foreach ($cuids as $cuid) {
            Cache::touch(self::key($session, $cuid), RoomNote::MINUTES * 60);
        }
    }

    /**
     * The session is over
     *
     * @param  list<string>  $cuids
     */
    public static function forget(RoomSession $session, array $cuids): void
    {
        foreach ($cuids as $cuid) {
            Cache::forget(self::key($session, $cuid));
        }
    }

    /**
     * @return array<string, int>
     */
    private static function numbersOf(RoomAnswer $answer): array
    {
        return [...$answer->before, $answer->place => $answer->number];
    }

    private static function write(RoomSession $session, string $cuid, RoomAnswer $answer): void
    {
        $kept = $answer->kept === null ? null : self::stored($answer->kept);
        Cache::put(self::key($session, $cuid), [...self::stored($answer), 'kept' => $kept], RoomNote::MINUTES * 60);
    }

    /**
     * @return array{place: string, number: int, yes: bool|null, notice: string, at: int|null, before: array<string, int>, screen: array{string, string, string|null}|null, team: bool}
     */
    private static function stored(RoomAnswer $answer): array
    {
        return [
            'place' => $answer->place,
            'number' => $answer->number,
            'yes' => $answer->isYes,
            'notice' => $answer->notice,
            'at' => $answer->agreedAt?->getTimestampMs(),
            'before' => array_slice($answer->before, -self::MOST_PLACES, null, true),
            'screen' => $answer->screen === null ? null : [$answer->screen->recording, $answer->screen->track, $answer->screen->sound],
            'team' => $answer->isByTeam,
        ];
    }

    /**
     * @param  Closure(): void  $change
     *
     * @throws LockTimeoutException
     */
    private static function inOrder(RoomSession $session, string $cuid, Closure $change): void
    {
        Cache::lock(self::key($session, $cuid).':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $change);
    }

    private static function key(RoomSession $session, string $cuid): string
    {
        return "rooms:answer:{$session->cuid}:{$cuid}";
    }
}
