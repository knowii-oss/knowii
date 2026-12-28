<?php

namespace App\Support;

use App\Models\Page;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What the page of a lesson says about its comments (#1440, ADR 0097), before the comments themselves
 *
 * @phpstan-type Summary array{state: 'open'|'after_quiz', off_by: 'space'|'lesson'|null, count: int}
 */
final class LessonComments
{
    /**
     * `after_quiz`: a member who did not answer the quiz yet reads how many comments wait, and nothing else. `off_by` says
     * which switch is off. Null: this reader has nothing to see there. A person who cannot read the space, a person who is not
     * a member for a lesson with a graded quiz, and everybody but the team when the comments are off and there is none
     *
     * @return Summary|null
     */
    public static function summary(?User $user, Page $page): ?array
    {
        $gate = Gate::forUser($user);
        if ($page->isSection() || ! $gate->allows('view', $page->space)) {
            return null;
        }

        $isOpen = $gate->allows('viewComments', $page);
        if (! $isOpen && ($user === null || ! $user->belongsToCommunity($page->space->community))) {
            return null;
        }

        $offBy = match (true) {
            ! $page->space->comments_enabled => 'space',
            $page->comments_closed => 'lesson',
            default => null,
        };
        $count = $page->comments()->count();
        if ($offBy !== null && $count === 0 && ! $gate->allows('managePages', $page->space)) {
            return null;
        }

        return ['state' => $isOpen ? 'open' : 'after_quiz', 'off_by' => $offBy, 'count' => $count];
    }
}
