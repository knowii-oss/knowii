<?php

namespace App\Events\Events;

use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Event;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Traits\LeavesOutTheSender;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Gate;

/**
 * The replay of an event changed, and what the members read did not (#1936, ADR 0096): a replay that is not published was added,
 * changed or removed. The open pages of the people who run the event read it again.
 *
 * It goes to the private channel (`user.{cuid}`) of each person who may manage the replay now (EventPolicy::manageReplay), never to
 * the channel of the space or of the community: a member does not learn that a replay waits. Identifiers only. A change that the
 * members read goes on the channel of the space, for everybody (SpaceContentChanged).
 *
 * WARNING: the name and the payload are aligned with use-socket.ts (libs/common)
 */
class ReplayChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, LeavesOutTheSender;

    public const string NAME = 'event.replay.changed';

    /**
     * @param  list<string>  $userCuids  The people who may manage the replay
     */
    public function __construct(
        public readonly array $userCuids,
        public readonly string $communityCuid,
        public readonly string $eventCuid,
    ) {}

    /**
     * The policy decides on each of the people who can have the right: the owner, the admins and the host. What it reads of them
     * is loaded for all of them at once: the number of queries does not grow with the admins
     */
    public static function for(Event $event): self
    {
        $community = $event->community;
        $people = $community->users()->wherePivot('role', KnowiiCommunityMemberRole::Admin->value)->get()->push($community->owner);
        if ($event->host !== null) {
            $people->push($event->host);
        }
        $people->loadMissing(['communities', 'accessGroups']);
        $ids = array_values($people->map(static fn (User $user): int => $user->id)->unique()->all());
        $cuids = CommunityRoles::withKnownAdmins($community, $ids, static fn (): array => $people
            ->filter(static fn (User $user): bool => Gate::forUser($user)->allows('manageReplay', $event))
            ->map(static fn (User $user): string => $user->cuid)
            ->unique()->all());

        return (new self(array_values($cuids), $community->cuid, $event->cuid))->leaveOutTheSender();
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
