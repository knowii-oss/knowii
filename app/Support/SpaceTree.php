<?php

namespace App\Support;

use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\SpaceVisit;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * The space groups and spaces of a community, in order. Two lists (#1421, ADR 0082):
 *
 * - `for()`: the spaces that the user reads (`SpacePolicy::view`). Every reader of "the spaces I read" uses it: the
 *   recent resources and the next events of the home, the notification levels, the public tree.
 * - `forNavigation()`: the same spaces plus the spaces that the user sees locked (`SpacePolicy::viewLocked`), serialized.
 *   Only the navigation uses it; a test lists its callers.
 *
 * @phpstan-type NavigationValue scalar|null|array<array-key, scalar|null|array<array-key, scalar|null|array<array-key, scalar|null|array<array-key, scalar|null>>>>
 */
final class SpaceTree
{
    /**
     * The transient attribute that marks a space that the reader sees locked. Only `SpaceGroupResource` reads it
     */
    public const string LOCKED_MARKER = 'navigation_locked';

    /**
     * The spaces that the user reads, in their groups
     *
     * @return Collection<int, SpaceGroup>
     */
    public static function for(Community $community, ?User $user): Collection
    {
        return self::build($community, $user, false);
    }

    /**
     * The navigation (#1421, ADR 0082): the spaces that the user reads, with their dots and counts, and in their place in
     * the order of the managers the spaces that the user sees locked, as their locked shape only. A space group that holds
     * only locked spaces shows; one whose spaces are all hidden from the member does not. The answer is serialized, never
     * models, so that no reader of spaces can take it as its input.
     *
     * @return list<array<string, NavigationValue>>
     */
    public static function forNavigation(Community $community, ?User $user, Request $request): array
    {
        $groups = self::build($community, $user, true);

        $data = json_decode(json_encode($groups->toResourceCollection()->resolve($request), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! array_is_list($data)) {
            throw new LogicException('The navigation must serialize to a list');
        }

        /** @var list<array<string, NavigationValue>> $data */
        return $data;
    }

    /**
     * @return Collection<int, SpaceGroup>
     */
    private static function build(Community $community, ?User $user, bool $withLocked): Collection
    {
        if ($user === null) {
            return self::buildFor($community, null, $withLocked);
        }

        // The policies ask whether the user is an admin for each space: the answer is read once for the whole tree
        return CommunityRoles::withKnownAdmins($community, [$user->id], static fn (): Collection => self::buildFor($community, $user, $withLocked));
    }

    /**
     * @return Collection<int, SpaceGroup>
     */
    private static function buildFor(Community $community, ?User $user, bool $withLocked): Collection
    {
        $canManage = $user !== null && Gate::forUser($user)->check('manageSpaces', $community);
        $member = $user !== null && $user->belongsToCommunity($community);

        $groups = $community->spaceGroups()->with(['accessGroups', 'spaces.accessGroups'])->get();

        /** @var array<int, Collection<int, Space>> $allSpaces the spaces of each group, in the order of the managers */
        $allSpaces = [];
        /** @var array<int, true> $shown the ids of the spaces that the user reads or sees locked */
        $shown = [];

        foreach ($groups as $group) {
            // SpaceGroupResource asks who manages the spaces of the community: no query for it
            $group->setRelation('community', $community);
            $allSpaces[$group->id] = $group->spaces;
            $readable = [];

            foreach ($group->spaces as $space) {
                // Avoid a query per space in the policy
                $space->setRelation('community', $community);
                $space->setRelation('spaceGroup', $group);

                if (Gate::forUser($user)->check('view', $space)) {
                    $readable[] = $space;
                    $shown[$space->id] = true;
                } elseif ($withLocked && $member && self::showsLocked($user, $space)) {
                    $space->setAttribute(self::LOCKED_MARKER, true);
                    $shown[$space->id] = true;
                }
            }

            $group->setRelation('spaces', new Collection($readable));
        }

        // The free previews of each space, for the people who manage them (#1881)
        if ($canManage) {
            PreviewAccess::loadCounts(new Collection($groups->flatMap(static fn (SpaceGroup $group) => $group->spaces)->all()));
        }

        // The dots and the counts: on the readable spaces only, before the locked ones come in, so that no level or count of
        // a locked space is read for nothing. LockedSpaceResource is the guard of the answer: it never sends these fields
        if ($member) {
            self::countUnreadMessages($groups, $user);
            self::markNewContent($groups, $community, $user);
        }

        if ($withLocked) {
            foreach ($groups as $group) {
                $group->setRelation('spaces', $allSpaces[$group->id]->filter(static fn (Space $space): bool => isset($shown[$space->id]))->values());
            }
        }

        // Members do not need empty groups. Managers see them, to fill them.
        return $canManage ? $groups : $groups->filter(fn (SpaceGroup $group) => $group->spaces->isNotEmpty())->values();
    }

    /**
     * Whether the member sees the space locked: `SpacePolicy::viewLocked` decides. The switch of the loaded row only
     * saves the call of the policy for the spaces that their managers do not show locked
     */
    private static function showsLocked(User $user, Space $space): bool
    {
        return $space->show_locked && Gate::forUser($user)->check('viewLocked', $space);
    }

    /**
     * The dot of a space (#1476, ADR 0048, design 5.2.3): `has_new` is true when content was added after the later of the
     * last visit of the member and the day they joined, the level that applies is not "Muted", and the space is not a chat
     * space (its cursor is `chat_reads`) nor a link space. `notification_level` is the level that applies (a link space
     * has none). Three queries for the whole tree, whatever the number of spaces. Known limits (ADR 0048): content that was
     * deleted, or that a blocked author wrote, can leave a dot until the next visit.
     *
     * @param  Collection<int, SpaceGroup>  $groups
     */
    private static function markNewContent(Collection $groups, Community $community, User $user): void
    {
        $spaces = $groups->flatMap(fn (SpaceGroup $group) => $group->spaces);
        if ($spaces->isEmpty()) {
            return;
        }

        $ids = $spaces->map(fn (Space $space) => $space->id)->all();
        $visits = SpaceVisit::query()->where('user_id', $user->id)->whereIn('space_id', $ids)->get()->keyBy(fn (SpaceVisit $visit) => $visit->space_id);
        // The day the member joined: content from before it gives no dot (the owner is not in the pivot: the day of their join, or the community date)
        $joinedAt = DB::table('community_members')->where('community_id', $community->id)->where('user_id', $user->id)->value('created_at');
        $joined = is_string($joinedAt) ? Carbon::parse($joinedAt) : $community->owner_joined_at ?? $community->created_at;
        $levels = SpaceNotificationLevels::levelsForSpaces($user, $community, $spaces);

        foreach ($spaces as $space) {
            if ($space->type === KnowiiSpaceType::Link) {
                $space->setAttribute('has_new', false);

                continue;
            }

            $level = $levels[$space->id];
            $since = $visits->get($space->id)?->visited_at;
            if ($since === null || $since->lt($joined)) {
                $since = $joined;
            }
            $last = $space->last_content_at;

            $space->setAttribute('notification_level', $level->value);
            $space->setAttribute('has_new', $space->type !== KnowiiSpaceType::Chat && $level !== KnowiiSpaceNotificationLevel::None && $last !== null && $last->gt($since));
        }
    }

    /**
     * The first-level messages of each chat space after the last one the member read, without their own (#1185).
     * One query for the whole tree.
     *
     * @param  Collection<int, SpaceGroup>  $groups
     */
    private static function countUnreadMessages(Collection $groups, User $user): void
    {
        $chatSpaces = $groups->flatMap(fn (SpaceGroup $group) => $group->spaces)->filter(fn (Space $space) => $space->type === KnowiiSpaceType::Chat);
        if ($chatSpaces->isEmpty()) {
            return;
        }

        $counts = DB::table('chat_messages as m')
            ->leftJoin('chat_reads as r', fn (JoinClause $join) => $join->on('r.space_id', '=', 'm.space_id')->where('r.user_id', '=', $user->id))
            ->whereIn('m.space_id', $chatSpaces->map(fn (Space $space) => $space->id)->all())
            ->whereNull('m.parent_id')
            ->whereNull('m.deleted_at')
            ->where(fn (Builder $query) => $query->whereNull('m.author_id')->orWhere('m.author_id', '<>', $user->id))
            ->whereRaw('m.id > COALESCE(r.last_read_message_id, 0)')
            ->groupBy('m.space_id')
            ->selectRaw('m.space_id, count(*) as unread')
            ->pluck('unread', 'space_id');

        foreach ($chatSpaces as $space) {
            $count = $counts[$space->id] ?? 0;
            $space->setAttribute('unread_count', is_numeric($count) ? (int) $count : 0);
        }
    }
}
