<?php

namespace App\Support;

use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * What the clock changes in the access of the members (#1452, ADR 0088). AccessGroupMemberships writes it; this class runs it
 * and tells the open pages.
 *
 * settle() runs each minute, so an access ends at most about a minute after its time. The readers read the row of the person
 * and no date: nobody else has to know the clock. A run that comes late does the work of the runs that did not come, with the
 * dates of the reasons, and a second run finds nothing to do.
 */
final class AccessDates
{
    /** The people and groups of one transaction */
    public const int CHUNK = 500;

    private const int COMPARE_CHUNK = 1000;

    /** The differences that one log line names */
    private const int NAMED = 20;

    /**
     * End the reasons whose end passed and open the ones whose start came. The news of a batch go out after its commit: once
     * for each community, and the live connections of the people who went out end.
     *
     * @return array{ended: int, started: int, out: int, in: int}
     */
    public static function settle(int $chunk = self::CHUNK): array
    {
        $result = ['ended' => 0, 'started' => 0, 'out' => 0, 'in' => 0];
        do {
            $batch = AccessGroupMemberships::settleEnds($chunk);
            self::tell($batch['out']);
            LiveConnections::endForIds(array_values(array_unique(array_column($batch['out'], 'user_id'))));
            $result['ended'] += $batch['pairs'];
            $result['out'] += count($batch['out']);
        } while ($batch['pairs'] === $chunk);

        do {
            $batch = AccessGroupMemberships::settleStarts($chunk);
            self::tell($batch['in']);
            $result['started'] += $batch['reasons'];
            $result['in'] += count($batch['in']);
        } while ($batch['reasons'] === $chunk);

        if (array_sum($result) > 0) {
            Log::info('Access dates settled', $result);
        }

        return $result;
    }

    /**
     * Compare the rows with the reasons, and make the row of each difference again. There is no difference when every change
     * went through AccessGroupMemberships: one in the log is an error to look at.
     *
     * @return array{in: int, out: int}
     */
    public static function compare(): array
    {
        self::settle();
        $in = [];
        $out = [];
        $different = iterator_to_array(AccessGroupMemberships::differences(self::COMPARE_CHUNK), false);
        if ($different !== []) {
            // A start or an end that came since the first line is no error
            self::settle();
        }
        foreach ($different as $pair) {
            match (AccessGroupMemberships::repair($pair['community_id'], $pair['access_group_id'], $pair['user_id'])) {
                AccessGroupMemberships::ADDED => $in[] = $pair,
                AccessGroupMemberships::REMOVED => $out[] = $pair,
                // Another change of the same moment made it right
                default => null,
            };
        }

        if ($in !== [] || $out !== []) {
            self::tell([...$in, ...$out]);
            LiveConnections::endForIds(array_values(array_unique(array_column($out, 'user_id'))));
            Log::error('Access that did not match its reasons was repaired', ['came_in' => self::named($in), 'went_out' => self::named($out), 'count' => count($in) + count($out)]);
        }

        return ['in' => count($in), 'out' => count($out)];
    }

    /**
     * @param  list<array{community_id: int, user_id: int, access_group_id?: int}>  $people
     */
    private static function tell(array $people): void
    {
        $communityIds = array_values(array_unique(array_column($people, 'community_id')));
        if ($communityIds === []) {
            return;
        }
        foreach (Community::query()->whereIn('id', $communityIds)->orderBy('id')->get(['id', 'cuid']) as $community) {
            AccessGroupsChanged::dispatch($community->cuid);
            SpaceTreeChanged::dispatch($community->cuid);
        }
    }

    /**
     * The first ones, by their cuids
     *
     * @param  list<array{community_id: int, access_group_id: int, user_id: int}>  $pairs
     * @return list<array{group: ?string, member: ?string}>
     */
    private static function named(array $pairs): array
    {
        $named = array_slice($pairs, 0, self::NAMED);
        $groups = AccessGroup::query()->whereKey(array_column($named, 'access_group_id'))->get(['id', 'cuid']);
        $members = User::query()->whereKey(array_column($named, 'user_id'))->get(['id', 'cuid']);

        return array_map(static fn (array $pair): array => ['group' => $groups->find($pair['access_group_id'])?->cuid, 'member' => $members->find($pair['user_id'])?->cuid], $named);
    }
}
