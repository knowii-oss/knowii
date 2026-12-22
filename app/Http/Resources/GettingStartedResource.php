<?php

namespace App\Http\Resources;

use App\Models\Community;
use App\Support\GettingStartedCard;
use Illuminate\Http\Request;

/**
 * The "Getting started" card of a member (#1398, ADR 0083), for the member only: never in an answer to a manager or to
 * another member. `steps`, `done_count`, `total` and `all_done` tell the data of now; `state` alone tells that the card is
 * finished. A card of the list of the account after the first one has no steps. `community` is there when the card shows
 * outside its community.
 *
 * @property-read GettingStartedCard $resource
 */
class GettingStartedResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        $card = $this->resource;
        $withSteps = $card->steps !== null;

        return [
            'state' => $card->state,
            'community' => $this->when($card->community !== null, static fn (): array => self::community($card->community)),
            'steps' => $this->when($withSteps, $card->steps),
            'done_count' => $this->when($withSteps, $card->doneCount()),
            'total' => $this->when($withSteps, $card->total()),
            'all_done' => $this->when($withSteps, $card->allDone()),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private static function community(?Community $community): array
    {
        return ['cuid' => $community?->cuid, 'name' => $community?->name, 'slug' => $community?->slug];
    }
}
