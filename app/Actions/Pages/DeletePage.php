<?php

namespace App\Actions\Pages;

use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Pages\DeletesPages;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Page;
use App\Models\User;
use App\Support\ContentFiles;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Delete a page (#1179). Its upload usages go by cascade; `uploads:prune` deletes the images that nothing else uses.
 */
class DeletePage implements DeletesPages
{
    private const int ATTEMPTS = 3;

    final public function delete(User $user, Page $page): void
    {
        Gate::forUser($user)->authorize('managePages', $page->space);

        // Built before the delete: the event needs the space of the page
        $event = SpaceContentChanged::forPage(SpaceContentChanged::PAGE_DELETED, $page);
        DB::transaction(static function () use ($user, $page): void {
            RightOfNow::lockSpace($user, $page->space, 'managePages');
            // Another delete at the same moment ends first: this one then finds nothing (404)
            Page::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();
            // Under the lock and before the delete: the material files of the lesson or the section go after it (#1336)
            $files = ContentFiles::ofPage($page);
            // Before the cascade: a line of the notifications that holds other lessons stays with them
            $prunes = app(PrunesNotifications::class);
            $prunes->forPages([$page->id]);
            $prunes->forCommentsOfPages([$page->id]);
            // A try that a deadlock ended can have come to the delete already: the model says "gone", and the row is there
            $page->exists = true;
            $page->delete();
            $files->go();
        }, self::ATTEMPTS);

        Log::info('Page deleted', ['page' => $page->cuid]);
        event($event);
    }
}
