<?php

namespace App\Policies;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who reads a page or a lesson (#1881, ADR 0086): the readers of its space, and for a free preview every member of the
 * community. A free lesson opens no other thing: its space keeps its own rule (`SpacePolicy::view`).
 */
class PagePolicy
{
    use HandlesAuthorization;

    final public function view(?User $user, Page $page): bool
    {
        return Gate::forUser($user)->allows('view', $page->space) || ($user !== null && $this->preview($user, $page));
    }

    /**
     * Whether the page is a free preview for this person. An allow list: each line is needed. PreviewAccess holds the same
     * rule for the database
     */
    final public function preview(User $user, Page $page): bool
    {
        return $page->free_preview
            && ! $page->isSection()
            && self::canHoldPreviews($page->space)
            && $user->belongsToCommunity($page->space->community);
    }

    /**
     * Whether the space can have free previews: a pages space or a course for access groups, in a shared community. In any
     * other one, each reader of the community reads every page already
     */
    public static function canHoldPreviews(Space $space): bool
    {
        return $space->type->holdsPages()
            && $space->visibility === KnowiiSpaceVisibility::Groups
            && in_array($space->community->visibility, [KnowiiCommunityVisibility::Private, KnowiiCommunityVisibility::Public], true);
    }

    /**
     * Whether the user makes the page a free preview and takes it back: the mark says who reads the page, so it is the right
     * of the people who decide who reads the space, and who read it themselves (#1325)
     */
    final public function manageFreePreview(User $user, Page $page): bool
    {
        $gate = Gate::forUser($user);

        return $gate->allows('manageSpaces', $page->space->community) && $gate->allows('view', $page->space);
    }
}
