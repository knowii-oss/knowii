<?php

namespace App\Actions\Conversations;

use App\Actions\Chat\CreateChatMessage;
use App\Actions\Notifications\Notify;
use App\Contracts\Conversations\SendsDirectMessages;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\ChatWrites;
use App\Support\NotificationMailWaits;
use App\Support\TextKey;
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
    final public function send(User $user, Conversation $conversation, array $input, ?TextKey $key = null): ChatMessage
    {
        ChatWrites::assertThere($conversation);
        Gate::forUser($user)->authorize('send', $conversation);

        /** @var array{body: string} $validated */
        $validated = Validator::make($input, CreateChatMessage::rules())->validate();

        $message = DB::transaction(static function () use ($user, $conversation, $validated, $key): ChatMessage {
            // Every path locks the account rows first, then the row of the conversation (StartConversation, LeaveConversation).
            // The rows of the members who wait for an email take their account rows too
            $participants = $conversation->participants()->get(['users.id'])->map(static fn (User $person): int => $person->id)->all();
            $people = ChatWrites::hold($user, $conversation->community_id, null, array_values($participants));

            return $key?->first($user, $conversation, $conversation->messages(), $validated)
                ?? self::write($user, $conversation, $validated['body'], array_values(array_diff($people, [$user->id])), $key?->cuid);
        }, ChatWrites::ATTEMPTS);

        // A second try: the message is there since the first one
        if ($message->wasRecentlyCreated) {
            Log::info('Direct message sent', ['conversation' => $conversation->cuid, 'message' => $message->cuid]);
        }

        return $message;
    }

    /**
     * Inside a transaction that holds the account rows of the participants and the community (ChatWrites::hold()): the message, its mentions and images, the time of
     * the conversation. The read marker of the author stays: an own message is never unread, and the author can have missed a
     * message that came before it. The others wait for the email about what they did not read (#1393, ADR 0084)
     *
     * @param  list<int>  $otherIds  the other participants
     * @param  ?string  $cuid  The one of the key of the message (TextKey)
     */
    public static function write(User $user, Conversation $conversation, string $body, array $otherIds, ?string $cuid = null): ChatMessage
    {
        // Before the message gets its id: the messages of a conversation are stored in the order of their ids, and an email
        // that notes the newest one leaves no older one behind (ADR 0084, point 36)
        if (Conversation::query()->whereKey($conversation->id)->lock('for no key update')->value('id') === null) {
            throw new BusinessException(ChatWrites::GONE_MESSAGE);
        }

        $message = ChatMessage::create([
            'cuid' => $cuid,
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
        ChatWrites::tell(ChatMessageEvents::CREATED, $message);

        return $message;
    }
}
