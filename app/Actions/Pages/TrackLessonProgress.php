<?php

namespace App\Actions\Pages;

use App\Contracts\Pages\TracksLessonProgress;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\Page;
use App\Models\User;
use App\Support\DoableItems;
use App\Support\DoneItems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * Course progress per member (#1304, ADR 0034). It changes only the member's own data, so reading the course is enough
 * (`pages:read`), but only members of the community track it: SpacePolicy::trackProgress. DoneItems writes it, and the day of
 * completion of the programs that hold the lesson (#1864).
 */
class TrackLessonProgress implements TracksLessonProgress
{
    /**
     * @throws AuthorizationException
     * @throws BusinessException
     */
    final public function complete(User $user, Page $page): void
    {
        $this->authorize($user, $page);

        if (DoneItems::add($user, $page->space->community_id, new DoableItems([$page->id]))->isEmpty()) {
            // Somebody deleted the lesson meanwhile
            throw (new ModelNotFoundException)->setModel(Page::class, [$page->cuid]);
        }
    }

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     */
    final public function reopen(User $user, Page $page): void
    {
        $this->authorize($user, $page);

        DoneItems::remove($user, $page->space->community_id, new DoableItems([$page->id]));
    }

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     */
    private function authorize(User $user, Page $page): void
    {
        Gate::forUser($user)->authorize('trackProgress', $page->space);

        if ($page->space->type !== KnowiiSpaceType::Course || $page->isSection()) {
            throw new BusinessException('Only the lessons of a course space can be marked as done');
        }
    }
}
