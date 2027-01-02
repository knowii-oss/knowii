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
use Illuminate\Support\Facades\Cache;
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
 *
 * A session can have small groups, each with a room of its own (ADR 0106). The place in a group comes from here too, and a person who goes out
 * goes out of every room of the session.
 *
 * @phpstan-import-type Entry from RoomNote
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

    /** A person who changes the room is in two of them for a moment. After this time they are out of the older one */
    public const int TWO_ROOMS_SECONDS = 10;

    public const string TRY_AGAIN_MESSAGE = 'Your sign-in changed meanwhile. Try again.';

    public const string ROOM_CHANGED_MESSAGE = 'The room changed meanwhile. Try again.';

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
     * @param  string|false|null  $group  The cuid of a small group. Null: the session itself. False: the request names neither
     *
     * @throws ModelNotFoundException<Event> The person may not join, or not any more
     * @throws RoomRefusedException The room is not open, or it is full
     * @throws RoomChangedException The sign-in or the room changed meanwhile
     * @throws RoomElsewhereException The person went on with another device
     * @throws MediaServerException|LockTimeoutException
     */
    public static function give(User $user, Event $event, string $device = '', bool $isAgain = false, ?bool $isRecorded = null, string|false|null $group = false): RoomPlace
    {
        $askedAt = self::askedAt();
        $token = self::tokenId($user);
        RoomRights::assertJoins($user, $event);
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(self::NOT_OPEN_MESSAGE);
        $isMove = $group !== false && self::isMove($session, $user, $device);
        $room = SessionRooms::withRoom(new SessionRoom($session, RoomRounds::groupFor($user, $event, $session, $group, $isAgain)));
        $session = $room->session;
        $last = array_key_last(RoomNote::read($session)[$user->cuid]['rooms'] ?? []);
        $people = SessionRooms::people($session);
        $there = MediaPerson::counted($people);
        $here = array_find($people, static fn (MediaPerson $person): bool => $person->identity === $user->cuid && ! $person->isHidden);
        // A place that was given and not used yet counts as a person. Somebody who is in the session and changes the room has their place
        $assertFree = static fn (string ...$holders) => $isMove && $here !== null ? null : RoomSize::assertFree($user, $event, array_values(array_diff(array_unique([...$there, ...$holders]), [$user->cuid])));

        if (! RoomNote::give($session, $user->cuid, $askedAt, $token, $assertFree, $room->name(), $device, $isAgain)) {
            throw new RoomChangedException(self::TRY_AGAIN_MESSAGE);
        }
        $id = Recordings::exist() ? self::beginAnswer($session, $user->cuid, $here?->place, $isAgain, $isRecorded, $askedAt, $isMove) : '';
        // A hand asks the people of one room
        $hand = RoomHands::bring($session, $user->cuid, in_array($last, [null, $room->name()], true) && ($isAgain || $here !== null), $here?->hand);
        $signed = app(MediaServer::class)->signPlace(new MediaPlace($room->name(), $user->cuid, self::SOURCES, $id, $hand));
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
        // The room of the session can be made again while somebody goes to a group: that changes nothing for them
        if ($open?->id !== $session->id || ($room->group === null && $open->room_name !== $session->room_name)) {
            if ($open === null) {
                RoomNote::forget($session);
            }
            throw $open === null ? new RoomRefusedException(self::NOT_OPEN_MESSAGE) : new RoomChangedException(self::ROOM_CHANGED_MESSAGE);
        }
        $isOver = $room->group !== null && ! RoomRounds::goesTo($user, $event, RoomRounds::groupWith($session, 'room_name', $room->name()));
        throw_if($isOver, new RoomChangedException(self::ROOM_CHANGED_MESSAGE));

        return new RoomPlace(RoomsSettings::publicUrl(), $signed, $expiresAt, $id, $room->group, $group !== false || $room->group !== null);
    }

    /**
     * Whether this person has a place in the session with this device: they go to a small group or come back, and everything that they said stays
     */
    public static function isMove(RoomSession $session, User $user, string $device): bool
    {
        $entry = RoomNote::read($session)[$user->cuid] ?? null;

        return $device !== '' && $entry !== null && $entry['given'] !== null && $entry['device'] === $device;
    }

    /**
     * The new place has an answer of its own, and the one of the place before is over (#1939). RoomAnswers says when a yes stays
     *
     * @param  string|null  $there  The place that the person is in the room with. Null: they are not there
     * @param  bool  $isMove  They change the room: what they said before counts for the new place too
     * @return string The name of the new place
     *
     * @throws LockTimeoutException
     */
    private static function beginAnswer(RoomSession $session, string $cuid, ?string $there, bool $isAgain, ?bool $isRecorded, float $askedAt, bool $isMove): string
    {
        [$id, $before, $isRecorded] = RoomAnswers::begin($session, $cuid, $isRecorded, $isAgain, $there, $isMove);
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
            $entry = RoomNote::read($session)[$user->cuid] ?? null;
            $rooms = SessionRooms::of($session);
            Recordings::placeEnded($session, RoomAnswers::of($session, $user->cuid));
            self::takeOut($rooms, $user->cuid, $entry);
            RoomNote::taken($session, [$user->cuid => $entry['given'] ?? null]);
            foreach ($rooms as $room) {
                RoomSources::left($room, $user->cuid);
            }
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
        $entry = RoomNote::read($session)[$user->cuid] ?? null;
        $name = array_key_last($entry['rooms'] ?? []) ?? $session->room_name;
        $rooms = SessionRooms::of($session);
        // The last question before the removal, which would close a connection
        $there = array_column(array_filter(SessionRooms::connections($rooms), static fn (MediaPerson $person): bool => $person->identity === $user->cuid), 'room');
        if (in_array($name, $there, true)) {
            return;
        }
        if ($there === []) {
            // They are nowhere: a place for another room, from before, opens nothing any more either
            self::takeOut($rooms, $user->cuid, $entry);
            RoomNote::taken($session, [$user->cuid => $given]);

            return;
        }
        // They did not go to the small group, or not back: the place where they are stays
        app(MediaServer::class)->removePerson($name, $user->cuid);
        RoomNote::roomEnded($session, $name, $user->cuid);
    }

    /**
     * Out of each room of the session that this person is in, or that a place of theirs can still open
     *
     * @param  list<SessionRoom>  $rooms
     * @param  Entry|null  $entry  What the note says about them. Null, or without a room: every room
     */
    private static function takeOut(array $rooms, string $cuid, ?array $entry): void
    {
        $failure = null;
        $canBeThere = static fn (SessionRoom $room): bool => ($entry['rooms'] ?? []) === [] || array_key_exists($room->name(), $entry['rooms']);
        foreach (array_filter($rooms, $canBeThere) as $room) {
            try {
                app(MediaServer::class)->removePerson($room->name(), $cuid);
            } catch (MediaServerUnavailableException $exception) {
                // No answer about one room keeps nobody in another one
                $failure = $exception;
            } catch (MediaServerRejectedException $exception) {
                throw_if($room->group === null, $exception);
                SessionRooms::renew($room, true);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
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
        $rooms = SessionRooms::of($session);
        try {
            $people = SessionRooms::connections($rooms);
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
                    self::takeOut($rooms, $cuid, $entries[$cuid]);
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
            self::keepOut($session, $rooms, $taken);
        }

        $stay = array_values(array_filter($people, static fn (MediaPerson $person): bool => ! array_key_exists($person->identity, $taken)));
        $stay = self::withoutOlder($session, self::withoutVisits($session, $rooms, $entries, $stay));
        foreach ($rooms as $room) {
            RoomSources::trim($session, array_values(array_filter($stay, static fn (MediaPerson $person): bool => $person->room === $room->name())), $room->group);
        }
        $stay = SessionRooms::once($stay);
        RoomHands::trim($session, $stay);

        return $stay;
    }

    /**
     * Who went to a group of others and does not moderate the session any more goes out of that one
     *
     * @param  list<SessionRoom>  $rooms
     * @param  array<string, Entry>  $entries
     * @param  list<MediaPerson>  $connections
     * @return list<MediaPerson> The connections that stay
     */
    private static function withoutVisits(RoomSession $session, array $rooms, array $entries, array $connections): array
    {
        $event = count($rooms) === 1 ? null : Event::query()->whereKey($session->event_id)->first();
        if ($event === null) {
            return $connections;
        }
        foreach (array_slice($rooms, 1) as $room) {
            $visitors = array_filter($entries, static fn (array $entry, string $cuid): bool => array_key_exists($room->name(), $entry['rooms']) && $room->group?->people->contains('cuid', $cuid) === false, ARRAY_FILTER_USE_BOTH);
            foreach ($visitors === [] ? [] : self::accounts(array_keys($visitors)) as $cuid => $user) {
                if (! RoomRounds::goesTo($user, $event, $room->group)) {
                    app(MediaServer::class)->removePerson($room->name(), $cuid);
                    RoomNote::roomEnded($session, $room->name(), $cuid);
                    $connections = array_values(array_filter($connections, static fn (MediaPerson $one): bool => $one->room !== $room->name() || $one->identity !== $cuid));
                }
            }
        }

        return $connections;
    }

    /**
     * Who is in two rooms goes out of the older one: after some seconds, because a page opens the new connection first. At once from another device
     *
     * @param  list<MediaPerson>  $connections
     * @return list<MediaPerson> The connections that stay
     */
    private static function withoutOlder(RoomSession $session, array $connections): array
    {
        $newest = array_column(SessionRooms::once($connections), null, 'identity');
        $note = count($newest) === count($connections) ? [] : RoomNote::read($session);
        $stay = [];
        $isLater = false;
        foreach ($connections as $one) {
            $now = $newest[$one->identity];
            $devices = $note[$one->identity]['rooms'] ?? [];
            $since = $one->room === $now->room ? 0 : Cache::remember("rooms:two:{$one->room}:{$one->identity}", self::TWO_ROOMS_SECONDS * 2, static fn (): int => now()->getTimestamp());
            $isComing = $since > now()->getTimestamp() - self::TWO_ROOMS_SECONDS && ($devices[$one->room] ?? null) === ($devices[$now->room] ?? null);
            if ($one->room === $now->room || $isComing) {
                $stay[] = $one;
                $isLater = $isLater || $isComing;

                continue;
            }
            app(MediaServer::class)->removePerson($one->room, $one->identity);
            RoomNote::roomEnded($session, $one->room, $one->identity);
        }
        if ($isLater) {
            CheckRoomPlaces::dispatch($session->cuid, false, 'rooms')->delay(self::TWO_ROOMS_SECONDS + 1);
        }

        return $stay;
    }

    /**
     * A place that was taken back opens no room. The media server refuses it from the end of the removal on, and a connection that was on its
     * way at that moment goes as soon as it is there. Without an answer, the second look of the job finds it
     *
     * @param  list<SessionRoom>  $rooms
     * @param  array<string, ?float>  $taken  By the name of each person who was taken out
     */
    private static function keepOut(RoomSession $session, array $rooms, array $taken): void
    {
        try {
            foreach (self::LOOKS_AFTER_REMOVAL_MS as $wait) {
                Sleep::for($wait)->milliseconds();
                $back = array_values(array_filter(
                    SessionRooms::connections($rooms), static fn (MediaPerson $person): bool => array_key_exists($person->identity, $taken),
                ));
                // The right of now: somebody can have a new one meanwhile
                $entries = $back === [] ? [] : array_intersect_key(RoomNote::seen($session, $back), $taken);
                foreach (self::withoutRight($session, $entries) as $cuid) {
                    self::takeOut($rooms, $cuid, $entries[$cuid]);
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
     * @param  array<string, Entry>  $entries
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
     * Whether a place of this moment can still open the room
     */
    public static function canOpen(float $given): bool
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
