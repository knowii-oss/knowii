<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What other parts of the application may ask about the moderation cases (#1394, ADR 0081)
 */
final class ModerationCases
{
    /**
     * The cases that one query of deciderCuidsByCommunity() or of awaitedDeciders() names at most
     */
    private const int CASES_PER_QUERY = 500;

    /**
     * The rank of a person of a case in its community, as CommunityRoles::rankOfUser() gives it: the owner the highest, then
     * the role of their membership (one "when" for each role of KnowiiCommunityMemberRole), 0 for a deleted account, a person
     * who is not a member or nobody. The ranks and the roles are bound (rankBindings()). AUTHOR_RANK_SQL is the author of
     * the case, HOST_RANK_SQL the host of today of its event.
     */
    private const string AUTHOR_RANK_SQL = '(case when moderation_cases.author_id is null then 0'
        .' when moderation_cases.author_id = communities.owner_id then ?::int'
        .' else coalesce((select case author_member.role when ? then ?::int when ? then ?::int when ? then ?::int end'
        .' from community_members as author_member'
        .' where author_member.community_id = moderation_cases.community_id and author_member.user_id = moderation_cases.author_id'
        .' limit 1), 0) end)';

    private const string HOST_RANK_SQL = '(case when events.host_id is null then 0'
        .' when events.host_id = communities.owner_id then ?::int'
        .' else coalesce((select case host_member.role when ? then ?::int when ? then ?::int when ? then ?::int end'
        .' from community_members as host_member'
        .' where host_member.community_id = moderation_cases.community_id and host_member.user_id = events.host_id'
        .' limit 1), 0) end)';

    /**
     * The queue of the team as the person reads it (slice R2a): the cases of the community that they may decide on, with
     * what a line shows. `open` (the default): the open cases, oldest first. `closed`: the decided cases and the cases that
     * closed without a decision, the latest close first. The API and the page of the queue read the same list.
     *
     * @return Builder<ModerationCase>
     */
    public static function queue(User $user, Community $community, ?string $status, ?string $itemKind = null): Builder
    {
        $query = ModerationCase::query()->decidableBy($user, $community)
            ->with(['author', 'space', 'decider', 'reports:id,moderation_case_id,reason'])
            ->withCount('reports');
        if ($status === 'closed') {
            $query->where('status', '!=', KnowiiModerationCaseStatus::Open->value)->orderByDesc('closed_at')->orderByDesc('id');
        } else {
            $query->where('status', KnowiiModerationCaseStatus::Open->value)->orderBy('created_at')->orderBy('id');
        }
        if ($itemKind !== null) {
            $query->where('item_kind', $itemKind);
        }

        return $query;
    }

    /**
     * The person may remove the author of the case from the community (the box "Also remove <name> from the community"):
     * the right "manage members", a rank above the author, and an author who is still a member. DecideModerationCase checks
     * the same before it changes anything. A token also needs `communities:write`, the ability of the removal of a member.
     */
    public static function mayRemoveAuthor(User $user, ModerationCase $case): bool
    {
        $community = $case->community;
        $author = $case->author;
        $membership = $author !== null ? $community->getMemberById($author->id) : null;

        return $membership !== null
            && InvitationGrants::tokenAllows($user, 'communities:write')
            && Gate::forUser($user)->allows('removeCommunityMember', $community)
            && CommunityRoles::canActOn($user, $community, $membership->role);
    }

    /**
     * The oldest open case of the community that the person may decide on, other than the given one: "Next open report"
     */
    public static function nextOpenCase(User $user, ModerationCase $case): ?string
    {
        $cuid = ModerationCase::query()->decidableBy($user, $case->community)
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->whereKeyNot($case->id)
            ->orderBy('created_at')->orderBy('id')
            ->value('cuid');

        return is_string($cuid) ? $cuid : null;
    }

    /**
     * The number of open cases of the community that the person may decide on: the number of the community menu
     */
    public static function openCount(User $user, Community $community): int
    {
        return ModerationCase::query()->decidableBy($user, $community)->where('status', KnowiiModerationCaseStatus::Open->value)->count();
    }

    /**
     * Whether an item is under an open report: the mail layer holds the mails about it while a case is open (the
     * notification design, rules 6.2 point 5 and 6.8 point 8). It changes nothing on the screens.
     */
    public static function hasOpenCase(Community $community, KnowiiReportItemKind $kind, string $itemCuid): bool
    {
        return ModerationCase::query()
            ->where('community_id', $community->id)
            ->where('item_kind', $kind->value)
            ->where('item_cuid', $itemCuid)
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->exists();
    }

    /**
     * The items, among the given ones, that are under an open report, with one query: the same question as hasOpenCase() for a
     * mail that holds several items (#1393). The keys are the ones of itemKey()
     *
     * @param  list<Post|Comment|ChatMessage|CommunityResource|Event>  $items
     * @return array<string, true>
     */
    public static function openAmong(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $ids[self::itemColumn($item)][$item->id] = $item->id;
        }
        if ($ids === []) {
            return [];
        }

        $cases = ModerationCase::query()
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->where(static function (Builder $query) use ($ids): void {
                foreach ($ids as $column => $ofColumn) {
                    $query->orWhereIn($column, $ofColumn);
                }
            })
            ->get(['id', 'post_id', 'comment_id', 'chat_message_id', 'community_resource_id', 'event_id']);

        $open = [];
        foreach ($cases as $case) {
            foreach (array_keys($ids) as $column) {
                $id = $case->getAttribute($column);
                if (is_int($id)) {
                    $open[$column.':'.$id] = true;
                }
            }
        }

        return $open;
    }

    /**
     * The key of an item in the answer of openAmong()
     */
    public static function itemKey(Post|Comment|ChatMessage|CommunityResource|Event $item): string
    {
        return self::itemColumn($item).':'.$item->id;
    }

    /**
     * @return 'post_id'|'comment_id'|'chat_message_id'|'community_resource_id'|'event_id'
     */
    private static function itemColumn(Post|Comment|ChatMessage|CommunityResource|Event $item): string
    {
        return match (true) {
            $item instanceof Post => 'post_id',
            $item instanceof Comment => 'comment_id',
            $item instanceof ChatMessage => 'chat_message_id',
            $item instanceof CommunityResource => 'community_resource_id',
            $item instanceof Event => 'event_id',
        };
    }

    /**
     * "Removed by the team of <community>. See why" (7.1 point 3 of the reports design): sets on each marker of a page the
     * decision that removed the item, for its author only, with one query at most. The marker has no author: the case knows
     * it. A token also needs `reports:read`, the ability of the decisions about a person.
     *
     * @param  iterable<Post|Comment>  $items
     */
    public static function attachRemovals(?User $reader, iterable $items): void
    {
        $markers = ['post_id' => [], 'comment_id' => []];
        foreach ($items as $item) {
            if ($item->isDeleted()) {
                $markers[$item instanceof Post ? 'post_id' : 'comment_id'][$item->id][] = $item;
            }
        }
        if ($reader === null || ($markers['post_id'] === [] && $markers['comment_id'] === []) || ! InvitationGrants::tokenAllows($reader, 'reports:read')) {
            return;
        }

        $cases = ModerationCase::query()->decisionsAbout($reader)
            ->where('content_action', '!=', KnowiiModerationContentAction::Kept->value)
            ->where(static fn (Builder $item) => $item->whereIn('post_id', array_keys($markers['post_id']))->orWhereIn('comment_id', array_keys($markers['comment_id'])))
            ->get(['id', 'cuid', 'post_id', 'comment_id']);
        foreach ($cases as $case) {
            $removed = $case->post_id !== null ? $markers['post_id'][$case->post_id] ?? [] : $markers['comment_id'][$case->comment_id ?? 0] ?? [];
            foreach ($removed as $marker) {
                $marker->removalCaseCuid = $case->cuid;
            }
        }
    }

    /**
     * The people who may decide on the case now (slice R2a of the reports design): the owner, the admins and, when the
     * community gives them "delete content", the moderators, each through ModerationCasePolicy::view (the rank of the
     * author and the space of the item). ModerationCaseAccessTest reads it as the reference of deciderCuidsByCommunity().
     *
     * @return list<User>
     */
    public static function decidersOf(ModerationCase $case): array
    {
        return array_values(self::teamOf($case->community)->filter(static fn (User $user): bool => Gate::forUser($user)->allows('view', $case))->all());
    }

    /**
     * The people who may decide now on at least one of these cases, by community: the cuid of each community, with the
     * cuids of its people, the owner first, then the admins, then the moderators. Every live update of the queue reads it.
     * It is one query for each part of 500 cases, whatever the number of communities and the size of their teams: the rule
     * of ModerationCasePolicy::view written for the database, with the person as a column. The cases must still exist.
     * ModerationCaseAccessTest holds it together with the policy.
     *
     * @param  list<int>  $caseIds
     * @return array<string, list<string>>
     */
    public static function deciderCuidsByCommunity(array $caseIds): array
    {
        $byCommunity = [];
        foreach (array_chunk($caseIds, self::CASES_PER_QUERY) as $part) {
            $rows = self::decidersQuery($part)
                ->groupBy('communities.cuid', 'users.cuid')
                ->selectRaw('communities.cuid as community_cuid, users.cuid as user_cuid, max(deciders.decider_rank) as decider_rank, min(users.id) as user_id')
                ->orderBy('community_cuid')
                ->orderByDesc('decider_rank')
                ->orderBy('user_id')
                ->get();
            foreach ($rows as $row) {
                /** @var object{community_cuid: string, user_cuid: string} $row */
                $byCommunity[$row->community_cuid][$row->user_cuid] = true;
            }
        }

        return array_map(static fn (array $users): array => array_keys($users), $byCommunity);
    }

    /**
     * The people whom an open case waits for (#1480), by the id of the case, the owner first: the ones who may decide on it
     * now, except for a person who is the only one who reported the item. It is the whole rule of the line about a new report
     * (KnowiiNotificationKind::ReportNew), when it is written and each time it is read. One query for each part of 500 cases.
     *
     * @param  list<int>  $caseIds
     * @param  ?list<int>  $userIds  only these people; null: everyone
     * @return array<int, list<int>>
     */
    public static function awaitedDeciders(array $caseIds, ?array $userIds = null): array
    {
        $awaited = [];
        foreach (array_chunk($caseIds, self::CASES_PER_QUERY) as $part) {
            $rows = self::decidersQuery($part)
                ->where('moderation_cases.status', KnowiiModerationCaseStatus::Open->value)
                ->when($userIds !== null, static fn (QueryBuilder $query) => $query->whereIn('deciders.user_id', $userIds ?? []))
                // The report of a deleted account has no reporter: it is the report of another person
                ->whereExists(static fn (QueryBuilder $others) => $others->from('reports')
                    ->whereColumn('reports.moderation_case_id', 'moderation_cases.id')
                    ->whereNull('reports.withdrawn_at')
                    ->where(static fn (QueryBuilder $reporter) => $reporter->whereNull('reports.reporter_id')->orWhereColumn('reports.reporter_id', '!=', 'deciders.user_id')))
                ->select(['moderation_cases.id as case_id', 'deciders.user_id'])
                ->orderBy('moderation_cases.id')
                ->orderByDesc('deciders.decider_rank')
                ->orderBy('deciders.user_id')
                ->get();
            foreach ($rows as $row) {
                /** @var object{case_id: int, user_id: int} $row */
                $awaited[$row->case_id][] = $row->user_id;
            }
        }

        return $awaited;
    }

    /**
     * The cases, each with the people of the team who hold "delete content" (the owner, the admins,
     * the moderators when the community gives them the right), who rank above the author of a case and above the host of
     * today of its event, and who read its space (the owner and the admins read every space; a profile and a direct message
     * have none)
     *
     * @param  list<int>  $caseIds
     */
    private static function decidersQuery(array $caseIds): QueryBuilder
    {
        $communities = DB::table('moderation_cases')->select('community_id')->whereIn('id', $caseIds);
        $ownerRank = CommunityRoles::rankOf(null);
        $adminRank = CommunityRoles::rankOf(KnowiiCommunityMemberRole::Admin);
        $moderatorRank = CommunityRoles::rankOf(KnowiiCommunityMemberRole::Moderator);
        // A community that never set the right holds the default
        $deleteContent = KnowiiModeratorPermission::DeleteContent->value;
        $byDefault = KnowiiModeratorPermission::defaults()[$deleteContent] ? 'true' : 'false';

        $owners = DB::table('communities')
            ->selectRaw('communities.id as community_id, communities.owner_id as user_id, ?::int as decider_rank', [$ownerRank])
            ->whereIn('communities.id', $communities);
        $team = DB::table('community_members')
            ->join('communities', 'communities.id', '=', 'community_members.community_id')
            ->selectRaw('community_members.community_id, community_members.user_id, case when community_members.role = ? then ?::int else ?::int end as decider_rank', [KnowiiCommunityMemberRole::Admin->value, $adminRank, $moderatorRank])
            ->whereIn('community_members.community_id', $communities)
            // The owner counts once, as the owner
            ->whereColumn('community_members.user_id', '!=', 'communities.owner_id')
            ->where(static function (QueryBuilder $allowed) use ($deleteContent, $byDefault): void {
                $allowed->where('community_members.role', KnowiiCommunityMemberRole::Admin->value)
                    ->orWhere(static function (QueryBuilder $moderator) use ($deleteContent, $byDefault): void {
                        $moderator->where('community_members.role', KnowiiCommunityMemberRole::Moderator->value)
                            ->whereRaw('coalesce((communities.moderator_permissions->>?)::boolean, ?::boolean)', [$deleteContent, $byDefault]);
                    });
            });

        return DB::table('moderation_cases')
            ->join('communities', 'communities.id', '=', 'moderation_cases.community_id')
            ->joinSub($owners->unionAll($team), 'deciders', 'deciders.community_id', '=', 'moderation_cases.community_id')
            ->join('users', 'users.id', '=', 'deciders.user_id')
            ->leftJoin('events', 'events.id', '=', 'moderation_cases.event_id')
            ->whereIn('moderation_cases.id', $caseIds)
            ->whereRaw(self::AUTHOR_RANK_SQL.' < deciders.decider_rank', self::rankBindings())
            ->whereRaw(self::HOST_RANK_SQL.' < deciders.decider_rank', self::rankBindings())
            ->where(static function (QueryBuilder $space) use ($adminRank): void {
                $space->where('deciders.decider_rank', '>=', $adminRank)
                    ->orWhere(static fn (QueryBuilder $none) => $none->whereNull('moderation_cases.space_id')->whereIn('moderation_cases.item_kind', KnowiiReportItemKind::withoutSpace()))
                    ->orWhereExists(SpaceReaders::exists('moderation_cases.space_id', 'deciders.user_id'));
            });
    }

    /**
     * The bindings of AUTHOR_RANK_SQL and of HOST_RANK_SQL: the rank of the owner, then each role with its rank
     * (CommunityRoles::rankOf())
     *
     * @return list<int|string>
     */
    private static function rankBindings(): array
    {
        $bindings = [CommunityRoles::rankOf(null)];
        foreach (KnowiiCommunityMemberRole::cases() as $role) {
            $bindings[] = $role->value;
            $bindings[] = CommunityRoles::rankOf($role);
        }

        return $bindings;
    }

    /**
     * The people of the team who may hold "delete content": the owner, the admins and, when the community gives them the
     * right, the moderators. Each one still passes the rule of a case or not.
     *
     * @return Collection<int, User>
     */
    private static function teamOf(Community $community): Collection
    {
        $roles = [KnowiiCommunityMemberRole::Admin->value];
        if ($community->moderatorsCan(KnowiiModeratorPermission::DeleteContent)) {
            $roles[] = KnowiiCommunityMemberRole::Moderator->value;
        }

        // The rule reads the communities and the access groups of each person
        return $community->users()->wherePivotIn('role', $roles)->with(['communities', 'accessGroups'])->orderBy('users.id')->get()
            ->prepend($community->owner)
            ->unique('id')
            ->values();
    }
}
