<?php

namespace App\Support;

use App\Models\ChatMessage;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Whether the reader may delete each message of a page (`can_delete`, #1394, slice R5 of the reports design): the rank of
 * the author decides, so the answer differs per message. It is ChatMessagePolicy::delete for a whole page, with one query
 * for the ranks of the authors. ItemDeleteRightsTest holds both together. The reader reads the space or the conversation:
 * the caller checked it.
 */
final class ItemDeleteRights
{
    /**
     * @param  iterable<ChatMessage>  $messages  The messages of one space or of one conversation
     */
    public static function attach(?User $user, iterable $messages): void
    {
        $items = Collection::make(is_array($messages) ? $messages : iterator_to_array($messages, false));
        $first = $items->first();
        if ($user === null || $first === null) {
            return;
        }

        $first->loadMissing(['space.community', 'community']);
        $space = $first->space;
        $community = $first->community;
        $isMember = $user->belongsToCommunity($community);
        $ranks = [];
        $rank = 0;
        if ($space instanceof Space && Gate::forUser($user)->allows('moderate', $space)) {
            $rank = CommunityRoles::rankOfUser($user, $community);
            $ranks = CommunityRoles::ranksOf($community, array_values(array_unique(array_filter($items->map(static fn (ChatMessage $message): ?int => $message->author_id)->all()))));
        }

        foreach ($items as $message) {
            $isOwn = $message->author_id === $user->id;
            // The author of a direct message deletes it while they read the conversation
            $message->canDelete = ! $message->isDeleted() && ! $message->isNotice() && (
                ($isOwn && ($isMember || $space === null))
                || $rank > ($message->author_id === null ? 0 : $ranks[$message->author_id] ?? 0)
            );
        }
    }
}
