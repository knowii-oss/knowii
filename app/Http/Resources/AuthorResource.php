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
            // The curator of a resource is a UserProfile, which has no avatar of its own (ADR 0021)
            'avatar_url' => $this->resource instanceof User ? $this->resource->avatar_url : null,
            // Next to an item of a community, for a member of it: whether the member page of the author opens (#1586). The name
            // is a link when it is true, and text in every other case
            'can_open' => $this->when($this->canOpen !== null, $this->canOpen),
        ];
    }
}
