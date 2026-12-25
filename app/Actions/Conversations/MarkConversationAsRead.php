<?php

namespace App\Actions\Conversations;

use App\Contracts\Conversations\MarksConversationsAsRead;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Remember the last message that a participant read (#1186): the unread counts start after it. The marker never goes
 * back: what it passed no longer waits for an email (#1393, ADR 0084).
 */
class MarkConversationAsRead implements MarksConversationsAsRead
{
    final public function markAsRead(User $user, Conversation $conversation, array $input): void
    {
        Gate::forUser($user)->authorize('view', $conversation);

        /** @var array{message_cuid: string} $validated */
        $validated = Validator::make($input, ['message_cuid' => ['required', 'string']])->validate();

        $id = $conversation->messages()->where('cuid', $validated['message_cuid'])->value('id');
        if (! is_numeric($id)) {
            return;
        }

        // The comparison is in the statement: two devices can mark at the same moment, in any order
        DB::table('conversation_participants')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->where('last_read_message_id', '<', (int) $id)
            ->update(['last_read_message_id' => (int) $id, 'updated_at' => now()]);
    }
}
