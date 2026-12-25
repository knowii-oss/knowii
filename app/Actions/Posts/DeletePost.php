<?php

namespace App\Actions\Posts;

use App\Actions\Reports\ModerationDecisions;
use App\Actions\Reports\TeamRemovals;
use App\Contracts\Content\LeavesMarkers;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Posts\DeletesPosts;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Comment;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use App\Support\RemovalReason;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * The author or a moderator deletes a post (#1565, ADR 0050). A post that has a comment of other people (not a marker,
 * not written by the person who deletes, a deleted account included) stays as a marker, with every comment: the same
 * marker as the account deletion (`LeavesMarkers`, ADR 0043). Any other post goes with its comments, reactions and
 * mentions (cascade).
 *
 * With `delete_comments`, a person who moderates the space deletes the post and its whole discussion, a marker too
 * (`PostPolicy::deleteWithComments`).
 *
 * The delete of the post of another person names the rule and makes a decided case, or decides the open report on it (#1394,
 * TeamRemovals): the author reads a statement.
 */
class DeletePost implements DeletesPosts
{
    final public function delete(User $user, Post $post, array $input = []): ?Post
    {
        $gate = Gate::forUser($user);
        if ($gate->none(['delete', 'deleteWithComments'], $post)) {
            throw new AuthorizationException;
        }

        /** @var array{delete_comments?: bool|int|string} $validated */
        $validated = Validator::make($input, ['delete_comments' => ['sometimes', 'boolean']])->validate();
        $withComments = filter_var($validated['delete_comments'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $gate->authorize($withComments ? 'deleteWithComments' : 'delete', $post);
        // The author reads why (#1394). A marker and a deleted account have nobody to tell
        $authorId = $post->isDeleted() ? null : $post->author_id;
        $reason = RemovalReason::forContent($input, $authorId !== null && $authorId !== $user->id);
        if ($reason !== null && $authorId !== null) {
            TeamRemovals::assertMayDecide($user, $post->community, KnowiiReportItemKind::Post, $authorId, $post->space_id);
        }
        Log::info('Processing request to delete a post', ['post' => $post->cuid, 'by' => $user->cuid]);

        if ($reason === null) {
            return self::apply($user, $post, $withComments);
        }

        return TeamRemovals::remove(
            $user, $post->community, KnowiiReportItemKind::Post, $post, $reason,
            $withComments ? KnowiiModerationContentAction::RemovedWithReplies : KnowiiModerationContentAction::Removed, false,
            static fn (Post $locked): ?Post => self::apply($user, $locked, $withComments),
        );
    }

    final public function removeByDecision(User $user, Post $post, ModerationCase $case, bool $withComments = false): void
    {
        ModerationDecisions::assertRemoves($user, $case, $post);

        self::apply($user, $post, $withComments);
    }

    private static function apply(User $user, Post $post, bool $withComments): ?Post
    {
        // Built before the delete: the event names the space of the post. A marker is an update of the post: the open
        // post page loads it again and shows the marker, the lists drop it
        $updated = SpaceContentChanged::forPost(SpaceContentChanged::POST_UPDATED, $post);
        $deleted = SpaceContentChanged::forPost(SpaceContentChanged::POST_DELETED, $post);

        $marker = DB::transaction(static function () use ($user, $post, $withComments): bool {
            // Another delete at the same moment ends first: this one then finds nothing (404)
            Post::query()->whereKey($post->id)->lockForUpdate()->firstOrFail();
            $markers = app(LeavesMarkers::class);
            if (! $withComments && $markers->postsAnsweredByOthers([$post->id], $user) !== []) {
                $markers->markPosts([$post->id]);

                return true;
            }

            // Before the cascade: a line of the notifications that holds other posts stays with them
            $prunes = app(PrunesNotifications::class);
            $prunes->forPosts([$post->id]);
            $prunes->forComments(array_values(Comment::query()->where('post_id', $post->id)->get(['id'])->map(static fn (Comment $comment): int => $comment->id)->all()));
            $post->delete();

            return false;
        }, TeamRemovals::ATTEMPTS);

        event($marker ? $updated : $deleted);
        Log::info($marker ? 'Post deleted, its marker stays' : 'Post deleted', ['post' => $post->cuid]);

        return $marker ? $post->refresh() : null;
    }
}
