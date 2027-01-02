<?php

namespace App\Events\Events;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Jobs\Middleware\DropWhatFails;
use App\Models\Event;
use App\Support\Features;
use App\Traits\LeavesOutTheSender;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The small groups of a live session changed (#2048, ADR 0106): its pages read the room again. It goes to the channel of each person
 * (`user.{cuid}`) who is in the session or whom the round expects, and not to the one of the room: a page that left the session still hears
 * that. It names no person and no group. Without live rooms it is not sent. No page listens yet: the screens add it to use-socket.ts.
 */
class RoomGroupsChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use InteractsWithSockets, LeavesOutTheSender;

    public const string NAME = 'session.groups.changed';

    /** @param  list<string>  $userCuids */
    public function __construct(public readonly array $userCuids, public readonly string $communityCuid, public readonly string $eventCuid) {}

    /** @param  list<string>  $userCuids */
    public static function of(Event $event, array $userCuids): self
    {
        return (new self($userCuids, $event->community->cuid, $event->cuid))->leaveOutTheSender();
    }

    public function broadcastWhen(): bool
    {
        return Features::exists(KnowiiFeature::Rooms);
    }

    /** @return array<string, string> */
    public function broadcastWith(): array
    {
        return ['community_cuid' => $this->communityCuid, 'event_cuid' => $this->eventCuid];
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    public function broadcastQueue(): string
    {
        return Constants::QUEUE_BROADCASTS;
    }

    /** @return list<object> No failed job keeps who was in the session */
    public function middleware(): array
    {
        return [new DropWhatFails];
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(static fn (string $cuid): PrivateChannel => new PrivateChannel(str_replace(Constants::WS_CHANNEL_USER_PARAM_USER_CUID, $cuid, Constants::WS_CHANNEL_USER)), $this->userCuids);
    }
}
