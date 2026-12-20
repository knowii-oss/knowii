<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;
use App\Support\ReportableItem;
use App\Support\ReportableItems;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Who reports an item, and who withdraws a report (#1394, ADR 0081). The team that decides on a case is
 * ModerationCasePolicy (slice R2a).
 */
class ReportPolicy
{
    use HandlesAuthorization;

    /**
     * A member of the community who reads the item, on an item that is not their own, not a marker and not the content of
     * the owner of the community. Every role reports, the team too: a case goes to the people who rank above its author.
     * A block between two members changes nothing. ReportContent gives each refusal its own answer.
     */
    final public function create(User $user, ReportableItem $item): bool
    {
        return ReportableItems::readable($user, $item)
            && $user->belongsToCommunity($item->community)
            && $item->authorId !== $user->id
            && ! $item->isMarker
            && ! $item->isOwnersContent();
    }

    /**
     * The reporter, while the case is open
     */
    final public function delete(User $user, Report $report): bool
    {
        return $report->reporter_id === $user->id && $report->moderationCase->isOpen();
    }
}
