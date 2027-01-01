<?php

namespace App\Http\Resources;

use App\Support\Rooms\RoomPlace;
use Illuminate\Http\Request;

/**
 * A place in a live room (#1931, ADR 0092), for the person who asked for it only. The answer is never stored by a browser.
 *
 * WARNING: aligned with roomPlaceSchema (event-room.schema.ts)
 */
class RoomPlaceResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var RoomPlace $place */
        $place = $this->resource;

        return [
            // The address of the media server for a browser
            'url' => $place->url,
            'token' => $place->token,
            // The place opens the room until this moment. A connection goes on after it
            'expires_at' => $place->expiresAt,
            // Only on an instance with recordings (#1939): PUT /room/answer names it
            ...($place->id === '' ? [] : ['id' => $place->id]),
            // Only for a request about the small groups (#2048): which one the place opens, and null for the session
            ...($place->saysGroup ? ['group' => $place->group === null ? null : ['id' => $place->group->cuid, 'number' => $place->group->position]] : []),
        ];
    }
}
