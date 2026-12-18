<?php

namespace App\Actions\Conversations;

use App\Contracts\Conversations\LeavesConversations;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\Conversations;
use App\Support\LiveConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * A participant leaves a group conversation (ADR 0028). Their participant row goes, so they no longer read it, count
 * it or get a live update of it, and their live connections end (ADR 0075) so that its channel closes. The others read
 * a line "<name> left the conversation" (a message with the notice `left`, without a text) and get it live. A group
 * stays a group, also with two people or one: it never becomes their one-to-one conversation. A one-to-one
 * conversation cannot be left: a block is its tool. Leaving works also when the community turned direct messages off.
 * When the last person leaves, nobody can read the conversation any more: it is deleted with its messages.
 */
class LeaveConversation implements LeavesConversations
{
    public const string DIRECT_MESSAGE = 'A conversation between two members cannot be left. Block the member to stop their messages.';

    final public function leave(User $user, Conversation $conversation): void
    {
        Gate::forUser($user)->authorize('view', $conversation);

        if ($conversation->isDirect()) {
            throw new BusinessException(self::DIRECT_MESSAGE);
        }

        $notice = DB::transaction(static function () use ($user, $conversation): ?ChatMessage {
            // The row of the conversation, locked: two last people who leave at the same moment count one after the other
            Conversation::query()->whereKey($conversation->id)->lockForUpdate()->value('id');

            // Two requests of the same person leave once: the second deletes no row and writes no line
            $left = DB::table('conversation_participants')
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->delete();
            if ($left === 0) {
                return null;
            }

            // The last person left: nobody can read the conversation any more, so it goes with its messages
            if (Conversations::deleteIfEmpty([$conversation->id]) > 0) {
                return null;
            }

            $notice = ChatMessage::create([
                'community_id' => $conversation->community_id,
                'conversation_id' => $conversation->id,
                'author_id' => $user->id,
                'body' => '',
                'body_html' => '',
                'notice' => ChatMessage::NOTICE_LEFT,
                // Explicit: the model does not read the database default after the insert
                'reply_count' => 0,
            ]);
            $notice->setRelation('conversation', $conversation);
            $conversation->update(['last_message_at' => $notice->created_at]);

            return $notice;
        });

        Log::info('Conversation left', ['conversation' => $conversation->cuid, 'user' => $user->cuid, 'deleted' => $notice === null]);
        // The participants who stay: the person who left is no longer one of them. A conversation that went has nobody to tell
        if ($notice !== null) {
            ChatMessageEvents::dispatch(ChatMessageEvents::CREATED, $notice);
        }
        LiveConnections::endFor($user);
    }
}
