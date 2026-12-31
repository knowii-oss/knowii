<?php

namespace App\Http\Resources;

use App\Models\OwnershipOffer;
use App\Models\User;
use App\Support\OwnedCommunities;
use App\Support\OwnershipOffers;
use Illuminate\Http\Request;
use LogicException;

/**
 * The open question of the owner of a community to a member (#1910, ADR 0035). For these two people only.
 *
 * WARNING: aligned with ownershipOfferSchema (community.schema.ts)
 *
 * @mixin OwnershipOffer
 */
class OwnershipOfferResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var OwnershipOffer $offer */
        $offer = $this->resource;
        $reader = $request->user();
        $asked = $reader instanceof User && $reader->id === $offer->user_id ? $reader : null;

        return [
            'cuid' => $offer->cuid,
            'owner' => $offer->owner->toResource(AuthorResource::class),
            // OwnershipOffers::for() gives no question without its member
            'member' => ($offer->member ?? throw new LogicException('An open question has its member'))->toResource(AuthorResource::class),
            // The owner agrees to become a member when the team has no free place at the yes. Else they become an admin
            'accept_member_role' => $offer->accept_member_role,
            'created_at' => $offer->created_at,
            'ends_at' => $offer->ends_at,
            // Facts about the account of the person who is asked: for this person only. Why they cannot say yes now, or null, and the most
            // communities that they can own, or null without a limit
            'refusal' => $this->when($asked !== null, static fn (): ?string => $asked === null ? null : OwnershipOffers::refusalNow($offer, $asked)),
            'owned_max' => $this->when($asked !== null, static fn (): ?int => $asked === null ? null : OwnedCommunities::maxOf($asked)),
        ];
    }
}
