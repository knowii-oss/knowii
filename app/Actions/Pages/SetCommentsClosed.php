<?php

namespace App\Actions\Pages;

use App\Contracts\Pages\SetsCommentsClosed;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Models\Page;
use App\Models\User;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * The switch of the comments of one lesson or page (#1440, ADR 0097), for the people who manage the pages. The switch of the
 * whole course or pages space is a field of the space (UpdateSpace): the comments are on when both say so. It changes neither
 * the author nor the date of the page.
 */
class SetCommentsClosed implements SetsCommentsClosed
{
    final public function set(User $user, Page $page, bool $isClosed): void
    {
        Gate::forUser($user)->authorize('managePages', $page->space);
        if ($page->isSection()) {
            throw new BusinessException('A section has no comments');
        }

        // Not through the model: the date of the page stays. The update waits for a comment that is written now (PageComments)
        $changed = DB::transaction(static function () use ($user, $page, $isClosed): int {
            RightOfNow::lockSpace($user, $page->space, 'managePages');

            return Page::query()->toBase()->where('id', $page->id)->where('comments_closed', ! $isClosed)->update(['comments_closed' => $isClosed]);
        });
        if ($changed === 0) {
            return;
        }

        Log::info('The comments of a page changed', ['page' => $page->cuid, 'closed' => $isClosed]);
        event(SpaceContentChanged::forPage(SpaceContentChanged::PAGE_UPDATED, $page));
    }
}
