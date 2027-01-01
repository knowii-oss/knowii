<?php

namespace App\Actions\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\ModeratesRooms;
use App\Enums\KnowiiMediaSource;
use App\Models\Community;
use App\Models\Event;
use App\Models\RoomRound;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomHands;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSources;
use App\Support\Rooms\RoomTurnedOff;
use App\Support\Rooms\SessionRoom;
use App\Support\Rooms\SessionRooms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * What the people who run or moderate a live room do to another person (#1931, ADR 0092): EventPolicy::moderateRoom, and
 * removeFromRoom for a removal. A person who is not in the session gets the answer of an event that does not exist, whoever they
 * are. No log line names them.
 */
class ModerateRoom implements ModeratesRooms
{
    public const string ONLY_OFF_MESSAGE = 'Only false: nobody turns something of another person on';

    final public function turnOff(User $user, Event $event, string $personCuid, array $input): void
    {
        RoomRights::assertModerates($user, $event);
        // Only off: nobody turns the microphone of another person on
        /** @var array{microphone?: false, screen?: false, hand?: false} $validated */
        $validated = Validator::make($input, [
            'microphone' => ['required_without_all:screen,hand', Rule::in([false])],
            'screen' => ['required_without_all:microphone,hand', Rule::in([false])],
            'hand' => ['required_without_all:microphone,screen', Rule::in([false])],
        ], ['in' => self::ONLY_OFF_MESSAGE])->validate();

        $session = RoomSessions::openOf($event) ?? throw RoomRights::notFound($event);
        $person = self::personIn($session, $personCuid) ?? throw RoomRights::notFound($event);
        // Before the change: a person whose connection breaks off now reads it when they come back
        foreach (['microphone' => KnowiiMediaSource::Microphone, 'screen' => KnowiiMediaSource::Screen] as $what => $source) {
            if (isset($validated[$what])) {
                RoomTurnedOff::note($session, $person->identity, $source);
            }
        }
        if (isset($validated['microphone']) && $person->track(KnowiiMediaSource::Microphone)?->isMuted === false) {
            app(MediaServer::class)->mute($person->room, $person->identity, KnowiiMediaSource::Microphone);
        }
        // The right goes too: the place is free for somebody else, and the person asks our server again
        if (isset($validated['screen']) && $person->maySend(KnowiiMediaSource::Screen)) {
            RoomSources::endScreen($session, $person->identity, array_find(SessionRooms::of($session), static fn (SessionRoom $room): bool => $room->name() === $person->room)?->group);
        }
        if (isset($validated['hand'])) {
            RoomHands::lower($session, $person->identity);
        }
        // Who asked to speak is in no log line (ADR 0093)
        $logged = array_values(array_diff(array_keys($validated), ['hand']));
        if ($logged !== []) {
            Log::info('Something of a person in a live room was turned off', ['event' => $event->cuid, 'what' => $logged]);
        }
    }

    final public function lowerHands(User $user, Event $event, array $input): void
    {
        RoomRights::assertModerates($user, $event);
        /** @var array{until?: string|null} $validated */
        $validated = Validator::make($input, ['until' => ['nullable', 'string', 'date']])->validate();
        $session = RoomSessions::openOf($event) ?? throw RoomRights::notFound($event);
        RoomHands::lowerAll($session, isset($validated['until']) ? CarbonImmutable::parse($validated['until'])->getTimestampMs() : null);
    }

    final public function remove(User $user, Event $event, string $personCuid): void
    {
        RoomRights::assertModerates($user, $event);
        $session = RoomSessions::openOf($event) ?? throw RoomRights::notFound($event);
        $person = User::query()->where('cuid', $personCuid)->first();
        // The ones who are there, and the ones who got a place and do not use it yet
        $isKnown = (RoomNote::read($session)[$personCuid]['given'] ?? null) !== null || self::personIn($session, $personCuid) !== null;
        if ($person === null || ! $isKnown) {
            throw RoomRights::notFound($event);
        }
        Gate::forUser($user)->authorize('removeFromRoom', [$event, $person]);

        DB::transaction(static function () use ($session, $event, $person): void {
            // The community first, as its deletion does: the new row takes this lock too
            Community::query()->whereKey($event->community_id)->lock('for key share')->first(['id']);
            // The end of the session deletes the removals: it comes before this row, or after it
            if (! RoomSession::query()->open()->whereKey($session->id)->lockForUpdate()->exists()) {
                throw RoomRights::notFound($event);
            }
            RoomSessionRemoval::query()->createOrFirst(['room_session_id' => $session->id, 'user_id' => $person->id], ['community_id' => $event->community_id]);
            DB::table('room_group_people')->where('user_id', $person->id)->whereIn('room_round_id', RoomRound::query()->where('room_session_id', $session->id)->select('id'))->delete();
            RoomPlaces::checkOf($event, $person);
        });
        // Nothing of them is recorded from now on, whatever they said before (#1941). After the commit: the lock of an answer can be a row
        Recordings::drop($session, $person->cuid);
        Log::info('A person was removed from a room session', ['event' => $event->cuid, 'session' => $session->cuid]);
    }

    private static function personIn(RoomSession $session, string $cuid): ?MediaPerson
    {
        return array_find(SessionRooms::once(SessionRooms::connections(SessionRooms::of($session))), static fn (MediaPerson $person): bool => $person->identity === $cuid);
    }
}
