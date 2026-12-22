<?php

namespace App\Policies;

use App\Models\ChatMessage;
use App\Models\User;
use App\Support\CommunityRoles;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Chat messages (#1185): members who can write in the space chat and react; the author edits and deletes their
 * messages, while still a member of the community who can read the space (#1324); the members who moderate the space
 * delete the messages of the people who rank below them (#1394). Direct messages (#1186) follow their conversation: the participants who can write react, the
 * author edits while they may still write in the conversation (ConversationPolicy::send) and deletes while they read
 * it; nobody else deletes it here: the team removes a reported direct message through its decision on the case only
 * (ADR 0028 point 3, DeletesChatMessages::removeByDecision()). The line that says that a member left a group (ADR 0028) takes no edit, delete or reaction.
 */
class ChatMessagePolicy
{
    use HandlesAuthorization;

    final public function react(User $user, ChatMessage $message): bool
    {
        if ($message->conversation !== null) {
            return ! $message->isDeleted() && ! $message->isNotice() && Gate::forUser($user)->check('send', $message->conversation);
        }

        return ! $message->isDeleted()
            && $user->belongsToCommunity($message->community)
            && Gate::forUser($user)->check('view', $message->space);
    }

    final public function update(User $user, ChatMessage $message): bool
    {
        if ($message->isDeleted() || $message->isNotice() || $message->author_id !== $user->id) {
            return false;
        }

        // A direct message: a block, or a community that turned direct messages off, stops the edit like a new message
        if ($message->conversation !== null) {
            return Gate::forUser($user)->check('send', $message->conversation);
        }

        return $user->belongsToCommunity($message->community) && Gate::forUser($user)->check('view', $message->space);
    }

    final public function delete(User $user, ChatMessage $message): bool
    {
        if ($message->isDeleted() || $message->isNotice() || ! Gate::forUser($user)->check('view', $message->conversation ?? $message->space)) {
            return false;
        }

        // The author of a direct message deletes it while they read the conversation (ConversationPolicy::view)
        if ($message->conversation !== null) {
            return $message->author_id === $user->id;
        }

        return ($message->author_id === $user->id && $user->belongsToCommunity($message->community))
            || (Gate::forUser($user)->check('moderate', $message->space)
                && CommunityRoles::ranksAbove($user, $message->author_id, $message->community));
    }
}
