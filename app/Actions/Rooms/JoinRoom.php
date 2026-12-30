<?php

namespace App\Actions\Rooms;

use App\Constants;
use App\Contracts\Rooms\JoinsRooms;
use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RoomPlace;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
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
        /** @var array{device?: string|null, again?: bool|int|string} $validated */
        $validated = Validator::make($input, [
            // Without it, nobody could say which device comes back
            'device' => ['nullable', 'required_if_accepted:again', ...self::DEVICE_RULES],
            'again' => ['boolean'],
        ])->validate();

        return RoomPlaces::give($user, $event, $validated['device'] ?? '', filter_var($validated['again'] ?? false, FILTER_VALIDATE_BOOLEAN));
    }

    final public function change(User $user, Event $event, array $input): void
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{camera?: bool|int|string, screen?: bool|int|string, instead_of?: string|null} $validated */
        $validated = Validator::make($input, [
            'camera' => ['required_without:screen', 'boolean'],
            // One at a time: a refusal of the second one would leave the first one changed
            'screen' => ['required_without:camera', 'prohibits:camera', 'boolean'],
            'instead_of' => ['nullable', 'string', 'max:255'],
        ])->validate();

        if (isset($validated['screen'])) {
            RoomSources::turnScreen($user, $event, filter_var($validated['screen'], FILTER_VALIDATE_BOOLEAN), $validated['instead_of'] ?? null);
        } else {
            RoomSources::turnCamera($user, $event, filter_var($validated['camera'] ?? false, FILTER_VALIDATE_BOOLEAN));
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
