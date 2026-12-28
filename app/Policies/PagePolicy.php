<?php

namespace App\Policies;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Support\LessonCommentAccess;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who reads a page or a lesson (#1881, ADR 0086): the readers of its space, and for a free preview every member of the
 * community. A free lesson opens no other thing: its space keeps its own rule (`SpacePolicy::view`), and its comments are for
 * the readers of the space (#1440).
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
     * Read the comments of the page (#1440, ADR 0097): the readers of its space, and for a lesson with a quiz that gives a
     * grade, the ones who answered it once. Never a person who only tries the free lesson: this rule does not ask `view`. The
     * switches do not count: comments that are off stay readable
     */
    final public function viewComments(?User $user, Page $page): bool
    {
        return ! $page->isSection()
            && Gate::forUser($user)->allows('view', $page->space)
            && LessonCommentAccess::isOpenFor($user, $page);
    }

    /**
     * Comment the page, reply to a comment, and react to its comments (#1440): a member of the community who reads the comments,
     * while the comments of the space are on and the ones of the page are not closed. The posting policy of the space does not
     * count: it says who writes the lessons
     */
    final public function comment(User $user, Page $page): bool
    {
        return $page->space->comments_enabled
            && ! $page->comments_closed
            && $user->belongsToCommunity($page->space->community)
            && $this->viewComments($user, $page);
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
