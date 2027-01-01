<?php

namespace App\Actions\Quizzes;

use App\Contracts\Quizzes\DeletesQuizzes;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Page;
use App\Models\Quiz;
use App\Models\User;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Delete the quiz of a lesson (#1335): the managers of the course. Its questions, its choices and the results of the
 * members go by cascade. The lessons that members marked as done stay done.
 */
class DeleteQuiz implements DeletesQuizzes
{
    /**
     * @throws AuthorizationException
     */
    final public function delete(User $user, Quiz $quiz): void
    {
        $page = $quiz->page;
        Gate::forUser($user)->authorize('managePages', $page->space);

        DB::transaction(static function () use ($user, $page, $quiz): void {
            RightOfNow::lockSpace($user, $page->space, 'managePages');
            // One change at a time per lesson, as in SaveQuiz: an attempt that runs ends first (ADR 0084, point 36)
            Page::query()->whereKey($page->id)->lock('for no key update')->first();
            $quiz->delete();
        });
        event(SpaceContentChanged::forPage(SpaceContentChanged::PAGE_UPDATED, $page));

        Log::info('Quiz deleted', ['quiz' => $quiz->cuid]);
    }
}
