<?php

namespace App\Support;

use App\Events\Conversations\ConversationChanged;
use App\Events\Events\SessionChatChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\ChatMessage;

/**
 * The real-time event of a chat message, on the channel of its place: the chat space (SpaceContentChanged), the
 * conversation (ConversationChanged, #1186) or the open session of the event (SessionChatChanged, #1935). Without an open session, a
 * change of a message of an event is told to nobody.
 */
final class ChatMessageEvents
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string DELETED = 'deleted';

    public const string REACTIONS = 'reactions';

    public static function dispatch(string $change, ChatMessage $message): void
    {
        if ($message->isDirectMessage()) {
            event(ConversationChanged::forMessage(match ($change) {
                self::CREATED => ConversationChanged::MESSAGE_CREATED,
                self::UPDATED => ConversationChanged::MESSAGE_UPDATED,
                self::DELETED => ConversationChanged::MESSAGE_DELETED,
                default => ConversationChanged::REACTIONS_CHANGED,
            }, $message));

            return;
        }
        $event = $message->event;
        if ($event !== null) {
            $session = SessionChat::openSessionOf($event);
            if ($session !== null) {
                event(SessionChatChanged::forMessage(match ($change) {
                    self::CREATED => SessionChatChanged::MESSAGE_CREATED,
                    self::UPDATED => SessionChatChanged::MESSAGE_UPDATED,
                    self::DELETED => SessionChatChanged::MESSAGE_DELETED,
                    default => SessionChatChanged::REACTIONS_CHANGED,
                }, $message, $event, $session));
            }

            return;
        }

        event($change === self::REACTIONS
            ? SpaceContentChanged::forReactions($message)
            : SpaceContentChanged::forMessage(match ($change) {
                self::CREATED => SpaceContentChanged::MESSAGE_CREATED,
                self::UPDATED => SpaceContentChanged::MESSAGE_UPDATED,
                default => SpaceContentChanged::MESSAGE_DELETED,
            }, $message));
    }
}
