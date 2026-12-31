<?php

namespace App\Events\Communities;

use App\Constants;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The question about a new owner of a community came, got its answer or ended (#1910, ADR 0035). Each of its two people hears it on their
 * own channel (`user.{cuid}`), and nobody else: only they may know that there is a question. The open page reads it again.
 */
class OwnershipOfferChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public const string NAME = 'ownership_offer.changed';

    public function __construct(
        public readonly string $userCuid,
        public readonly string $communityCuid,
    ) {}

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['community_cuid' => $this->communityCuid];
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    public function broadcastQueue(): string
    {
        return Constants::QUEUE_BROADCASTS;
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(str_replace(Constants::WS_CHANNEL_USER_PARAM_USER_CUID, $this->userCuid, Constants::WS_CHANNEL_USER))];
    }
}
