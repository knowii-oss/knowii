<?php

namespace App\Support;

use App\Enums\KnowiiNotificationKind;
use App\Models\Notification;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * A line holds several items (a bundle, ADR 0042 points 15 and 38), and one of them goes: the line stays with the items that
 * are left. The row names one item only, the first one that the member did not read, so it takes the next one when that item
 * goes. A line without an item that is left is not touched here: PruneNotifications deletes it.
 *
 * The line keeps its id, so an email never holds again what an earlier email carried (ADR 0084).
 */
final class NotificationLines
{
    /**
     * The kinds that bundle, by the column of their item: which other items the line of a subject holds. The same groups as
     * the dedupe keys (Notify, LevelTwoWriter) and as NotificationBundles, which names and counts the items
     *
     * @var array<'post_id'|'comment_id'|'chat_message_id'|'page_id', array{table: literal-string, live: literal-string, kinds: array<string, literal-string>}>
     */
    private const array BUNDLES = [
        'comment_id' => ['table' => 'comments', 'live' => self::LIVE.' and '.self::NOT_A_MENTION, 'kinds' => [
            KnowiiNotificationKind::PostComment->value => 'other.post_id = subject.post_id and other.parent_id is null',
            KnowiiNotificationKind::EventComment->value => 'other.event_id = subject.event_id and other.parent_id is null',
            KnowiiNotificationKind::LessonComment->value => 'other.page_id = subject.page_id and other.parent_id is null',
            KnowiiNotificationKind::CommentReply->value => 'other.parent_id = subject.parent_id',
            // Not the comments that tell the member at level 1: a reply to them, or a comment on their post
            KnowiiNotificationKind::ThreadComment->value => 'other.post_id = subject.post_id and line.user_id is distinct from case'
                .' when other.parent_id is null then (select author_id from posts where posts.id = other.post_id)'
                .' else (select parent.author_id from comments as parent where parent.id = other.parent_id) end',
        ]],
        'chat_message_id' => ['table' => 'chat_messages', 'live' => self::LIVE.' and '.self::NOT_A_MENTION, 'kinds' => [
            KnowiiNotificationKind::ThreadReply->value => 'other.space_id = subject.space_id and other.parent_id = subject.parent_id',
            KnowiiNotificationKind::SpaceChat->value => 'other.space_id = subject.space_id and other.parent_id is null',
        ]],
        'post_id' => ['table' => 'posts', 'live' => self::LIVE.' and '.self::NOT_A_MENTION, 'kinds' => [
            KnowiiNotificationKind::SpacePost->value => 'other.space_id = subject.space_id',
        ]],
        'page_id' => ['table' => 'pages', 'live' => "other.kind = 'page'", 'kinds' => [
            KnowiiNotificationKind::LessonNew->value => 'other.space_id = subject.space_id',
        ]],
    ];

    private const string LIVE = 'other.deleted_at is null';

    /**
     * An item that mentions the member has a line of its own
     */
    private const string NOT_A_MENTION = <<<'SQL'
        not exists (
            select 1 from mentions join notifications as told on told.user_id = mentions.user_id and told.%COLUMN% = mentions.%COLUMN%
            where mentions.%COLUMN% = other.id and mentions.user_id = line.user_id and told.kind = 'mention'
        )
        SQL;

    /**
     * The lines whose item goes, and the open lines whose last author wrote an item that goes. Locked until the commit: a new
     * item joins the line before this, and is found, or after it (Notify, LevelTwoWriter)
     */
    private const string LINES = <<<'SQL'
        select id from notifications where id in (
            select id from notifications where kind = ? and %COLUMN% = any(cast(? as bigint[]))
            union
            select line.id from notifications as line join %TABLE% as subject on subject.id = line.%COLUMN%
            where line.kind = ? and line.read_at is null
                and line.actor_id = any(array(select distinct author_id from %TABLE% where id = any(cast(? as bigint[]))))
                and exists (select 1 from %TABLE% as other where other.id = any(cast(? as bigint[])) and other.author_id = line.actor_id and %SAME%)
        ) order by id for update
        SQL;

    /**
     * The lines of a member that name a blocked member: as the last author, or as the author of the first item
     */
    private const string LINES_OF_BLOCKED = <<<'SQL'
        select line.id from notifications as line
        join %TABLE% as subject on subject.id = line.%COLUMN%
        where line.user_id = ? and line.kind = ? and ? in (line.actor_id, subject.author_id)
        order by line.id for update of line
        SQL;

    /**
     * What a line still holds. An item that is newer than the last change of the line waits for its own job, which tells the
     * member; one that was told already (a mention that an edit removed) is left. An item that is older than the subject
     * belongs to the line when it joined after it (`unseen_since`)
     */
    private const string LEFT = <<<'SQL'
        from %TABLE% as other
        where %SAME% and %LIVE% and other.id <> all(cast(? as bigint[]))
            and (other.id >= subject.id or (line.unseen_since < subject.created_at and other.created_at >= line.unseen_since))
            and (other.created_at <= line.updated_at or exists (select 1 from notifications as told where told.user_id = line.user_id and told.%COLUMN% = other.id))
            and other.author_id is distinct from line.user_id
            and not exists (select 1 from user_blocks where blocker_id = line.user_id and blocked_id = other.author_id)
        SQL;

