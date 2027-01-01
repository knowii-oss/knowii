<?php

namespace App\Events\Events;

use App\Constants;
use App\Models\Event;
use App\Models\User;
use App\Support\EventTeam;
use App\Traits\LeavesOutTheSender;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The replay of an event changed, and what the members read did not (#1936, ADR 0096): a replay that is not published was added,
 * changed or removed. The open pages of the people who run the event read it again.
 *
 * It goes to the private channel (`user.{cuid}`) of each person who may manage the replay now (EventPolicy::manageReplay), never to
 * the channel of the space or of the community: a member does not learn that a replay waits. Whoever went out of a film that only the team
 * had gets it too when that film is gone (#1941). Identifiers only. A change that the
 * members read goes on the channel of the space, for everybody (SpaceContentChanged).
 *
 * WARNING: the name and the payload are aligned with use-socket.ts (libs/common)
 */
class ReplayChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, LeavesOutTheSender;

    public const string NAME = 'event.replay.changed';

    /**
     * @param  list<string>  $userCuids  The people who may manage the replay, and who went out of it
     */
    public function __construct(
        public readonly array $userCuids,
        public readonly string $communityCuid,
        public readonly string $eventCuid,
    ) {}

    /**
     * @param  list<int>  $out  Who went out of a film that is gone now
     */
    public static function for(Event $event, array $out = []): self
    {
        $cuids = EventTeam::of($event)->merge($out === [] ? [] : User::query()->whereKey($out)->get())->map(static fn (User $user): string => $user->cuid)->unique()->all();

        return (new self(array_values($cuids), $event->community->cuid, $event->cuid))->leaveOutTheSender();
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['community_cuid' => $this->communityCuid, 'event_cuid' => $this->eventCuid];
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    /**
     * The queue of the live updates: the worker reads it first (ADR 0042)
     */
    public function broadcastQueue(): string
    {
        return Constants::QUEUE_BROADCASTS;
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return array_map(
            static fn (string $userCuid): PrivateChannel => new PrivateChannel(str_replace(Constants::WS_CHANNEL_USER_PARAM_USER_CUID, $userCuid, Constants::WS_CHANNEL_USER)),
            $this->userCuids,
        );
    }
}
