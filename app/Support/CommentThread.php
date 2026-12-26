<?php

namespace App\Support;

use App\Constants;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The comments of a post, a resource (#1034) or an event (#1516) as shown on the page: top-level comments, oldest first, each with its
 * replies, oldest first.
 *
 * The list is paged (ADR 0073): one page holds at most `limit` comments, the replies counted, in the order of the page
 * (each thread, then the next one). A page that starts inside a thread has that top-level comment again, with the next
 * replies only: the client adds them to the thread that it already shows.
 */
final class CommentThread
{
    /**
     * The order of the page: the threads oldest first, and in each thread its top-level comment, then its replies oldest
     * first. `threads` is the top-level comment of a reply. NotificationLines finds the last comment of a line with it
     */
    public const string POSITION = 'COALESCE(threads.created_at, comments.created_at), COALESCE(threads.id, comments.id), comments.parent_id IS NOT NULL, comments.created_at, comments.id';

    /**
     * The page of the request (`limit` and `offset`): at most Constants::COMMENTS_PER_PAGE comments. With `comment`, the
     * page that holds this comment, whatever the offset. For a reader who may read the list: a comment that is not in it
     * (deleted, unknown, of another item, or no valid text) gives one and the same 404
     */
    public static function pagination(Request $request, Post|CommunityResource|Event $subject): Pagination
    {
        $pagination = Pagination::fromRequest($request, Constants::COMMENTS_PER_PAGE, Constants::COMMENTS_PER_PAGE);
        $comment = $request->query('comment');
        if ($comment === null) {
            return $pagination;
        }

        $position = is_string($comment) && mb_check_encoding($comment, 'UTF-8') ? self::positionOf($subject, $comment) : null;
        abort_if($position === null, 404);

        return new Pagination($pagination->limit, intdiv($position, $pagination->limit) * $pagination->limit);
    }

    /**
     * How many comments of the item are before this one, in the order of the page, or null when the list does not hold it
     */
    private static function positionOf(Post|CommunityResource|Event $subject, string $cuid): ?int
    {
        $ranked = $subject->comments()
            ->reorder()
            ->leftJoin('comments as threads', 'threads.id', '=', 'comments.parent_id')
            ->select('comments.cuid')
            ->selectRaw('ROW_NUMBER() OVER (ORDER BY '.self::POSITION.') - 1 AS position');
        $position = DB::query()->fromSub($ranked->getQuery(), 'ranked')->where('cuid', $cuid)->value('position');

        return is_numeric($position) ? (int) $position : null;
    }

    /**
     * The first page, for the page of the item
     */
    public static function firstPage(): Pagination
    {
        return new Pagination(Constants::COMMENTS_PER_PAGE, 0);
    }

    /**
     * `shown` is what UnseenOnPage reads: the comments of this page, or null when it holds all of them
     *
     * @param  ?User  $reader  The author of a marker reads that the team removed it (ModerationCases::attachRemovals())
     * @return array{items: Collection<int, Comment>, metadata: array{totalCount: int, pagination: array<string, int|null>}, shown: list<int>|null}
     */
    public static function page(Post|CommunityResource|Event $subject, Pagination $pagination, ?User $reader): array
    {
        $total = $subject->comments()->count();

        /** @var Collection<int, Comment> $rows */
        $rows = $subject->comments()
            ->reorder()
            ->leftJoin('comments as threads', 'threads.id', '=', 'comments.parent_id')
            ->select('comments.*')
            ->orderByRaw(self::POSITION)
            ->skip($pagination->offset)
            ->take($pagination->limit)
            ->with(['author', 'reactions'])
            ->get();

        /** @var array<int, Comment> $threads */
        $threads = [];
        /** @var array<int, list<Comment>> $replies */
        $replies = [];
        foreach ($rows as $row) {
            $threadId = $row->parent_id ?? $row->id;
            if ($row->parent_id === null) {
                $threads[$threadId] = $row;
            }
            $replies[$threadId] ??= [];
            if ($row->parent_id !== null) {
                $replies[$threadId][] = $row;
            }
        }

        // The page starts inside a thread: its top-level comment comes again, first
        $missing = array_values(array_diff(array_keys($replies), array_keys($threads)));
        if ($missing !== []) {
            foreach (Comment::query()->with(['author', 'reactions'])->findMany($missing) as $parent) {
                $threads[$parent->id] = $parent;
            }
        }

        ModerationCases::attachRemovals($reader, [...$rows->all(), ...array_values($threads)]);
        ItemDeleteRights::attachToComments($reader, [...$rows->all(), ...array_values($threads)], $subject);

        $items = new Collection;
        foreach ($replies as $threadId => $threadReplies) {
            $thread = $threads[$threadId] ?? null;
            if ($thread === null) {
                continue;
            }
            foreach ($threadReplies as $reply) {
                $reply->setRelation('parent', $thread);
            }
            $thread->setRelation('replies', new Collection($threadReplies));
            $items->push($thread);
        }

        return [
            'items' => $items,
            'metadata' => ['totalCount' => $total, 'pagination' => $pagination->metadata($total)],
            'shown' => $rows->count() === $total ? null : array_values($rows->map(static fn (Comment $row): int => $row->id)->all()),
        ];
    }
}
