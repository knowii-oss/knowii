<?php

namespace App\Actions\Chat;

use App\Contracts\Chat\UpdatesChatMessages;
use App\Models\ChatMessage;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\ChatWrites;
use App\Support\SessionChat;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * The author changes the text of their message (#1185). The message shows "edited". In the chat of a session (#1935), while they are in
 * the room.
 */
class UpdateChatMessage implements UpdatesChatMessages
{
    final public function update(User $user, ChatMessage $message, array $input): ChatMessage
    {
        ChatWrites::assertThere($message);
        $session = $message->event === null ? null : SessionChat::assertWrites($user, $message->event, $message);
        Gate::forUser($user)->authorize('update', $message);

        /** @var array{body: string} $validated */
        $validated = Validator::make($input, CreateChatMessage::rules())->validate();

        ChatWrites::change($user, $message, $session, ChatMessageEvents::UPDATED, static function () use ($message, $user, $validated): void {
            $message->update([
                'body' => $validated['body'],
                'body_html' => $message->renderBodyAndSyncMentions($validated['body'], $user),
                'edited_at' => now(),
            ]);
            $message->syncUploadUsages($validated['body']);
        });

        Log::info('Chat message updated', ['message' => $message->cuid]);

        return $message;
    }
}
