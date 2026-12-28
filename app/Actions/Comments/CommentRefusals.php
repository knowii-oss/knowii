<?php

namespace App\Actions\Comments;

use App\Actions\Events\EventComments;
use App\Contracts\Comments\HoldsComments;
use App\Exceptions\BusinessException;
use App\Models\Comment;
use App\Models\Event;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The answers that an item gives before the rules of the comments themselves (CommentPolicy, and `comment` of the policy of
 * the item): the same ones as on its other routes. Every action on a comment asks here first, so that every caller gets the
 * same answers. A post and a resource have none of their own.
 */
final class CommentRefusals
{
    /**
     * @param  bool  $create  whether the person adds a comment
     *
     * @throws ModelNotFoundException<Event>
     * @throws AuthorizationException
     * @throws BusinessException
     */
    public static function assertAllowed(User $user, HoldsComments $subject, bool $create): void
    {
        if ($subject instanceof Event) {
            EventComments::assertAllowed($user, $subject, $create);
        }
    }

    /**
     * For a change of a comment that exists, or of its reactions
     *
     * @throws ModelNotFoundException<Event>
     * @throws AuthorizationException
     * @throws BusinessException
     */
    public static function assertAllowedOn(User $user, Comment $comment): void
    {
        self::assertAllowed($user, $comment->subject(), false);
    }

    /**
     * In the transaction that adds the comment: what the item is now decides, and it stays so until the commit
     *
     * @throws ModelNotFoundException<Event>
     * @throws BusinessException
     */
    public static function assertStillAllowed(HoldsComments $subject): void
    {
        if ($subject instanceof Event) {
            // A shared lock: comments do not wait for each other, a change of state waits for them, and they for it
            EventComments::assertNotDraft(Event::query()->whereKey($subject->id)->sharedLock()->firstOrFail(['id', 'state']));
        }
    }
}
