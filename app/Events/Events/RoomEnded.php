<?php

namespace App\Events\Events;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Models\Event;
use App\Support\Features;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The live room of an event closed (#1932): a page of the event that is not in the room asks for it again, and does not say that it is
 * open until its next look. It goes to the channel of the room of this event, and never to the one of the space: some of its readers may
 * not know that a room is open. Never who was there, and never why it closed.
 * WARNING: the name is aligned with use-socket.ts (libs/common)
 */
class RoomEnded implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string NAME = 'room.ended';

    public function __construct(private readonly string $communityCuid, public readonly string $eventCuid) {}

    public static function of(Event $event): self
    {
        return new self($event->community->cuid, $event->cuid);
    }

    /**
     * An instance without live rooms tells nobody (#1908): its pages say nothing about a room
     */
    public function broadcastWhen(): bool
    {
        return Features::exists(KnowiiFeature::Rooms);
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['event_cuid' => $this->eventCuid];
    }

    /**
     * On the queue that the worker reads first: it goes before the jobs that wait
     */
    public function broadcastQueue(): string
    {
        return Constants::QUEUE_BROADCASTS;
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(strtr(Constants::WS_CHANNEL_EVENT_ROOM, [
            Constants::WS_CHANNEL_EVENT_ROOM_PARAM_COMMUNITY_CUID => $this->communityCuid,
            Constants::WS_CHANNEL_EVENT_ROOM_PARAM_EVENT_CUID => $this->eventCuid,
        ]))];
    }
}
