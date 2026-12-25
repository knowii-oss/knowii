<?php

namespace App\Actions\Comments;

use App\Actions\Events\EventComments;
use App\Actions\Reports\ModerationDecisions;
use App\Actions\Reports\TeamRemovals;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Content\LeavesMarkers;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Comment;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\RemovalReason;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * The author or a moderator deletes a comment (#1565, ADR 0050). A comment that has a reply of other people (not a
 * marker, not written by the person who deletes, a deleted account included) stays as a marker, with every reply: the
 * same marker as the account deletion (`LeavesMarkers`, ADR 0043). Any other comment goes with its replies (cascade).
 *
 * With `delete_replies`, a person who moderates the space deletes the comment and every reply under it, a marker too
 * (`CommentPolicy::deleteWithReplies`). A marker whose last reply goes stays, like a chat message (#1185): nobody
 * deletes it again without `delete_replies`.
 *
 * The delete of the comment of another person names the rule and makes a decided case, or decides the open report on it (#1394,
 * TeamRemovals): the author reads a statement.
 */
class DeleteComment implements DeletesComments
{
    final public function delete(User $user, Comment $comment, array $input = []): ?Comment
    {
        // A comment of an event gives the answers of the other routes of the event first (#1516)
        if ($comment->event_id !== null && $comment->event !== null) {
            EventComments::assertAllowed($user, $comment->event, false);
        }
        $gate = Gate::forUser($user);
        if ($gate->none(['delete', 'deleteWithReplies'], $comment)) {
            throw new AuthorizationException;
        }

        /** @var array{delete_replies?: bool|int|string} $validated */
        $validated = Validator::make($input, ['delete_replies' => ['sometimes', 'boolean']])->validate();
        $withReplies = filter_var($validated['delete_replies'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $gate->authorize($withReplies ? 'deleteWithReplies' : 'delete', $comment);
        // The author reads why (#1394). A marker and a deleted account have nobody to tell
        $authorId = $comment->isDeleted() ? null : $comment->author_id;
        $reason = RemovalReason::forContent($input, $authorId !== null && $authorId !== $user->id);
        if ($reason !== null && $authorId !== null) {
            TeamRemovals::assertMayDecide($user, $comment->community, KnowiiReportItemKind::Comment, $authorId, $comment->subject()->space_id);
        }
        Log::info('Processing request to delete a comment', ['comment' => $comment->cuid, 'by' => $user->cuid]);

        if ($reason === null) {
            return self::apply($user, $comment, $withReplies);
        }

        return TeamRemovals::remove(
            $user, $comment->community, KnowiiReportItemKind::Comment, $comment, $reason,
            $withReplies ? KnowiiModerationContentAction::RemovedWithReplies : KnowiiModerationContentAction::Removed, false,
            static fn (Comment $locked): ?Comment => self::apply($user, $locked, $withReplies),
        );
    }

    final public function removeByDecision(User $user, Comment $comment, ModerationCase $case, bool $withReplies = false): void
    {
        if ($comment->event_id !== null && $comment->event !== null) {
            EventComments::assertAllowed($user, $comment->event, false);
        }
        ModerationDecisions::assertRemoves($user, $case, $comment);

        self::apply($user, $comment, $withReplies);
    }

    private static function apply(User $user, Comment $comment, bool $withReplies): ?Comment
    {
        // Built before the delete: the event names the subject of the comment. A marker is an update of the comment: the
        // open pages load the comments again and show it
        $updated = SpaceContentChanged::forComment(SpaceContentChanged::COMMENT_UPDATED, $comment);
        $deleted = SpaceContentChanged::forComment(SpaceContentChanged::COMMENT_DELETED, $comment);

        $marker = DB::transaction(static function () use ($user, $comment, $withReplies): bool {
            // Another delete at the same moment ends first: this one then finds nothing (404)
            Comment::query()->whereKey($comment->id)->lockForUpdate()->firstOrFail();
            $markers = app(LeavesMarkers::class);
            if (! $withReplies && $markers->commentsAnsweredByOthers([$comment->id], $user) !== []) {
                $markers->markComments([$comment->id]);

                return true;
            }

            // Before the cascade: a line of the notifications that holds other comments stays with them
            app(PrunesNotifications::class)->forComments([$comment->id, ...self::replyIds($comment)]);
            $comment->delete();

            return false;
        }, TeamRemovals::ATTEMPTS);

        event($marker ? $updated : $deleted);
        Log::info($marker ? 'Comment deleted, its marker stays' : 'Comment deleted', ['comment' => $comment->cuid]);

        return $marker ? $comment->refresh() : null;
    }

    /**
     * Held until the commit, before the lines of the notifications (NotificationLines)
     *
     * @return list<int>
     */
    private static function replyIds(Comment $comment): array
    {
        return array_values(Comment::query()->where('parent_id', $comment->id)->orderBy('id')->lockForUpdate()->get(['id'])->map(static fn (Comment $reply): int => $reply->id)->all());
    }
}