    /**
     * The first item that is left is the subject, and the last one gives the author and the date. A line that an email can
     * hold is seen again when its new items all went.
     *
     * The items that the line takes are held until the commit. An item that another transaction deletes at this moment is
     * locked `for update`: it is not left. An account that goes leaves the line without an author. So a transaction that holds
     * lines never waits for an item or for an account
     */
    private const string KEEP = <<<'SQL'
        update notifications
        set %COLUMN% = oldest.id, actor_id = (select users.id from users where users.id = newest.author_id for key share skip locked), updated_at = newest.created_at,
            seen_at = coalesce(line.seen_at, case when newest.created_at < line.unseen_since then cast(? as timestamp) end)
        from notifications as line
        join %TABLE% as subject on subject.id = line.%COLUMN%
        cross join lateral (select other.id %LEFT% order by other.id limit 1 for key share of other skip locked) as oldest
        cross join lateral (select other.author_id, other.created_at %LEFT% order by other.id desc limit 1 for key share of other skip locked) as newest
        where notifications.id = line.id and line.id = any(cast(? as bigint[]))
        returning notifications.id, notifications.cuid, notifications.user_id, notifications.community_id
        SQL;

    /**
     * The last comment of each line that is not seen, in the order of the page of comments (CommentThread): the member saw
     * the line when the page shows this comment, because the page shows the ones before it too. What the member saw earlier
     * (`unseen_since`), or what came before the line, counts only when nothing newer is left. The lines of one item (%ITEM% is its column in `comments`), by one query
     */
    private const string LINES_THAT_END_ON = <<<'SQL'
        select line.id from notifications as line
        join comments as subject on subject.id = line.comment_id
        where line.user_id = ? and line.seen_at is null and subject.%ITEM% = ? and (
            select other.id from comments as other
            left join comments as threads on threads.id = other.parent_id
            where other.%ITEM% = subject.%ITEM% and (other.id = subject.id or (
                (%SAME%) and %LIVE%
                and other.author_id is distinct from line.user_id
                and not exists (select 1 from user_blocks where blocker_id = line.user_id and blocked_id = other.author_id)
            ))
            order by other.created_at < coalesce(line.unseen_since, subject.created_at), row(%POSITION%) desc limit 1
        ) = any(cast(? as bigint[]))
        SQL;

    /**
     * The lines of the member about the comments of an item that are not seen, and whose last comment is one of these
     *
     * @param  'post_id'|'community_resource_id'|'event_id'|'page_id'  $item  HoldsComments::commentColumn()
     * @param  list<int>  $commentIds
     * @return list<int>
     */
    public static function endingOn(User $user, string $item, int $itemId, array $commentIds): array
    {
        ['live' => $live, 'kinds' => $kinds] = self::BUNDLES['comment_id'];
        $same = [];
        foreach ($kinds as $kind => $condition) {
            $same[] = "line.kind = '".$kind."' and ".$condition;
        }
        $sql = strtr(self::LINES_THAT_END_ON, [
            '%SAME%' => '('.implode(') or (', $same).')',
            '%LIVE%' => strtr($live, ['%COLUMN%' => 'comment_id']),
            '%ITEM%' => $item,
            '%POSITION%' => strtr(CommentThread::POSITION, ['comments.' => 'other.']),
        ]);

        return array_values(array_map(static fn (Notification $line): int => $line->id, Notification::query()->fromQuery($sql, [$user->id, $itemId, self::listOf($commentIds)])->all()));
    }

    /**
     * Call it before the items go or become markers, in the transaction that does it, when that transaction holds the items
     * with `for update`: the items first, then the lines. A fixed number of queries, whatever the number of lines
     *
     * @param  'post_id'|'comment_id'|'chat_message_id'|'page_id'  $column
     * @param  list<int>  $ids  the items that go
     * @return Collection<int, Notification> the lines that changed and stay
     */
    public static function keepWithout(string $column, array $ids): Collection
    {
        $gone = self::listOf($ids);

        return self::keep($column, $ids, static fn (string $kind): array => [self::LINES, [$kind, $gone, $kind, $gone, $gone]]);
    }

    /**
     * A member blocks another one: their lines stay with the items of the others. Call it when the block is written, in the
     * transaction that then deletes the lines that still name the blocked member
     *
     * @return Collection<int, Notification> the lines that changed and stay
     */
    public static function keepWithoutBlocked(User $blocker, User $blocked): Collection
    {
        $kept = new Collection;
        foreach (array_keys(self::BUNDLES) as $column) {
            $kept = $kept->concat(self::keep($column, [], static fn (string $kind): array => [self::LINES_OF_BLOCKED, [$blocker->id, $kind, $blocked->id]]));
        }

        return $kept;
    }

    /**
     * @param  'post_id'|'comment_id'|'chat_message_id'|'page_id'  $column
     * @param  list<int>  $ids  the items that go
     * @param  Closure(string): array{literal-string, list<int|string>}  $linesOf  the query that locks the lines of a kind
     * @return Collection<int, Notification>
     */
    private static function keep(string $column, array $ids, Closure $linesOf): Collection
    {
        ['table' => $table, 'live' => $live, 'kinds' => $kinds] = self::BUNDLES[$column];
        $gone = self::listOf($ids);

        $kept = new Collection;
        foreach ($kinds as $kind => $same) {
            $words = ['%TABLE%' => $table, '%COLUMN%' => $column, '%SAME%' => $same];
            [$query, $values] = $linesOf($kind);
            $lines = Notification::query()->fromQuery(strtr($query, $words), $values)->modelKeys();
            if ($lines === []) {
                continue;
            }

            $sql = strtr(strtr(self::KEEP, ['%LEFT%' => strtr(self::LEFT, ['%LIVE%' => $live])]), $words);
            $kept = $kept->concat(Notification::query()->fromQuery($sql, [now(), $gone, $gone, self::listOf($lines)]));
        }

        return $kept;
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private static function listOf(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
