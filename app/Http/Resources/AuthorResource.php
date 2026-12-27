<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Http\Request;

/**
 * The public summary of a member shown next to what they wrote.
 *
 * @mixin User
 */
class AuthorResource extends AbstractKnowiiJsonResource
{
    private ?bool $canOpen = null;

    /**
     * Whether the reader can open the member page of this author (AuthorLinks). Null leaves the field out
     */
    final public function withCanOpen(?bool $canOpen): static
    {
        $this->canOpen = $canOpen;

        return $this;
    }

    /**
     * WARNING: aligned with authorSchema (post.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'cuid' => $this->cuid,
            'name' => $this->name,
            'username' => $this->username,
            // The curator of a resource is a UserProfile: the avatar is on its account (ADR 0021), which the relation loads
            'avatar_url' => match (true) {
                $this->resource instanceof User => $this->resource->avatar_url,
                $this->resource instanceof UserProfile => $this->resource->user?->avatar_url,
                default => null,
            },
            // Next to an item of a community, for a member of it: whether the member page of the author opens (#1586). A token
            // needs the ability `communities:read`, as for the member list. The name is a link when it is true, and text in
            // every other case
            'can_open' => $this->when($this->canOpen !== null, $this->canOpen),
        ];
    }
}
