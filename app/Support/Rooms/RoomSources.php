<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\RoomRefusedException;
use App\Exceptions\RoomScreenTakenException;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;

/**
 * What a person may send in a live room beside the microphone: a camera (#1933), at most ROOMS_MAX_CAMERAS in one session, and a
 * shared screen with its sound (#1934), one in one session. A place gives none of them. A person asks for the right when they turn
 * theirs on, and our server tells the media server.
 *
 * No number is stored: the people who are there now are counted, each time and under one lock for the session. A camera or a screen
 * counts
 *
 * - while it is sent, and
 * - for SECONDS_TO_START after the right was given: a note in the cache, because the picture comes some moments later.
 *
 * So a camera that goes off, a person who leaves and a connection that ends are free for somebody else, also when the media server
 * did not answer in between. A right that nobody uses is taken back when somebody else needs it, so there are never more rights than
 * the most.
 *
 * The note says who has a right of our server now, and only that right holds. The media server renews the place of a connected person
 * with the rights of that moment, so somebody can come in with a right of before: trim() takes back each one that is not in the note.
 * A shared screen that the team ended stays ended until the person asks again.
 *
 * The media server replaces the whole permission of a person at each change. So a change of one right names the other ones again, and
 * the camera and the screen share this lock.
 */
final class RoomSources
{
    /**
     * How long a right counts before the picture comes. The first one comes within some seconds, also on a slow phone
     */
    public const int SECONDS_TO_START = 30;

    private const int MOST_SCREENS = 1;

    /**
     * Longer than the calls of one change take at most
     */
    private const int LOCK_SECONDS = 15;

    private const int LOCK_WAIT_SECONDS = 3;

    /**
     * What a person asks for, one at a time
     */
    private const array ASKED = [KnowiiMediaSource::Camera, KnowiiMediaSource::Screen];

    /**
     * Give this person the right to send a camera, or take it back
     *
     * @throws ModelNotFoundException<Event> The person may not join, or is not in the room
     * @throws RoomRefusedException The most cameras are on
     * @throws MediaServerException|LockTimeoutException
     */
    public static function turnCamera(User $user, Event $event, bool $isOn): void
    {
        self::turn($user, $event, KnowiiMediaSource::Camera, $isOn, null);
    }

    /**
     * Give this person the right to share a screen, or take it back. Somebody else who shares loses it only when this person named them:
     * a third person who took the place meanwhile keeps it
     *
     * @param  string|null  $insteadOf  The cuid of the person whose shared screen ends for this one
     *
     * @throws ModelNotFoundException<Event> The person may not join, or is not in the room
     * @throws RoomScreenTakenException Somebody else shares
     * @throws MediaServerException|LockTimeoutException
     */
    public static function turnScreen(User $user, Event $event, bool $isOn, ?string $insteadOf = null): void
    {
        self::turn($user, $event, KnowiiMediaSource::Screen, $isOn, $insteadOf);
    }

    /**
     * End the shared screen of a person, and the right to go on with it. They can ask for it again
     *
     * @throws LockTimeoutException
     */
    public static function endScreen(RoomSession $session, string $cuid): void
    {
        self::inOrder($session, static fn () => self::takeBack($session, $cuid, KnowiiMediaSource::Screen));
    }

    /**
     * This person left: a right of some seconds ago counts no longer, also when they come back at once
     */
    public static function left(RoomSession $session, string $cuid): void
    {
        if (! self::isNoted($session, $cuid)) {
            return;
        }
        try {
            self::inOrder($session, static function () use ($session, $cuid): void {
                foreach (self::ASKED as $what) {
                    self::forget($session, $cuid, $what);
                }
            });
        } catch (LockTimeoutException) {
            // They are out already, and the next check takes them out of the note
        }
    }

    /**
     * The session ended: nothing says any more who had a camera
     */
    public static function forgetAll(RoomSession $session): void
    {
        Cache::forget(self::key($session));
    }

