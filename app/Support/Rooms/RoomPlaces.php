<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\MediaServerUnavailableException;
use App\Exceptions\PersonWithoutAnswerException;
use App\Exceptions\RoomChangedException;
use App\Exceptions\RoomElsewhereException;
use App\Exceptions\RoomRefusedException;
use App\Jobs\CheckRoomPlaces;
use App\Jobs\EndLiveConnections;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Features;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Sleep;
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

    /**
     * After so many calls without an answer, one run asks no more: each of them waits some seconds
     */
    private const int NO_ANSWERS = 3;

    /**
     * After a removal, the room is read again after each of these waits, in milliseconds
     */
    private const array LOOKS_AFTER_REMOVAL_MS = [0, 50, 150];

    public const string TRY_AGAIN_MESSAGE = 'Your sign-in changed meanwhile. Try again.';

    /**
     * What everybody can send. Each of them starts with nothing on. The camera and the shared screen are not here: RoomSources gives
     * them
     */
    public const array SOURCES = [KnowiiMediaSource::Microphone];

    /**
     * Give a place in the open session of the event
     *
     * @param  string  $device  A word of the device that asks, to know it again. "" when it gives none
     * @param  bool  $isAgain  The device comes back by itself after a lost connection: it never pushes out another device of the person
     * @param  bool|null  $isRecorded  What the person said about the recording (#1939). Null: nothing
     *
     * @throws ModelNotFoundException<Event> The person may not join, or not any more
     * @throws RoomRefusedException The room is not open, or it is full
     * @throws RoomChangedException The sign-in or the room changed meanwhile
     * @throws RoomElsewhereException The person went on with another device
     * @throws MediaServerException|LockTimeoutException
     */
    public static function give(User $user, Event $event, string $device = '', bool $isAgain = false, ?bool $isRecorded = null): RoomPlace
    {
        $askedAt = self::askedAt();
        $token = self::tokenId($user);
        RoomRights::assertJoins($user, $event);
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(self::NOT_OPEN_MESSAGE);
        $session = RoomSessions::withRoom($session);
        $people = app(MediaServer::class)->people($session->room_name);
        $there = MediaPerson::counted($people);
        // A place that was given and not used yet counts as a person
        $assertFree = static fn (string ...$holders) => RoomSize::assertFree($user, $event, array_values(array_diff(array_unique([...$there, ...$holders]), [$user->cuid])));

        if (! RoomNote::give($session, $user->cuid, $askedAt, $token, $assertFree, $device, $isAgain)) {
            throw new RoomChangedException(self::TRY_AGAIN_MESSAGE);
        }
        $here = array_find($people, static fn (MediaPerson $person): bool => $person->identity === $user->cuid && ! $person->isHidden);
        $id = Recordings::exist() ? self::beginAnswer($session, $user->cuid, $here?->place, $isAgain, $isRecorded, $askedAt) : '';
        $hand = RoomHands::bring($session, $user->cuid, $isAgain || $here !== null, $here?->hand);
        $signed = app(MediaServer::class)->signPlace(new MediaPlace($session->room_name, $user->cuid, self::SOURCES, $id, $hand));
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

        return new RoomPlace(RoomsSettings::publicUrl(), $signed, $expiresAt, $id);
    }

    /**
     * The new place has an answer of its own, and the one of the place before is over (#1939). RoomAnswers says when a yes stays
     *
     * @param  string|null  $there  The place that the person is in the room with. Null: they are not there
     * @return string The name of the new place
     *
     * @throws LockTimeoutException
     */
    private static function beginAnswer(RoomSession $session, string $cuid, ?string $there, bool $isAgain, ?bool $isRecorded, float $askedAt): string
    {
        [$id, $before] = RoomAnswers::begin($session, $cuid, $isRecorded, $isAgain, $there);
        if ($there !== null) {
            Recordings::placeEnded($session, $before);
        }
        // The first device can be in the room for some moments more. With a yes for both, nothing changes for the person
        if ($isRecorded !== true && $before?->isYes === true) {
            Recordings::confirmNo($session, CarbonImmutable::createFromTimestampMsUTC((int) floor($askedAt * 1000)));
        }

        return $id;
    }

    /**
     * A person goes out of the room by themselves: the media server closes their connection, and the place opens nothing any more.
     * They can take a new one, and it is free for others at once
     *
     * @param  string|null  $device  The word of the device that leaves: nothing changes when the person went on with another one. Null: on
     *                               every device
     *
     * @throws ModelNotFoundException<Event>
     * @throws MediaServerException|LockTimeoutException
     */
    public static function leave(User $user, Event $event, ?string $device = null): void
    {
        RoomRights::assertJoins($user, $event);
        $session = RoomSessions::openOf($event);
        if ($session !== null && ($device === null || ! RoomNote::wentElsewhere($session, $user->cuid, $device))) {
            $given = RoomNote::read($session)[$user->cuid]['given'] ?? null;
            Recordings::placeEnded($session, RoomAnswers::of($session, $user->cuid));
            app(MediaServer::class)->removePerson($session->room_name, $user->cuid);
            RoomNote::taken($session, [$user->cuid => $given]);
            RoomSources::left($session, $user->cuid);
            RoomHands::left($session, $user->cuid);
        }
    }

    /**
     * A person got a place and does not go in with it: it opens nothing any more, and it is free for others at once. Somebody who is in
     * the room stays there, on this device or another one. A newer place of the same person, for another device, stays as it is
     *
     * @param  CarbonImmutable  $expiresAt  Which place: the end that give() said
     *
     * @throws ModelNotFoundException<Event>
     * @throws MediaServerException|LockTimeoutException
     */
    public static function giveBack(User $user, Event $event, CarbonImmutable $expiresAt): void
    {
        RoomRights::assertJoins($user, $event);
        $session = RoomSessions::openOf($event);
        $given = $session === null ? null : RoomNote::read($session)[$user->cuid]['given'] ?? null;
        if ($session === null || $given === null) {
            return;
        }
        // Asked for after the signature of the one that comes back
        if ($given > self::secondsOf($expiresAt) - MediaPlace::SECONDS) {
            return;
        }
        // The person did not go on with this device: the one of before can still come back by itself
        RoomNote::unused($session, $user->cuid, $given);
        if (! self::canOpen($given)) {
            return;
        }
        // The last question before the removal, which would close a connection
        if (in_array($user->cuid, array_column(app(MediaServer::class)->people($session->room_name), 'identity'), true)) {
            return;
        }
        app(MediaServer::class)->removePerson($session->room_name, $user->cuid);
        RoomNote::taken($session, [$user->cuid => $given]);
    }

    /**
     * Take out everybody who may not be in this session any more: the people who are there, and the ones who got a place in the
     * last minutes.
     *
     * The media server can give no answer about one person and answer about the others: they get their check all the same. A person who
     * is there is asked for again until there is an answer. One who is not there is gone when their place opens nothing any more
     *
     * @return list<MediaPerson> The people who stay
     *
     * @throws PersonWithoutAnswerException No answer about somebody: the others are checked, and the note keeps this one
     * @throws MediaServerException|LockTimeoutException No answer at all: the note stays, so nobody is forgotten
     */
    public static function check(RoomSession $session, bool $looksAgain = true): array
    {
        try {
            $people = app(MediaServer::class)->people($session->room_name);
        } catch (MediaServerException $exception) {
            RoomNote::keep($session);
            throw $exception;
        }
        // The recorder of a recording that is not over is no person: only its row says that it may be there (#1939)
        $recorder = Recordings::namesOf([$session->id]);
        $people = array_values(array_filter($people, static fn (MediaPerson $person): bool => ! $person->isHidden || ! in_array($person->identity, $recorder, true)));

        $there = array_flip(array_column($people, 'identity'));
        $entries = RoomNote::seen($session, $people);
        // Only the places that can be in use: somebody who is not there and holds none is nobody to take out
        $entries = array_filter($entries, static fn (array $entry, string $cuid): bool => isset($there[$cuid]) || $entry['given'] !== null, ARRAY_FILTER_USE_BOTH);
        $lost = self::withoutRight($session, $entries);
        // The people who are there first, and of them the ones who came first: a wait for the others never keeps one of them in the room
        $cameAt = static fn (string $cuid): int => isset($there[$cuid]) ? $people[$there[$cuid]]->joinedAt->getTimestamp() : PHP_INT_MAX;
        usort($lost, static fn (string $a, string $b): int => $cameAt($a) <=> $cameAt($b));
        $taken = [];
        $noAnswers = 0;
        $isOpen = false;
        try {
            foreach ($lost as $cuid) {
                if ($noAnswers === self::NO_ANSWERS) {
                    $isOpen = true;
                    break;
                }
                try {
                    app(MediaServer::class)->removePerson($session->room_name, $cuid);
                } catch (MediaServerUnavailableException) {
                    $noAnswers++;
                    if (isset($there[$cuid]) || self::canOpen((float) $entries[$cuid]['given'])) {
                        $isOpen = true;

                        continue;
                    }
                }
                $taken[$cuid] = $entries[$cuid]['given'];
            }
        } catch (MediaServerRejectedException) {
            // The same call gets the same answer the next time: a room under another name, for which nobody holds a place
            RoomSessions::renew($session, true);

            return [];
        } finally {
            RoomNote::taken($session, $taken);
            RoomHands::left($session, ...array_keys($taken));
        }

        if ($isOpen) {
            throw new PersonWithoutAnswerException;
        }

        // Somebody who came in at the same moment as the removal is seen by one more look, also a person who was not there before
        if ($looksAgain && $taken !== []) {
            CheckRoomPlaces::dispatch($session->cuid, true)->delay(1);
        }
        if ($taken !== []) {
            self::keepOut($session, $taken);
        }

        $stay = array_values(array_filter($people, static fn (MediaPerson $person): bool => ! array_key_exists($person->identity, $taken)));
        RoomSources::trim($session, $stay);
        RoomHands::trim($session, $stay);

        return $stay;
    }

    /**
     * A place that was taken back opens no room. The media server refuses it from the end of the removal on, and a connection that was on its
     * way at that moment goes as soon as it is there. Without an answer, the second look of the job finds it
     *
     * @param  array<string, ?float>  $taken  By the name of each person who was taken out
     */
    private static function keepOut(RoomSession $session, array $taken): void
    {
        try {
            foreach (self::LOOKS_AFTER_REMOVAL_MS as $wait) {
                Sleep::for($wait)->milliseconds();
                $back = array_values(array_filter(
                    app(MediaServer::class)->people($session->room_name), static fn (MediaPerson $person): bool => array_key_exists($person->identity, $taken),
                ));
                // The right of now: somebody can have a new one meanwhile
                $entries = $back === [] ? [] : array_intersect_key(RoomNote::seen($session, $back), $taken);
                foreach (self::withoutRight($session, $entries) as $cuid) {
                    app(MediaServer::class)->removePerson($session->room_name, $cuid);
                }
            }
        } catch (MediaServerException|LockTimeoutException) {
            return;
        }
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
     * Who may join this event changed: ask again for the people of its session, after the commit. The live connections of the ones who
     * may not join end too, whatever the media server answers: a channel asks its rule only when it starts (ADR 0075), and the one of the
     * chat is for the people who may join (#1935). Their pages connect again with the rights of now
     *
     * @param  User|null  $person  Whose right changed. Null: anybody of the people who were in the session in the last minutes
     */
    public static function checkOf(Event $event, ?User $person = null): void
    {
        if (! $event->has_room) {
            return;
        }
        DB::afterCommit(static function () use ($event, $person): void {
            $session = Features::exists(KnowiiFeature::Rooms) ? RoomSessions::openOf($event) : null;
            if ($session !== null) {
                self::endConnections($session, $person === null ? array_map(strval(...), array_keys(RoomNote::read($session))) : [$person->cuid]);
                CheckRoomPlaces::dispatch($session->cuid);
            }
        });
    }

    /**
     * End the live connections of the ones among these people who may not join, with the rights that are stored now. The job itself, and not
     * LiveConnections::endFor, which asks for the places of every open session
     *
     * @param  list<string>  $cuids
     */
    private static function endConnections(RoomSession $session, array $cuids): void
    {
        $event = Event::query()->whereKey($session->event_id)->first();
        $lost = self::accounts($cuids)->reject(static fn (User $user): bool => Gate::forUser($user)->allows('joinRoom', $event));
        if ($lost->isNotEmpty()) {
            EndLiveConnections::dispatch(array_values($lost->map(static fn (User $user): string => $user->cuid)->all()));
        }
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
     * Whether an account of this list may run the room
     *
     * @param  list<string>  $cuids
     */
    public static function holdSomebodyWhoRuns(array $cuids, Event $event): bool
    {
        return self::accounts($cuids)->contains(static fn (User $user): bool => Gate::forUser($user)->allows('runRoom', $event));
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
     * @param  array<string, array{given: ?float, seen: float, out: ?float, tokens: list<int>, device: ?string}>  $entries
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
     * Whether a place that was given at this moment can still open the room
     */
    private static function canOpen(float $given): bool
    {
        return $given > self::now() - MediaPlace::OPENS_SECONDS;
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
     * When the request came in: a sign-in that ended after it does not get the place that the request asks for
     */
    private static function askedAt(): float
    {
        $start = request()->server('REQUEST_TIME_FLOAT');

        return self::now() - (is_numeric($start) ? max(0.0, microtime(true) - (float) $start) : 0.0);
    }

    private static function now(): float
    {
        return self::secondsOf(now());
    }

    private static function secondsOf(CarbonInterface $moment): float
    {
        return $moment->getPreciseTimestamp(6) / 1_000_000;
    }
}
