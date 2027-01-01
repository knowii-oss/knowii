<?php

namespace App\Actions\Rooms;

use App\Constants;
use App\Contracts\Rooms\JoinsRooms;
use App\Exceptions\RecordingNoticeException;
use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomHands;
use App\Support\Rooms\RoomPlace;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSources;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/**
 * A member goes in the live room of an event, and out of it (#1931, ADR 0093): EventPolicy::joinRoom, which RoomPlaces asks before
 * and after the signature. No log line says who came or went.
 */
class JoinRoom implements JoinsRooms
{
    private const array DEVICE_RULES = ['string', 'max:'.Constants::ROOM_DEVICE_MAX_LENGTH];

    final public function join(User $user, Event $event, array $input): RoomPlace
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{device?: string|null, again?: bool|int|string, group?: string|null, recorded?: bool|int|string|null, notice_version?: string|null} $validated */
        $validated = Validator::make($input, [
            // Without it, nobody could say which device comes back
            'device' => ['nullable', 'required_if_accepted:again', 'required_with:group', ...self::DEVICE_RULES],
            'again' => ['boolean'],
            // A small group (#2048), or null for the session
            'group' => ['nullable', 'string', 'max:64'],
            // The answer about the recording (#1939). Without a recorder, nothing reads it
            ...Recordings::exist() ? [
                'recorded' => ['nullable', 'boolean'],
                'notice_version' => ['nullable', 'required_if_accepted:recorded', 'string', 'max:16'],
            ] : [],
        ])->validate();
        $isAgain = filter_var($validated['again'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $device = $validated['device'] ?? '';
        $group = array_key_exists('group', $validated) ? $validated['group'] : false;
        $session = $group === false ? null : RoomSessions::openOf($event);
        $isMove = $session !== null && RoomPlaces::isMove($session, $user, $device);

        return RoomPlaces::give($user, $event, $device, $isAgain, self::answerIn($validated, $event, $isAgain || $isMove), $group);
    }

    /**
     * What the person says about the recording. A page that comes back by itself, or that goes to another room of the session, is never refused
     * for it: without a yes to the notice of today, the person is asked in the room
     *
     * @param  array{recorded?: bool|int|string|null, notice_version?: string|null}  $input
     *
     * @throws RecordingNoticeException They have to read the notice first
     */
    private static function answerIn(array $input, Event $event, bool $isAgain): ?bool
    {
        $answer = isset($input['recorded']) ? filter_var($input['recorded'], FILTER_VALIDATE_BOOLEAN) : null;
        if ($answer === true && ($input['notice_version'] ?? '') !== RecordingNotice::version()) {
            $answer = null;
        } elseif ($answer !== null || $isAgain || ! Recordings::asksAtTheDoor($event, RoomSessions::openOf($event))) {
            return $answer;
        }
        throw_if(! $isAgain, RecordingNoticeException::make());

        return $answer;
    }

    final public function change(User $user, Event $event, array $input): void
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{camera?: bool|int|string, screen?: bool|int|string, hand?: bool|int|string, instead_of?: string|null} $validated */
        $validated = Validator::make($input, [
            'camera' => ['required_without_all:screen,hand', 'boolean'],
            // One at a time: a refusal of the second one would leave the first one changed
            'screen' => ['required_without_all:camera,hand', 'prohibits:camera', 'boolean'],
            'hand' => ['required_without_all:camera,screen', 'prohibits:camera,screen', 'boolean'],
            'instead_of' => ['nullable', 'string', 'max:255'],
        ])->validate();

        if (isset($validated['hand'])) {
            self::changeHand($user, $event, filter_var($validated['hand'], FILTER_VALIDATE_BOOLEAN));
        } elseif (isset($validated['screen'])) {
            RoomSources::turnScreen($user, $event, filter_var($validated['screen'], FILTER_VALIDATE_BOOLEAN), $validated['instead_of'] ?? null);
        } else {
            RoomSources::turnCamera($user, $event, filter_var($validated['camera'] ?? false, FILTER_VALIDATE_BOOLEAN));
        }
    }

    private static function changeHand(User $user, Event $event, bool $isUp): void
    {
        if ($isUp) {
            RoomHands::raise($user, $event);

            return;
        }
        $session = RoomSessions::openOf($event);
        if ($session !== null) {
            RoomHands::lower($session, $user->cuid);
        }
    }

    final public function leave(User $user, Event $event, array $input): void
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{device?: string|null} $validated */
        $validated = Validator::make($input, ['device' => ['nullable', ...self::DEVICE_RULES]])->validate();

        RoomPlaces::leave($user, $event, $validated['device'] ?? null);
    }

    final public function giveBack(User $user, Event $event, array $input): void
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{expires_at: string} $validated */
        $validated = Validator::make($input, ['expires_at' => ['required', 'string', 'date']])->validate();

        RoomPlaces::giveBack($user, $event, CarbonImmutable::parse($validated['expires_at']));
    }
}
