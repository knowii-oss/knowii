<?php

namespace App\Contracts\Resources;

use App\Models\CommunityResource;
use App\Models\ModerationCase;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface DeletesCommunityResources
{
    /**
     * Delete a resource of a resources space with its comments, reactions and captured content (#324). Input: `ground` and
     * `note`, for the resource of another person only (#1394): the curator reads them in their statement.
     *
     * @param  array<mixed>  $input
     */
    public function delete(User $user, CommunityResource $resource, array $input = []): void;

    /**
     * The team removes the resource through its decision on the open case of that resource (#1394): the person must be able to decide
     * on the case, which holds the rule and the note.
     *
     * @throws AuthorizationException for another resource, a case that is not open, or a person who may not decide on it
     */
    public function removeByDecision(User $user, CommunityResource $resource, ModerationCase $case): void;
}
