<?php

namespace App\Support;

use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * Whether the reader may delete each comment or message of a page (`can_delete`, #1394, slice R5 of the reports design):
 * the rank of the author decides, so the answer differs per item. It is CommentPolicy::delete and
 * ChatMessagePolicy::delete for a whole page, with one query for the ranks of the authors. ItemDeleteRightsTest holds them
 * together. The reader reads the space or the conversation: the caller checked it.
 */
final class ItemDeleteRights
{
    /**
     * @param  iterable<ChatMessage>  $messages  The messages of one space or of one conversation
     */
    public static function attach(?User $user, iterable $messages): void
    {
        $items = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        $first = $items[0] ?? null;
        if ($user === null || $first === null) {
            return;
        }

        $first->loadMissing(['space.community', 'community']);
        $ranksAbove = self::ranksAbove($user, $first->space, $first->community, $items);
        // The author of a direct message deletes it while they read the conversation
        $keepsOwn = $first->space === null || $user->belongsToCommunity($first->community);
        foreach ($items as $message) {
            $message->canDelete = ! $message->isDeleted() && ! $message->isNotice()
                && (($message->author_id === $user->id && $keepsOwn) || $ranksAbove($message->author_id));
        }
    }

    /**
     * @param  list<Comment>  $comments  Comments of one post, one resource or one event
     */
    public static function attachToComments(?User $user, array $comments, Post|CommunityResource|Event|null $subject = null): void
    {
        $first = $comments[0] ?? null;
        if ($user === null || $first === null) {
            return;
        }

        $subject ??= $first->subject();
        $subject->loadMissing(['space.community', 'community']);
        $ranksAbove = self::ranksAbove($user, $subject->space, $subject->community, $comments);
        $isMember = $user->belongsToCommunity($subject->community);
        foreach ($comments as $comment) {
            $comment->canDelete = ! $comment->isDeleted()
                && (($comment->author_id === $user->id && $isMember) || $ranksAbove($comment->author_id));
        }
    }

    /**
     * The answer of CommunityRoles::ranksAbove() for the authors of these items, for a moderator of the space; no for anybody
     * else
     *
     * @param  list<Comment|ChatMessage>  $items
     * @return Closure(?int): bool
     */
    private static function ranksAbove(User $user, ?Space $space, Community $community, array $items): Closure
    {
        if ($space === null || ! Gate::forUser($user)->allows('moderate', $space)) {
            return static fn (?int $authorId): bool => false;
        }

        $rank = CommunityRoles::rankOfUser($user, $community);
        $authors = array_filter(array_map(static fn (Comment|ChatMessage $item): ?int => $item->author_id, $items));
        $ranks = CommunityRoles::ranksOf($community, array_values(array_unique($authors)));

        return static fn (?int $authorId): bool => $rank > ($authorId === null ? 0 : $ranks[$authorId] ?? 0);
    }
}
