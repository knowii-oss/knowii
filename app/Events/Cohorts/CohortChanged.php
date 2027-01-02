<?php

namespace App\Events\Cohorts;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Support\Features;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A cohort that only its own people know of changed (#2063, ADR 0108): its days, its state, its hosts, or who is in it. It goes to the private
 * channel (`user.{cuid}`) of each of them, never to the channel of the community. Identifiers only: a page reads again what its person may see.
 *
 * WARNING: the name and the payload are aligned with use-socket.ts (libs/common)
 */
class CohortChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public const string NAME = 'cohort.changed';

    /**
     * @param  list<string>  $userCuids  At most Constants::WS_MAX_CHANNELS_PER_EVENT (CohortPeople::tell)
     */
    public function __construct(
        public readonly array $userCuids,
        public readonly string $communityCuid,
        public readonly string $programCuid,
        public readonly string $cohortCuid,
    ) {}

    public function broadcastWhen(): bool
    {
        return Features::exists(KnowiiFeature::Cohorts);
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['community_cuid' => $this->communityCuid, 'program_cuid' => $this->programCuid, 'cohort_cuid' => $this->cohortCuid];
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
