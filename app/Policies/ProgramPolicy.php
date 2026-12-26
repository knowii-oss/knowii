<?php

namespace App\Policies;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiProgramState;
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
     * Start a program (#1864): the members, while it is published. What a person did in it is their own, so no rule here lets
     * another person read it
     */
    final public function start(User $user, Program $program): bool
    {
        return $program->state === KnowiiProgramState::Published && $this->viewAny($user, $program->community);
    }

    /**
     * Write the programs of the community and see the drafts: the people who manage its spaces
     */
    final public function manage(User $user, Community $community): bool
    {
        return $community->visibility !== KnowiiCommunityVisibility::Personal && $user->can('manageSpaces', $community);
    }
}
