<?php

namespace App\Http\Resources;

use App\Enums\KnowiiAccessReasonKind;
use App\Models\AccessGroupGrant;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * A member of an access group with the source of the membership (#1386, ADR 0047): `manual` (added by hand or by the API),
 * `by_rule` (an entitlement rule gives it), or both. Only the source: never the key that a rule uses.
 *
 * @mixin User
 */
class AccessGroupMembershipResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with accessGroupMemberSchema (access-group.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        $kinds = $user->accessGroupGrants->map(static fn (AccessGroupGrant $grant): KnowiiAccessReasonKind => $grant->kind);
        $sources = [
            ...($kinds->contains(static fn (KnowiiAccessReasonKind $kind): bool => $kind !== KnowiiAccessReasonKind::Rule) ? ['manual'] : []),
            ...($kinds->contains(KnowiiAccessReasonKind::Rule) ? ['by_rule'] : []),
        ];

        return [...$user->toResource(AuthorResource::class)->toArray($request), 'sources' => $sources];
    }
}