    /**
     * Only a right that our server gave, and did not take back, holds. When more people have one than the most, the ones who do not send
     * lose it first, then the ones who came last. Called when somebody comes or goes, and each minute
     *
     * @param  list<MediaPerson>  $people  Who is there, as the caller just read it
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function trim(RoomSession $session, array $people): void
    {
        foreach (self::ASKED as $what) {
            $with = self::withRight($people, $what);
            $given = self::given($session)[$what->value];
            if (count($with) <= self::most($what) && ! array_any($with, static fn (MediaPerson $person): bool => ! isset($given[$person->identity]))) {
                continue;
            }
            self::inOrder($session, static function () use ($session, $what): void {
                $given = self::given($session)[$what->value];
                $people = self::withRight(app(MediaServer::class)->people($session->room_name), $what);
                usort($people, static fn (MediaPerson $a, MediaPerson $b): int => [self::isOn($b, $what, $given), $a->joinedAt] <=> [self::isOn($a, $what, $given), $b->joinedAt]);
                $left = self::most($what);
                foreach ($people as $person) {
                    if (isset($given[$person->identity]) && $left > 0) {
                        $left--;

                        continue;
                    }
                    self::forget($session, $person->identity, $what);
                    self::allow($session, $person, $what, false);
                }
            });
        }
        self::tidy($session, $people);
    }

    /**
     * The note keeps the people who are there with their right, and the ones who got it some seconds ago
     *
     * @param  list<MediaPerson>  $people
     */
    private static function tidy(RoomSession $session, array $people): void
    {
        if (array_filter(self::given($session)) === []) {
            return;
        }
        try {
            self::inOrder($session, static function () use ($session, $people): void {
                $given = self::given($session);
                foreach (self::ASKED as $what) {
                    $with = array_flip(array_column(self::withRight($people, $what), 'identity'));
                    $given[$what->value] = array_filter($given[$what->value], static fn (int $at, string $cuid): bool => isset($with[$cuid]) || self::isFresh($at), ARRAY_FILTER_USE_BOTH);
                }
                self::keep($session, $given);
            });
        } catch (LockTimeoutException) {
            // Somebody asks for a right now: that writes the note too
        }
    }

    /**
     * @throws ModelNotFoundException<Event>|RoomRefusedException|RoomScreenTakenException|MediaServerException|LockTimeoutException
     */
    private static function turn(User $user, Event $event, KnowiiMediaSource $what, bool $isOn, ?string $insteadOf): void
    {
        $session = RoomSessions::openOf($event);
        if ($session === null) {
            // Nothing to turn off
            throw_if($isOn, RoomRights::notFound($event));

            return;
        }
        self::inOrder($session, static function () use ($session, $user, $event, $what, $isOn, $insteadOf): void {
            if (! $isOn) {
                self::takeBack($session, $user->cuid, $what);

                return;
            }

            $people = app(MediaServer::class)->people($session->room_name);
            if (! in_array($user->cuid, MediaPerson::counted($people), true)) {
                throw RoomRights::notFound($event);
            }
            $person = array_find($people, static fn (MediaPerson $person): bool => $person->identity === $user->cuid);
            self::makeRoom($session, array_values(array_filter($people, static fn (MediaPerson $person): bool => $person->identity !== $user->cuid)), $what, $insteadOf);

            $given = self::given($session);
            $given[$what->value][$user->cuid] = now()->getTimestamp();
            self::keep($session, $given);
            if ($person === null || ! self::allow($session, $person, $what, true)) {
                // They left meanwhile
                throw RoomRights::notFound($event);
            }
            RoomTurnedOff::forget($session, $user->cuid, $what);
        });
    }

    /**
     * One camera, or the screen, is free after it, or it throws and nobody lost a right
     *
     * @param  list<MediaPerson>  $others
     *
     * @throws RoomRefusedException|RoomScreenTakenException|MediaServerException
     */
    private static function makeRoom(RoomSession $session, array $others, KnowiiMediaSource $what, ?string $insteadOf): void
    {
        $given = self::given($session)[$what->value] ?? [];
        $on = [];
        $before = [];
        $unused = [];
        foreach ($others as $person) {
            if (self::isOn($person, $what, $given)) {
                if ($what === KnowiiMediaSource::Screen && $person->identity === $insteadOf) {
                    $before[] = $person;
                } else {
                    $on[] = $person;
                }
            } elseif ($person->maySend($what)) {
                $unused[] = $person;
            }
        }
        $most = self::most($what);
        if (count($on) >= $most) {
            throw $what === KnowiiMediaSource::Screen ? RoomScreenTakenException::by($on[0]->identity) : new RoomRefusedException(self::words($most));
        }
        foreach ([...$before, ...array_slice($unused, 0, max(0, count($on) + count($unused) + 1 - $most))] as $person) {
            // Without an answer they keep it, and the caller gets nothing
            self::allow($session, $person, $what, false);
            self::forget($session, $person->identity, $what);
        }
    }

