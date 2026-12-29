<?php

namespace App\Actions\Comments;

use App\Contracts\Comments\SettlesLessonQuestions;
use App\Models\Comment;
use App\Models\Community;
use App\Models\User;
use App\Support\LessonQuestion;
use App\Support\LessonQuestions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * "No answer needed" on a thread of the list of the lesson comments (#1440, ADR 0097), and its "Undo", for the people who manage
 * the pages of the space. `settled_at` is the date of the last comment that the person read: a comment that comes after it
 * waits, also one that came before the person pressed. The comment itself does not change, nor its date.
 */
class SettleLessonQuestion implements SettlesLessonQuestions
{
    final public function set(User $user, Community $community, string $comment, bool $isSettled, array $input = []): LessonQuestion
    {
        Gate::forUser($user)->authorize('viewLessonQuestions', $community);
        $spaces = LessonQuestions::spaces($user, $community);
        $question = LessonQuestions::find($community, $spaces, $comment) ?? throw (new ModelNotFoundException)->setModel(Comment::class, [$comment]);

        /** @var array{last_comment?: string|null} $validated */
        $validated = Validator::make($input, ['last_comment' => ['sometimes', 'nullable', 'string']])->validate();

        $until = $isSettled ? self::lastRead($question->comment, $validated['last_comment'] ?? null)->created_at : null;
        // Not through the model: the date of the comment stays
        $comments = Comment::query()->toBase()->where('id', $question->comment->id);
        if ($until !== null) {
            // A colleague read a later comment: their date stays
            $comments->where(static fn (QueryBuilder $query) => $query->whereNull('settled_at')->orWhere('settled_at', '<', $until));
        }
        $comments->update(['settled_at' => $until]);
        Log::info($isSettled ? 'A lesson comment needs no answer' : 'A lesson comment waits for an answer again', ['comment' => $question->comment->cuid]);

        return LessonQuestions::find($community, $spaces, $comment) ?? throw (new ModelNotFoundException)->setModel(Comment::class, [$comment]);
    }

    /**
     * The comment of the thread that the person names, or the last one
     *
     * @throws ValidationException
     */
    private static function lastRead(Comment $first, ?string $cuid): Comment
    {
        $thread = Comment::query()->where(static fn (Builder $query) => $query->whereKey($first->id)->orWhere('parent_id', $first->id));
        $comment = $cuid === null
            ? $thread->whereNull('deleted_at')->orderByDesc('id')->first()
            : $thread->where('cuid', $cuid)->first();

        return $comment ?? throw ValidationException::withMessages(['last_comment' => 'This comment is not in the thread']);
    }
}
