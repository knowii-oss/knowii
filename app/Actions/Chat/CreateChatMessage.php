<?php

namespace App\Actions\Chat;

use App\Constants;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Notifications\FollowsThreads;
use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiFollowReason;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use App\Rules\MaxMarkdownImages;
use App\Support\ChatMessageEvents;
use App\Support\ChatWrites;
use App\Support\SessionChat;
use App\Support\TextKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Write a message in a chat space, or a reply in the thread of a message (one level, #1185). The posting policy of the
 * space decides who writes. In the chat of a session (#1935, ADR 0103), the people in the room write, and a reply is for a message of
 * the open session.
 */
class CreateChatMessage implements CreatesChatMessages
{
    final public function create(User $user, Space|Event $place, array $input, ?TextKey $key = null): ChatMessage
    {
        ChatWrites::assertThere($place);
        $session = $place instanceof Event ? SessionChat::assertWrites($user, $place) : null;
        if ($place instanceof Space) {
            Gate::forUser($user)->authorize('contribute', $place);

            if ($place->type !== KnowiiSpaceType::Chat) {
                throw new BusinessException('Messages can only be written in chat spaces');
            }
        }

        /** @var array{body: string, parent_cuid?: string|null} $validated */
        $validated = Validator::make($input, [
            ...self::rules(),
            'parent_cuid' => ['nullable', 'string'],
        ])->validate();

        $parent = null;
        if (! empty($validated['parent_cuid'])) {
            $parent = ($place instanceof Event ? $place->messages() : $place->chatMessages())->where('cuid', $validated['parent_cuid'])->first()
                ?? throw new BusinessException($place instanceof Event ? SessionChat::NOT_OF_THIS_SESSION_MESSAGE : 'This message does not exist in this space');
            if ($session !== null && $parent->created_at < $session->opened_at) {
                throw new BusinessException(SessionChat::NOT_OF_THIS_SESSION_MESSAGE);
            }
            if ($parent->parent_id !== null) {
                throw new BusinessException('Threads have one level: reply to the first message of the thread');
            }
            if ($parent->isDeleted()) {
                throw new BusinessException(ChatWrites::DELETED_MESSAGE);
            }
        }

        $message = DB::transaction(static function () use ($place, $session, $user, $validated, $parent, $key) {
            ChatWrites::hold($user, $place->community_id, $place instanceof Event ? $place->space_id : $place->id, array_filter([$parent?->author_id]));
            if ($session !== null) {
                SessionChat::assertStillOpen($session);
            }
            $saved = $key?->first($user, $place, $place instanceof Event ? $place->messages() : $place->chatMessages(), $validated);
            if ($saved !== null) {
                return $saved;
            }
            $first = $parent === null ? null : ChatWrites::message($parent);
            $message = ChatMessage::create([
                'cuid' => $key?->cuid,
                'community_id' => $place->community_id,
                $place instanceof Event ? 'event_id' : 'space_id' => $place->id,
                'author_id' => $user->id,
                'parent_id' => $first?->id,
                'body' => $validated['body'],
                'body_html' => '',
                // Explicit: the model does not read the database default after the insert
                'reply_count' => 0,
            ]);
            // Mentions need the message id: render once it exists (#1177)
            $message->update(['body_html' => $message->renderBodyAndSyncMentions($validated['body'], $user)]);
            $message->syncUploadUsages($validated['body']);

            if ($first !== null) {
                ChatWrites::countReplies($first->id);
            }
            // A reply makes a thread: the author of the first message and the member who replies follow it (#1475). A first
            // message follows nothing until it has a reply, so that a chat does not write a row per message. A thread of a session
            // ends with it: nobody follows it
            if ($first !== null && $place instanceof Space) {
                $follows = app(FollowsThreads::class);
                if ($first->author !== null) {
                    $follows->followByWriting($first->author, $first, KnowiiFollowReason::Wrote);
                }
                $follows->followByWriting($user, $first, KnowiiFollowReason::Replied);
            }
            ChatWrites::tell(ChatMessageEvents::CREATED, $message);

            return $message;
        }, ChatWrites::ATTEMPTS);

        // A second try: everything below happened at the first one
        if (! $message->wasRecentlyCreated) {
            return $message;
        }

        Log::info('Chat message created', ['message' => $message->cuid, 'thread' => $parent?->cuid]);
        // The members mentioned in the message are told (#1474), and the ones who follow the thread or chose "Everything"
        // for the space (#1475): queued jobs, after the commit
        app(Notifies::class)->notify($message);

        return $message;
    }

    /**
     * WARNING: aligned with chatMessageFormSchema (chat-message.schema.ts)
     *
     * @return array<string, list<string|object>>
     */
    public static function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:1', 'max:'.Constants::MAX_LENGTH_CHAT_MESSAGE, new MaxMarkdownImages],
        ];
    }
}
