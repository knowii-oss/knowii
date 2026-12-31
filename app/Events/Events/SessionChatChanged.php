<?php

namespace App\Events\Events;

use App\Constants;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\RoomSession;
use App\Traits\LeavesOutTheSender;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message in the chat of a session changed while a session is open (#1935, ADR 0103). It goes to the channel of that session only,
 * and never to the one of the space: some of its readers may not know that a room is open. Identifiers only, as SpaceContentChanged.
 * WARNING: the names are aligned with use-socket.ts (libs/common)
 */
class SessionChatChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, LeavesOutTheSender;

    public const string MESSAGE_CREATED = 'session.message.created';

    public const string MESSAGE_UPDATED = 'session.message.updated';

    public const string MESSAGE_DELETED = 'session.message.deleted';

    public const string REACTIONS_CHANGED = 'session.reactions.changed';

    public function __construct(
        public readonly string $name,
        public readonly string $channel,
        public readonly string $eventCuid,
        public readonly string $messageCuid,
        public readonly ?string $parentCuid,
    ) {}

    public static function forMessage(string $name, ChatMessage $message, Event $event, RoomSession $session): self
    {
        $change = new self($name, self::channelOf($event, $session), $event->cuid, $message->cuid, $message->parent_id === null ? null : $message->parent?->cuid);

        return $name === self::REACTIONS_CHANGED ? $change : $change->leaveOutTheSender();
    }

    public static function channelOf(Event $event, RoomSession $session): string
    {
        return strtr(Constants::WS_CHANNEL_SESSION_CHAT, [
            Constants::WS_CHANNEL_SESSION_CHAT_PARAM_COMMUNITY_CUID => $event->community->cuid,
            Constants::WS_CHANNEL_SESSION_CHAT_PARAM_EVENT_CUID => $event->cuid,
            Constants::WS_CHANNEL_SESSION_CHAT_PARAM_SESSION_CUID => $session->cuid,
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    public function broadcastWith(): array
    {
        return ['event_cuid' => $this->eventCuid, 'message_cuid' => $this->messageCuid, 'parent_cuid' => $this->parentCuid];
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
    }
}
