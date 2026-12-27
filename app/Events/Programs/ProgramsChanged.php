<?php

namespace App\Events\Programs;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Models\Community;
use App\Models\Program;
use App\Support\Features;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * The programs that the members of a community see changed (#1862): one was published, changed or deleted.
 *
 * The payload names the community only: the open pages load the programs again, and the server gives each person what that
 * person sees. A change of a draft is for the people who write the programs, so it sends nothing.
 */
class ProgramsChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly string $communityCuid) {}

    public static function for(Community $community): self
    {
        return new self($community->cuid);
    }

    /**
     * After a change of this program: nothing for a draft
     */
    public static function announce(Program $program): void
    {
        if (! $program->isDraft()) {
            self::dispatch($program->community->cuid);
        }
    }

    /**
     * An instance without programs tells nobody (#1908), also after a change of something else, as the delete of an access group
     */
    public function broadcastWhen(): bool
    {
        return Features::exists(KnowiiFeature::Programs);
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return [
            'community_cuid' => $this->communityCuid,
        ];
    }

    public function broadcastAs(): string
    {
        return 'community.programs.changed';
    }

    /**
     * @return array<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(Str::of(Constants::WS_CHANNEL_COMMUNITY)->replace(Constants::WS_CHANNEL_COMMUNITY_PARAM_COMMUNITY_CUID, $this->communityCuid)->toString()),
        ];
    }
}
