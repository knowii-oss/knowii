<?php

namespace App\Policies;

use App\Enums\KnowiiModeratorPermission;
use App\Models\Community;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\CommunityRoles;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who reads the queue of a community and its moderation cases, and who decides on them (#1394, ADR 0081, slices R2a and
 * R2b of the reports design). The people who report are ReportPolicy.
 *
 * The rule of a case: the right "delete content" (the owner, the admins, the moderators when the community gives it), a
 * rank above the rank of the author of the case, and, for an item of a space, the read of the space. The rank of the author
 * is read at each request: a role change moves the case. A deleted account and a person who is not a member have rank 0, so
 * every person of the team with the right reads their cases; the owner has the highest rank, so nobody reads a case about
 * the owner. The author of an event is its host, and the host can change after the report: the person then ranks above both,
 * the author of the case and the host of today. When the space of the item is gone, only the owner and the admins, who
 * read every space, read the case until it closes at night.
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
        return $this->mayRead($user, $case, false);
    }

    /**
     * The rule of a case. With $asHost, the host of today may be this person
     */
    private function mayRead(User $user, ModerationCase $case, bool $asHost): bool
    {
        $community = $case->community;
        if (! $this->viewAny($user, $community)) {
            return false;
        }

        if (! CommunityRoles::ranksAbove($user, $case->author_id, $community)) {
            return false;
        }

        // An event without a host, and an event that is gone, ask nothing more
        $hostId = $case->event_id === null ? null : Event::query()->whereKey($case->event_id)->first(['id', 'host_id'])?->host_id;
        if ($hostId !== null && ! ($asHost && $hostId === $user->id) && ! CommunityRoles::ranksAbove($user, $hostId, $community)) {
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

    /**
     * Keep the item or remove it (slice R2b): the people who read the case. The removal of the member asks the right of
     * that removal too ("manage members" and a rank above the member, DecideModerationCase). A case that is no longer open
     * answers 409 in the action, not here: its readers learn who decided.
     */
    final public function decide(User $user, ModerationCase $case): bool
    {
        return $this->view($user, $case);
    }

    /**
     * Decide the open case of an event with its delete (TeamRemovals): the rule of `decide`, also for the host of today, who
     * deletes their own event. They rank above the author of the case. The page of the event asks for the rule.
     */
    final public function decideByDelete(User $user, ModerationCase $case): bool
    {
        return $this->mayRead($user, $case, true);
    }
}