    /**
     * First the note: the right counts no longer, whatever the media server answers
     *
     * @throws MediaServerException
     */
    private static function takeBack(RoomSession $session, string $cuid, KnowiiMediaSource $what): void
    {
        self::forget($session, $cuid, $what);
        $person = array_find(app(MediaServer::class)->people($session->room_name), static fn (MediaPerson $person): bool => $person->identity === $cuid);
        if ($person?->maySend($what) === true) {
            self::allow($session, $person, $what, false);
        }
    }

    /**
     * @param  Closure(): void  $change
     *
     * @throws LockTimeoutException
     */
    private static function inOrder(RoomSession $session, Closure $change): void
    {
        Cache::lock(self::key($session).':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $change);
    }

    private static function most(KnowiiMediaSource $what): int
    {
        return $what === KnowiiMediaSource::Screen ? self::MOST_SCREENS : RoomsSettings::maxCameras();
    }

    /**
     * @param  list<MediaPerson>  $people
     * @return list<MediaPerson>
     */
    private static function withRight(array $people, KnowiiMediaSource $what): array
    {
        return array_values(array_filter($people, static fn (MediaPerson $person): bool => ! $person->isHidden && $person->maySend($what)));
    }

    /**
     * Whether this camera or this screen counts: it is sent, or the right came some seconds ago
     *
     * @param  array<string, int>  $given
     */
    private static function isOn(MediaPerson $person, KnowiiMediaSource $what, array $given): bool
    {
        return self::isFresh($given[$person->identity] ?? 0) || $person->track($what)?->isMuted === false;
    }

    private static function isFresh(int $givenAt): bool
    {
        return $givenAt > now()->getTimestamp() - self::SECONDS_TO_START;
    }

    private static function isNoted(RoomSession $session, string $cuid): bool
    {
        return array_any(self::given($session), static fn (array $given): bool => isset($given[$cuid]));
    }

    /**
     * The whole permission of this person, with one right more or less
     *
     * @return bool False: the person is not there
     *
     * @throws MediaServerException
     */
    private static function allow(RoomSession $session, MediaPerson $person, KnowiiMediaSource $what, bool $isAllowed): bool
    {
        $sources = RoomPlaces::SOURCES;
        $given = self::given($session);
        foreach (self::ASKED as $one) {
            if ($one === $what ? $isAllowed : $person->maySend($one) && isset($given[$one->value][$person->identity])) {
                // The sound of a shared screen goes with it
                array_push($sources, $one, ...($one === KnowiiMediaSource::Screen ? [KnowiiMediaSource::ScreenSound] : []));
            }
        }

        return app(MediaServer::class)->allow(new MediaPlace($session->room_name, $person->identity, $sources));
    }

    /**
     * Who has a right of our server, and when they got it
     *
     * @return array{camera: array<string, int>, screen_share: array<string, int>}
     */
    private static function given(RoomSession $session): array
    {
        $stored = Cache::get(self::key($session));
        $given = ['camera' => [], 'screen_share' => []];
        foreach (array_keys($given) as $what) {
            foreach (is_array($stored) && is_array($stored[$what] ?? null) ? $stored[$what] : [] as $cuid => $at) {
                if (is_int($at)) {
                    $given[$what][(string) $cuid] = $at;
                }
            }
        }

        return $given;
    }

    private static function forget(RoomSession $session, string $cuid, KnowiiMediaSource $what): void
    {
        $given = self::given($session);
        if (isset($given[$what->value][$cuid])) {
            unset($given[$what->value][$cuid]);
            self::keep($session, $given);
        }
    }

    /**
     * @param  array<string, array<string, int>>  $given
     */
    private static function keep(RoomSession $session, array $given): void
    {
        $given = array_filter($given);
        if ($given === []) {
            Cache::forget(self::key($session));
        } else {
            // The check of each minute writes it again
            Cache::put(self::key($session), $given, RoomNote::MINUTES * 60);
        }
    }

    private static function key(RoomSession $session): string
    {
        return 'rooms:sources:'.$session->cuid;
    }

    private static function words(int $most): string
    {
        return ($most === 1 ? '1 camera is on' : "{$most} cameras are on").', and that is the most. You can still speak and see the others.';
    }
}
