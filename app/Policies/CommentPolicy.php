<?php

namespace App\Policies;

use App\Models\Comment;
use App\Models\Page;
use App\Models\User;
use App\Support\CommunityRoles;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who can read and change a comment (#1175). Writing a comment is PostPolicy::comment,
 * CommunityResourcePolicy::comment (#1034), EventPolicy::comment (#1516) or PagePolicy::comment (#1440). Editing or deleting a
 * comment needs the access to its space (SpacePolicy::view), for the comments of each item alike, and for a comment of a lesson
 * the access to its comments (PagePolicy::viewComments).
 */
class CommentPolicy
{
    use HandlesAuthorization;

    final public function view(?User $user, Comment $comment): bool
    {
        $subject = $comment->subject();

        return Gate::forUser($user)->check($subject instanceof Page ? 'viewComments' : 'view', $subject);
    }

    /**
     * Members who can comment the item of the comment can react to its comments.
     */
    final public function react(User $user, Comment $comment): bool
    {
        return ! $comment->isDeleted() && Gate::forUser($user)->check('comment', $comment->subject());
    }

    /**
     * The author, while still a member of the community who can read the space of the comment.
     */
    final public function update(User $user, Comment $comment): bool
    {
        return ! $comment->isDeleted()
            && $comment->author_id === $user->id && $user->belongsToCommunity($comment->community)
            && Gate::forUser($user)->check('view', $comment->subject()->space)
            && ($comment->page_id === null || $this->view($user, $comment));
    }

    /**
     * The author (who can read the space), or a moderator of the space (SpacePolicy::moderate reads the space too) who
     * ranks above the author, as in the queue of reports (#1394, ModerationCasePolicy). A marker is never deleted again
     * this way, like a chat message (#1185): only with its replies (deleteWithReplies).
     */
    final public function delete(User $user, Comment $comment): bool
    {
        return ! $comment->isDeleted()
            && ($this->update($user, $comment) || $this->moderates($user, $comment));
    }

    /**
     * Delete the comment with every reply under it, the replies of other people too (#1565, ADR 0050): a moderator of
     * the space only, a marker included, on their own comment or on the comment of a person below their rank. The author
     * alone leaves a marker for the replies of other people. The rank of the people who replied does not count.
     */
    final public function deleteWithReplies(User $user, Comment $comment): bool
    {
        return $this->moderates($user, $comment)
            || ($comment->author_id === $user->id && Gate::forUser($user)->check('moderate', $comment->subject()->space));
    }

    private function moderates(User $user, Comment $comment): bool
    {
        return Gate::forUser($user)->check('moderate', $comment->subject()->space)
            && CommunityRoles::ranksAbove($user, $comment->author_id, $comment->community);
    }
}
