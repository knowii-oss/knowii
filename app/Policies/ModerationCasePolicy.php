<?php

namespace App\Policies;

use App\Enums\KnowiiModeratorPermission;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\CommunityRoles;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who reads the queue of a community and its moderation cases (#1394, ADR 0081, slice R2a of the reports design). The
 * people who report are ReportPolicy.
 *
 * The rule of a case: the right "delete content" (the owner, the admins, the moderators when the community gives it), a
 * rank above the rank of the author of the case, and, for an item of a space, the read of the space. The rank of the author
 * is read at each request: a role change moves the case. A deleted account and a person who is not a member have rank 0, so
 * every person of the team with the right reads their cases; the owner has the highest rank, so nobody reads a case about
 * the owner. When the space of the item is gone, only the owner and the admins, who read every space, read the case until
 * it closes at night.
 *
 * ModerationCase::scopeDecidableBy() is the same rule for the database (the queue and its count): ModerationCaseAccessTest
 * holds both together.
 */
class ModerationCasePolicy
{
    use HandlesAuthorization;

    /**
     * The queue and its count: the people with "delete content". The list holds only the cases that they read.
     */
    final public function viewAny(User $user, Community $community): bool
    {
        return CommunityRoles::allows($user, $community, KnowiiModeratorPermission::DeleteContent);
    }

    final public function view(User $user, ModerationCase $case): bool
    {
        $community = $case->community;
        if (! $this->viewAny($user, $community)) {
            return false;
        }

        $author = $case->author;
        $authorRank = $author === null ? 0 : CommunityRoles::rankOfUser($author, $community);
        if ($authorRank >= CommunityRoles::rankOfUser($user, $community)) {
            return false;
        }

        if (! $case->item_kind->inSpace()) {
            return true;
        }

        $space = $case->space;
        if ($space === null) {
            return CommunityRoles::isOwnerOrAdmin($user, $community);
        }

        return Gate::forUser($user)->allows('view', $space);
    }
}
