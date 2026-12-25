<?php

namespace App\Actions\Chat;

use App\Contracts\Chat\MarksChatAsRead;
use App\Contracts\Notifications\MarksNotificationsRead;
use App\Models\ChatRead;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Remember the last first-level message that a member read in a chat space (#1185): the "new messages" line and the
 * unread count of the space navigation start after it. The marker never goes back.
 *
 * With a reply, the member read its thread up to it (#1393): the mentions of the thread are read, and the marker stays.
 */
class MarkChatAsRead implements MarksChatAsRead
{
    final public function markAsRead(User $user, Space $space, array $input): void
    {
        Gate::forUser($user)->authorize('view', $space);
        if (! $user->belongsToCommunity($space->community)) {
            return;
        }

        /** @var array{message_cuid: string} $validated */
        $validated = Validator::make($input, ['message_cuid' => ['required', 'string']])->validate();

        $message = $space->chatMessages()->where('cuid', $validated['message_cuid'])->first(['id', 'parent_id']);
        if ($message === null) {
            return;
        }
        if ($message->parent_id !== null) {
            app(MarksNotificationsRead::class)->readThread($user, $message->parent_id, $message->id);

            return;
        }

        $read = ChatRead::query()->firstOrNew(['user_id' => $user->id, 'space_id' => $space->id]);
        $read->last_read_message_id = max($read->last_read_message_id ?? 0, $message->id);
        $read->save();

        // The mentions of the space up to this message are read too (#1474, design 5.2.5)
        app(MarksNotificationsRead::class)->readChat($user, $space, $message->id);
    }
}
