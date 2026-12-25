<?php

namespace App\Policies;

use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * The programs of a community (#1861, ADR 0085). A personal community has none. To see a program opens nothing: each step
 * follows the reading rule of its target (ProgramPaths), and no other policy asks for a program.
 */
class ProgramPolicy
{
    use HandlesAuthorization;

    /**
     * See the programs: the members
     */
    final public function viewAny(User $user, Community $community): bool
    {
        return $community->visibility !== KnowiiCommunityVisibility::Personal && $user->belongsToCommunity($community);
    }

    /**
     * See a program: the members. A draft is for the people who write the programs only
     */
    final public function view(User $user, Program $program): bool
    {
        return $program->isDraft()
            ? $this->manage($user, $program->community)
            : $this->viewAny($user, $program->community);
    }

    /**
     * Write the programs of the community and see the drafts: the people who manage its spaces
     */
    final public function manage(User $user, Community $community): bool
    {
        return $community->visibility !== KnowiiCommunityVisibility::Personal && $user->can('manageSpaces', $community);
    }
}
