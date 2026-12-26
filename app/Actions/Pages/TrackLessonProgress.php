<?php

namespace App\Actions\Pages;

use App\Contracts\Pages\TracksLessonProgress;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\ProgramMark;
use App\Models\User;
use App\Support\DoableItems;
use App\Support\DoneItems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * Course progress per member (#1304, ADR 0034). It changes only the member's own data, so reading the course is enough
 * (`pages:read`), but only members of the community track it: SpacePolicy::trackProgress. DoneItems writes it, and the day of
 * completion of the programs that hold the lesson (#1864). A free lesson is one more that a member marks (#1881, ADR 0086).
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
     * The rows of the person say everything: the page is never asked for
     */
    final public function takeBack(User $user, Community $community, string $pageCuid): void
    {
        // An address holds any bytes, and the database reads text only
        if (preg_match('/^[a-z0-9]+$/D', $pageCuid) !== 1) {
            return;
        }

        $ofPage = static fn (Builder $page): Builder => $page->where('cuid', $pageCuid);
        $lesson = LessonProgress::query()->where('user_id', $user->id)->where('community_id', $community->id)->whereHas('page', $ofPage)->first(['page_id'])?->page_id;
        $page = ProgramMark::query()->where('user_id', $user->id)->where('community_id', $community->id)->whereHas('page', $ofPage)->first(['page_id'])?->page_id;

        DoneItems::remove($user, $community->id, new DoableItems($lesson === null ? [] : [$lesson], $page === null ? [] : ['page_id' => [$page]]));
    }

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     */
    private function authorize(User $user, Page $page): void
    {
        $gate = Gate::forUser($user);
        if (! $gate->allows('preview', $page)) {
            $gate->authorize('trackProgress', $page->space);
        }

        if ($page->space->type !== KnowiiSpaceType::Course || $page->isSection()) {
            throw new BusinessException('Only the lessons of a course space can be marked as done');
        }
    }
}
