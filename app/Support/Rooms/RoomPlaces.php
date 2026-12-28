<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\RoomChangedException;
use App\Exceptions\RoomRefusedException;
use App\Jobs\CheckRoomPlaces;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Features;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The places in the live rooms (#1931, ADR 0093): one is given to a person who may join, and it ends with the access.
 *
 * The rule is EventPolicy::joinRoom, asked again from the database, never "something changed". Each way to lose an access sends
 * the same question for every open session: LiveConnections (so a new caller of it has the rooms too), the actions that change
 * who reads the address of one event, the media server when somebody comes or goes, and `rooms:settle` each minute.
 *
 * The order when a place is given: the right, the note, the signature, then the right again. A loss that is stored before the
 * second question refuses the place. One that is stored after it finds the note, and the removal covers the moment of the
 * signature.
 */
final class RoomPlaces
{
    public const string NOT_OPEN_MESSAGE = 'The room is not open yet.';

    public const string TRY_AGAIN_MESSAGE = 'Your sign-in changed meanwhile. Try again.';

    /**
     * What everybody can send. Each of them starts with nothing on
     */
    private const array SOURCES = [KnowiiMediaSource::Microphone, KnowiiMediaSource::Camera, KnowiiMediaSource::Screen, KnowiiMediaSource::ScreenSound];

    /**
     * Give a place in the open session of the event
     *
     * @throws ModelNotFoundException<Event> The person may not join, or not any more
     * @throws RoomRefusedException The room is not open, or it is full
     * @throws RoomChangedException The sign-in or the room changed meanwhile
     * @throws MediaServerException|LockTimeoutException
     */
    public static function give(User $user, Event $event): RoomPlace
    {
        $askedAt = self::askedAt();
        $token = self::tokenId($user);
        RoomRights::assertJoins($user, $event);
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(self::NOT_OPEN_MESSAGE);
        $session = RoomSessions::withRoom($session);
        self::assertFree($user, $event, app(MediaServer::class)->people($session->room_name));

        if (! RoomNote::give($session, $user->cuid, $askedAt, $token)) {
            throw new RoomChangedException(self::TRY_AGAIN_MESSAGE);
        }
        $signed = app(MediaServer::class)->signPlace(new MediaPlace($session->room_name, $user->cuid, self::SOURCES));
        $expiresAt = now()->addSeconds(MediaPlace::SECONDS);

        // Everything again, from the database and not from what the request loaded
        $out = RoomNote::read($session)[$user->cuid]['out'] ?? null;
        if ($out !== null && $out >= $askedAt) {
            throw new RoomChangedException(self::TRY_AGAIN_MESSAGE);
        }
        $event = Event::query()->whereKey($event->id)->first() ?? throw RoomRights::notFound($event);
        $user = User::query()->whereKey($user->id)->first() ?? throw RoomRights::notFound($event);
        if ($token !== null && ! self::opens(PersonalAccessToken::query()->find($token))) {
            throw RoomRights::notFound($event);
        }
        RoomRights::assertJoins($user, $event);
        $open = RoomSessions::openOf($event);
        if ($open?->room_name !== $session->room_name) {
            if ($open === null) {
                RoomNote::forget($session);
            }
            throw $open === null ? new RoomRefusedException(self::NOT_OPEN_MESSAGE) : new RoomChangedException('The room changed meanwhile. Try again.');
        }

        return new RoomPlace(RoomsSettings::publicUrl(), $signed, $expiresAt);
    }

    /**
     * A person goes out of the room by themselves: the media server closes their connection, and the place opens nothing any more.
     * They can take a new one
     *
     * @throws ModelNotFoundException<Event>
     * @throws MediaServerException
     */
    public static function leave(User $user, Event $event): void
    {
        RoomRights::assertJoins($user, $event);
        $session = RoomSessions::openOf($event);
        if ($session !== null) {
            app(MediaServer::class)->removePerson($session->room_name, $user->cuid);
        }
    }

    /**
     * Take out everybody who may not be in this session any more: the people who are there, and the ones who got a place in the
     * last minutes
     *
     * @return list<MediaPerson> The people who stay
     *
     * @throws MediaServerException|LockTimeoutException No answer: the note stays, so nobody is forgotten, and the run stops at the first call
     */
    public static function check(RoomSession $session, bool $looksAgain = true): array
    {
        try {
            $people = app(MediaServer::class)->people($session->room_name);
        } catch (MediaServerException $exception) {
            RoomNote::keep($session);
            throw $exception;
        }

        $there = array_flip(array_column($people, 'identity'));
        $entries = RoomNote::seen($session, $people);
        // Only the places that can be in use: somebody who is not there and holds none is nobody to take out
        $entries = array_filter($entries, static fn (array $entry, string $cuid): bool => isset($there[$cuid]) || $entry['given'] !== null, ARRAY_FILTER_USE_BOTH);
        $lost = self::withoutRight($session, $entries);
        $taken = [];
        try {
            foreach ($lost as $cuid) {
                app(MediaServer::class)->removePerson($session->room_name, $cuid);
                $taken[$cuid] = $entries[$cuid]['given'];
            }
        } catch (MediaServerRejectedException) {
            // The same call gets the same answer the next time: a room under another name, for which nobody holds a place
            RoomSessions::renew($session, true);

            return [];
        } finally {
            RoomNote::taken($session, $taken);
        }

        // Somebody who came in at the same moment as the removal is seen by one more look, also a person who was not there before
        if ($looksAgain && $taken !== []) {
            CheckRoomPlaces::dispatch($session->cuid, true)->delay(1);
        }

        return array_values(array_filter($people, static fn (MediaPerson $person): bool => ! array_key_exists($person->identity, $taken)));
    }

    /**
     * An access changed somewhere: ask again for the people of every open session, after the commit. One job for each session,
     * whatever the number of accounts
     */
    public static function checkAll(): void
    {
        DB::afterCommit(static function (): void {
            foreach (self::openSessions() as $session) {
                CheckRoomPlaces::dispatch($session->cuid);
            }
        });
    }

    /**
     * Who may join this event changed: ask again for the people of its session, after the commit
     */
    public static function checkOf(Event $event): void
    {
        if (! $event->has_room) {
            return;
        }
        DB::afterCommit(static function () use ($event): void {
            $session = Features::exists(KnowiiFeature::Rooms) ? RoomSessions::openOf($event) : null;
            if ($session !== null) {
                CheckRoomPlaces::dispatch($session->cuid);
            }
        });
    }

    /**
     * A sign-in of these accounts ended: every place that they got before ends, with no question about the right. The person can
     * take a new one where they are signed in
     */
    public static function endSignInOf(User|string ...$accounts): void
    {
        $cuids = array_map(static fn (User|string $account): string => $account instanceof User ? $account->cuid : $account, $accounts);
        DB::afterCommit(static function () use ($cuids): void {
            $at = self::now();
            foreach (self::openSessions() as $session) {
                foreach ($cuids as $cuid) {
                    RoomNote::signedOut($session, $cuid, $at);
                }
                CheckRoomPlaces::dispatch($session->cuid);
            }
        });
    }

    /**
     * Whether a person of this list may run the room
     *
     * @param  list<MediaPerson>  $people
     */
    public static function holdSomebodyWhoRuns(array $people, Event $event): bool
    {
        return self::accounts(array_column($people, 'identity'))->contains(static fn (User $user): bool => Gate::forUser($user)->allows('runRoom', $event));
    }

    /**
     * @param  list<string>  $cuids
     * @return Collection<string, User>
     */
    public static function accounts(array $cuids): Collection
    {
        /** @var Collection<string, User> $accounts */
        $accounts = User::query()->with(['communities', 'accessGroups'])->whereIn('cuid', $cuids)->get()->keyBy('cuid');

        return $accounts;
    }

    /**
     * @return Collection<int, RoomSession>
     */
    private static function openSessions(): Collection
    {
        return Features::exists(KnowiiFeature::Rooms) ? RoomSession::query()->open()->get() : new Collection;
    }

    /**
     * @param  array<string, array{given: ?float, seen: float, out: ?float, tokens: list<int>}>  $entries
     * @return list<string>
     */
    private static function withoutRight(RoomSession $session, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        // Everything is loaded again: the check follows the database of now
        $event = Event::query()->whereKey($session->event_id)->first();
        $accounts = self::accounts(array_keys($entries));
        $tokens = PersonalAccessToken::query()->whereKey(array_unique(array_merge(...array_column($entries, 'tokens'))))->get()->keyBy('id');

        return array_keys(array_filter($entries, static function (array $entry, string $cuid) use ($event, $accounts, $tokens): bool {
            $user = $accounts->get($cuid);

            return $user === null || $event === null
                || ($entry['out'] !== null && ($entry['given'] === null || $entry['given'] <= $entry['out']))
                || array_any($entry['tokens'], static fn (int $id): bool => ! self::opens($tokens->get($id)))
                || ! Gate::forUser($user)->allows('joinRoom', $event);
        }, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Whether an API token still opens a room
     */
    private static function opens(?PersonalAccessToken $token): bool
    {
        $minutes = config('sanctum.expiration');

        return $token !== null
            && $token->can('rooms:join')
            && $token->expires_at?->isPast() !== true
            && (! is_numeric($minutes) || $token->created_at?->addMinutes((int) $minutes)->isPast() !== true);
    }

    private static function tokenId(User $user): ?int
    {
        /** @var HasAbilities|null $token */
        $token = $user->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getKey() : null;

        return is_int($id) ? $id : null;
    }

    /**
     * The size of the room. The last place is kept for the people who run it, while none of them is there: without one of them the
     * session ends after some minutes
     *
     * @param  list<MediaPerson>  $people
     *
     * @throws RoomRefusedException
     */
    private static function assertFree(User $user, Event $event, array $people): void
    {
        $others = array_values(array_filter($people, static fn (MediaPerson $person): bool => $person->identity !== $user->cuid));
        $most = RoomsSettings::maxPeople();
        $count = count($others);
        if ($count >= $most) {
            throw new RoomRefusedException("{$count} of {$most} people are in the room.");
        }
        if ($count === $most - 1 && ! Gate::forUser($user)->allows('runRoom', $event) && ! self::holdSomebodyWhoRuns($others, $event)) {
            throw new RoomRefusedException("{$count} of {$most} people are in the room. The last place is for a person who runs it.");
        }
    }

    /**
     * When the request came in: a sign-in that ended after it does not get the place that the request asks for
     */
    private static function askedAt(): float
    {
        $start = request()->server('REQUEST_TIME_FLOAT');

        return self::now() - (is_numeric($start) ? max(0.0, microtime(true) - (float) $start) : 0.0);
    }

    private static function now(): float
    {
        return now()->getPreciseTimestamp(6) / 1_000_000;
    }
}
