<?php

namespace App\Actions\Conversations;

use App\Actions\Chat\CreateChatMessage;
use App\Actions\Notifications\Notify;
use App\Contracts\Conversations\SendsDirectMessages;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\NotificationMailWaits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Write a message in a conversation (#1186, ADR 0028): Markdown with mentions of the participants and images, like a
 * chat message. It marks nothing as read: only the read route moves the marker of a member.
 */
class SendDirectMessage implements SendsDirectMessages
{
    final public function send(User $user, Conversation $conversation, array $input): ChatMessage
    {
        Gate::forUser($user)->authorize('send', $conversation);

        /** @var array{body: string} $validated */
        $validated = Validator::make($input, CreateChatMessage::rules())->validate();

        $message = DB::transaction(static function () use ($user, $conversation, $validated): ChatMessage {
            // Every path locks the account rows first, then the row of the conversation (StartConversation, LeaveConversation).
            // The rows of the members who wait for an email take their account rows too
            $people = User::query()
                ->whereIn('id', DB::table('conversation_participants')->where('conversation_id', $conversation->id)->select('user_id'))
                ->orderBy('id')
                ->lock('for key share')
                ->pluck('id')
                ->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0);

            return self::write($user, $conversation, $validated['body'], array_values(array_diff($people->all(), [$user->id])));
        });

        Log::info('Direct message sent', ['conversation' => $conversation->cuid, 'message' => $message->cuid]);
        ChatMessageEvents::dispatch(ChatMessageEvents::CREATED, $message);

        return $message;
    }

    /**
     * Inside a transaction that holds the account rows of the participants: the message, its mentions and images, the time of
     * the conversation. The read marker of the author stays: an own message is never unread, and the author can have missed a
     * message that came before it. The others wait for the email about what they did not read (#1393, ADR 0084)
     *
     * @param  list<int>  $otherIds  the other participants
     */
    public static function write(User $user, Conversation $conversation, string $body, array $otherIds): ChatMessage
    {
        // Before the message gets its id: the messages of a conversation are stored in the order of their ids, and an email
        // that notes the newest one leaves no older one behind (ADR 0084, point 36)
        Conversation::query()->whereKey($conversation->id)->lock('for no key update')->value('id');

        $message = ChatMessage::create([
            'community_id' => $conversation->community_id,
            'conversation_id' => $conversation->id,
            'author_id' => $user->id,
            'body' => $body,
            'body_html' => '',
            // Explicit: the model does not read the database default after the insert
            'reply_count' => 0,
        ]);
        $message->setRelation('conversation', $conversation);
        $message->update(['body_html' => $message->renderBodyAndSyncMentions($body, $user)]);
        $message->syncUploadUsages($body);

        $conversation->update(['last_message_at' => $message->created_at]);
        if (! Notify::isSilenced()) {
            NotificationMailWaits::add(...$otherIds);
        }

        return $message;
    }
}
