<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The comments of the lessons and of the pages that wait for an answer of the team (#1440, ADR 0097), for the people who manage
 * the pages of a space (`SpacePolicy::managePages`), and of these spaces only: spaces() is the one way in, for the list, for
 * the count and for the action.
 *
 * The team is the owner, the admins and the moderators of the community as they are now. A thread is a question when its first
 * comment is there and a person outside of the team wrote it. It waits when its last comment is by that same person, who still
 * has an account, when nobody said "No answer needed" since that comment, and when the comments of the page are on.
 */
final class LessonQuestions
{
    public const string WAITING = 'waiting';

    public const string ALL = 'all';

    // The last comment of the thread is by the person who started it, and who still has an account. `replies` is the join of threads()
    private const string AUTHOR_HAS_THE_LAST_WORD = '(comments.author_id is not null and (replies.last_id is null or replies.last_of_others_id is null or replies.last_id > replies.last_of_others_id))';

    private const string IS_SETTLED = '(comments.settled_at is not null and comments.settled_at >= greatest(comments.created_at, replies.last_at))';

    // The first comment of the author after the last one of somebody else: one more comment does not send the thread to the end
    private const string WAITS_SINCE = '(select min(w.id) from comments w where w.parent_id = comments.id and w.deleted_at is null and w.author_id = comments.author_id and w.id > replies.last_of_others_id)';

    private const string IS_ON = '(spaces.comments_enabled and not pages.comments_closed)';

    /**
     * The courses and the pages spaces whose pages the person manages, by id, in the order of the navigation. Nothing is read
     * for a person who is not of the team
     *
     * @return Collection<int, Space>
     */
    public static function spaces(User $user, Community $community): Collection
    {
        return CommunityRoles::withKnownReader($user, $community, static function () use ($user, $community): Collection {
            if (! CommunityRoles::isOwnerOrAdmin($user, $community) && ! CommunityRoles::has($user, $community, KnowiiCommunityMemberRole::Moderator)) {
                return new Collection;
            }

            $spaces = Space::query()->where('community_id', $community->id)
                ->whereIn('type', array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => $type->holdsPages()))
                ->with(['accessGroups', 'spaceGroup.accessGroups'])
                ->get()
                ->each(static fn (Space $space) => $space->setRelation('community', $community));

            return $spaces->filter(static fn (Space $space): bool => Gate::forUser($user)->allows('managePages', $space))
                ->sortBy([['spaceGroup.position', 'asc'], ['spaceGroup.id', 'asc'], ['position', 'asc'], ['id', 'asc']])
                ->keyBy('id');
        });
    }

    /**
     * The ones of these spaces where the comments are on, or where some are
     *
     * @param  Collection<int, Space>  $spaces
     * @return Collection<int, Space>
     */
    public static function withComments(Collection $spaces): Collection
    {
        $off = $spaces->reject(static fn (Space $space): bool => $space->comments_enabled)->modelKeys();
        $commented = $off === [] ? [] : Space::query()->whereKey($off)
            ->whereExists(static fn (QueryBuilder $query) => $query->from('comments')
                ->join('pages', 'pages.id', '=', 'comments.page_id')
                ->whereColumn('pages.space_id', 'spaces.id'))
            ->pluck('id')->all();

        return $spaces->filter(static fn (Space $space): bool => $space->comments_enabled || in_array($space->id, $commented, true));
    }

    /**
     * The number of the entry of the navigation: the threads that wait, in every space that the person manages. Null for a
     * person who gets no entry: they manage no space where the comments are on or where some are
     */
    public static function waitingCount(User $user, Community $community): ?int
    {
        // Its owner is its one member: nobody asks
        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            return null;
        }
        $spaces = self::withComments(self::spaces($user, $community));

        return $spaces->isEmpty() ? null : self::list($community, $spaces, self::WAITING)->count();
    }

    /**
     * One page of the list. `waiting`: the threads that nobody of the team ever answered, then the ones whose author wrote again
     * after such an answer, the longest waiting first in both. `all`: every thread, the latest activity first
     *
     * @param  Collection<int, Space>  $spaces  of spaces()
     * @return array{items: list<LessonQuestion>, metadata: array{pagination: array<string, int|null>}}
     */
    public static function page(Community $community, Collection $spaces, string $view, Pagination $pagination): array
    {
        $page = $pagination->apply(self::list($community, $spaces, $view));

        return ['items' => self::lines($page['items'], $spaces), 'metadata' => $page['metadata']];
    }

    /**
     * One thread of the list, or null when these spaces do not hold it
     *
     * @param  Collection<int, Space>  $spaces  of spaces()
     *
     * @phpstan-impure
     */
    public static function find(Community $community, Collection $spaces, string $comment): ?LessonQuestion
    {
        return self::lines(self::threads($community, $spaces)->where('comments.cuid', $comment)->get(), $spaces)[0] ?? null;
    }

    /**
     * @param  Collection<int, Space>  $spaces
     * @return Builder<Comment>
     */
    private static function list(Community $community, Collection $spaces, string $view): Builder
    {
        $threads = self::threads($community, $spaces);
        if ($view === self::ALL) {
            return $threads->orderByRaw('greatest(comments.id, replies.last_id) desc');
        }

        return $threads->whereRaw(self::IS_ON)->whereRaw(self::AUTHOR_HAS_THE_LAST_WORD)->whereRaw('not '.self::IS_SETTLED)
            ->orderByRaw('coalesce(replies.of_the_team, false), case when replies.of_the_team then '.self::WAITS_SINCE.' else comments.id end');
    }

    /**
     * Every question of these spaces, with what its replies say. A deleted reply counts for nothing
     *
     * @param  Collection<int, Space>  $spaces
     * @return Builder<Comment>
     */
    private static function threads(Community $community, Collection $spaces): Builder
    {
        $team = self::team($community);
        $replies = DB::table('comments as r')
            ->selectRaw('count(*) as number, max(r.id) as last_id, max(r.created_at) as last_at')
            ->selectRaw('max(r.id) filter (where r.author_id is distinct from comments.author_id) as last_of_others_id')
            ->selectRaw('bool_or(r.author_id = any(?::bigint[])) as of_the_team', ['{'.implode(',', $team).'}'])
            ->whereColumn('r.parent_id', 'comments.id')
            ->whereNull('r.deleted_at');

        return Comment::query()
            ->join('pages', 'pages.id', '=', 'comments.page_id')
            ->join('spaces', 'spaces.id', '=', 'pages.space_id')
            ->joinLateral($replies, 'replies', 'left')
            ->whereIn('pages.space_id', $spaces->modelKeys())
            ->whereNull('comments.parent_id')
            ->whereNull('comments.deleted_at')
            // A deleted account can leave its words, without a name
            ->where(static fn (Builder $query) => $query->whereNull('comments.author_id')->orWhereNotIn('comments.author_id', $team))
            ->select(['comments.*', 'replies.number as thread_replies', 'replies.last_id as thread_last_id'])
            ->selectRaw('coalesce(replies.of_the_team, false) as thread_of_the_team')
            ->selectRaw(self::AUTHOR_HAS_THE_LAST_WORD.' as thread_last_word')
            ->selectRaw(self::IS_SETTLED.' as thread_settled')
            ->selectRaw(self::IS_ON.' as thread_on');
    }

    /**
     * The accounts of the owner, the admins and the moderators
     *
     * @return list<int>
     */
    private static function team(Community $community): array
    {
        $ids = [$community->owner_id];
        foreach (DB::table('community_members')->where('community_id', $community->id)->whereIn('role', [KnowiiCommunityMemberRole::Admin, KnowiiCommunityMemberRole::Moderator])->pluck('user_id') as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  Collection<int, Comment>  $threads
     * @param  Collection<int, Space>  $spaces
     * @return list<LessonQuestion>
     */
    private static function lines(Collection $threads, Collection $spaces): array
    {
        $threads->load(['author', 'page' => static fn ($query) => $query->select(Page::LIST_COLUMNS)]);
        $lastIds = [];
        foreach ($threads as $thread) {
            if ($thread->getAttribute('thread_last_word') === true && is_int($thread->getAttribute('thread_last_id'))) {
                $lastIds[$thread->id] = $thread->getAttribute('thread_last_id');
            }
        }
        $last = $lastIds === [] ? new Collection : Comment::query()->whereKey(array_values($lastIds))->with('author')->get()->keyBy('id');

        $lines = [];
        foreach ($threads as $thread) {
            /** @var Page $page */
            $page = $thread->page;
            $isOn = $thread->getAttribute('thread_on') === true;
            $isSettled = $thread->getAttribute('thread_settled') === true;
            $replies = $thread->getAttribute('thread_replies');
            $lines[] = new LessonQuestion(
                comment: $thread,
                page: $page,
                space: $spaces[$page->space_id],
                repliesCount: is_int($replies) ? $replies : 0,
                lastWords: $last->get($lastIds[$thread->id] ?? 0),
                isAnsweredByTheTeam: $thread->getAttribute('thread_of_the_team') === true,
                isSettled: $isSettled,
                isWaiting: $isOn && ! $isSettled && $thread->getAttribute('thread_last_word') === true,
                canReply: $isOn,
            );
        }

        return $lines;
    }
}
