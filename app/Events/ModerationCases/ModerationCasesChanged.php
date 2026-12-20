<?php

namespace App\Events\ModerationCases;

use App\Constants;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Support\ModerationCases;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The queue of the team of a community changed (#1394, slice R2a of the reports design, section 8.3): a case opened, a
 * new person reported on it, a report was withdrawn (the case can go with it), or cases closed because their item went.
 * The decision (slice R2b) sends it too. The count and the open list of the queue load again through the API, which reads
 * the rule of each case at that moment.
 *
 * It goes to the private channel (`user.{cuid}`) of each person who may decide on the cases, read when the event is made
 * (before a withdrawn case goes), never to a channel of the community or of a space: the members do not learn that a case
 * exists. Identifiers only: the cuid of the community.
 */
class ModerationCasesChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public const string NAME = 'moderation_cases.changed';

    /**
     * @param  list<string>  $userCuids  The people who may decide on the cases
     */
    public function __construct(
        public readonly array $userCuids,
        public readonly string $communityCuid,
    ) {}

    /**
     * The event for the people who may decide now on at least one of these cases of the community, or null when nobody
     * may. The cases must still exist: a withdraw reads them before the last report takes the case with it.
     *
     * @param  iterable<ModerationCase>  $cases
     */
    public static function forCases(Community $community, iterable $cases): ?self
    {
        $ids = [];
        foreach ($cases as $case) {
            $ids[] = $case->id;
        }

        return self::forCaseIds($community, $ids);
    }

    /**
     * The same, from the ids of the cases
     *
     * @param  list<int>  $caseIds
     */
    public static function forCaseIds(Community $community, array $caseIds): ?self
    {
        $cuids = $caseIds === [] ? [] : ModerationCases::deciderCuidsByCommunity($caseIds)[$community->cuid] ?? [];

        return $cuids === [] ? null : new self($cuids, $community->cuid);
    }

    /**
     * One event for each community of these cases, to the people who may decide now on at least one of its cases: the
     * nightly close. The people are read in a fixed number of queries, whatever the number of communities.
     *
     * @param  list<int>  $caseIds
     * @return list<self>
     */
    public static function forCasesOfAnyCommunity(array $caseIds): array
    {
        $events = [];
        foreach ($caseIds === [] ? [] : ModerationCases::deciderCuidsByCommunity($caseIds) as $communityCuid => $userCuids) {
            $events[] = new self($userCuids, $communityCuid);
        }

        return $events;
    }

    /**
     * @param  iterable<ModerationCase>  $cases
     */
    public static function dispatchFor(Community $community, iterable $cases): void
    {
        $event = self::forCases($community, $cases);
        if ($event !== null) {
            event($event);
        }
    }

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
