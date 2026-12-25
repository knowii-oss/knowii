<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFollowState;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\MailDeliveryItem;
use App\Models\Mention;
use App\Models\Notification;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use stdClass;

/**
 * What waits for a notification email (#1393, ADR 0084, design 6.2): the one place that knows it, for the planner (the oldest
 * item of each account of a chunk) and for the claim of the email (the items of one account, after every check).
 *
 * An item is a reply, a comment or a mention of a line of the notifications. It waits when the line is not seen and not read,
 * when the item came after the member saw the line for the last time, when no email carried it, and when it is less than
 * Constants::NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS old. A deleted item, and an item without an author, never wait.
 */
final class NotificationMailItems
{
    /**
     * The kinds whose items this class reads: the kinds of the group `replies_and_mentions`
     *
     * @var list<KnowiiNotificationKind>
     */
    public const array KINDS = [KnowiiNotificationKind::Mention, KnowiiNotificationKind::CommentReply, KnowiiNotificationKind::PostComment, KnowiiNotificationKind::EventComment];

    /**
     * The items that wait, one row for each. A line holds the items of the same post, event or comment since the first one that
     * the member did not see: by date and not by id, because the jobs of two replies can run in any order. `carried` is the highest item of the line that an email
     * carried: the emails of the statuses of NotificationMailGate::COUNTED, without the email of the question itself
     */
    private const string WAITING = <<<'SQL'
        with line as (
            select n.id, n.user_id, n.community_id, n.kind, n.unseen_since, n.post_id, n.comment_id, n.chat_message_id,
                first_item.post_id as of_post, first_item.event_id as of_event, first_item.parent_id as of_comment,
                coalesce((
                    select max(carried.through_item_id)
                    from mail_delivery_items as carried
                    join mail_deliveries as delivery on delivery.id = carried.mail_delivery_id
                    where carried.notification_id = n.id and delivery.id <> ? and delivery.status in (%COUNTED%)
                ), 0) as carried
            from notifications as n
            left join comments as first_item on first_item.id = n.comment_id
            where n.user_id in (%USERS%) and n.seen_at is null and n.read_at is null and n.unseen_since is not null
                and n.kind in (?, ?, ?, ?)
        ), item as (
            select line.id as notification_id, line.user_id, line.community_id, line.unseen_since as created_at,
                line.carried, coalesce(line.post_id, line.comment_id, line.chat_message_id) as item_id
            from line
            where line.kind = ?
            union all
            select line.id, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.parent_id = line.of_comment
            where line.kind = ? and %ANSWER%
            union all
            select line.id, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.post_id = line.of_post and answer.parent_id is null
            where line.kind = ? and %ANSWER%
            union all
            select line.id, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.event_id = line.of_event and answer.parent_id is null
            where line.kind = ? and %ANSWER%
        )
        SQL;

    private const string ANSWER = 'answer.created_at >= line.unseen_since'
        .' and answer.deleted_at is null and answer.author_id is not null and answer.author_id <> line.user_id';

    /**
     * Since when something waits, for each account of a chunk, by community and group. One query for any number of accounts.
     * The checks of one email (access, blocks, mutes, reports) come at the send only: they need more than one query, and they
     * would run again there in any case
     *
     * @param  list<int>  $userIds
     * @return array<int, list<array{group: KnowiiNotificationEmailGroup, community: int, since: CarbonImmutable}>>
     */
    public static function waitingSince(array $userIds, CarbonImmutable $now): array
    {
        if ($userIds === []) {
            return [];
        }

        $waiting = [];
        $rows = self::select('user_id, community_id, min(created_at) as since', 'group by user_id, community_id', $userIds, $now, 0);
        foreach ($rows as $row) {
            if (is_numeric($row->user_id) && is_numeric($row->community_id) && is_string($row->since)) {
                $waiting[(int) $row->user_id][] = [
                    'group' => KnowiiNotificationEmailGroup::RepliesAndMentions,
                    'community' => (int) $row->community_id,
                    'since' => CarbonImmutable::parse($row->since, 'UTC'),
                ];
            }
        }

        return $waiting;
    }

    /**
     * What an email holds, read and checked now: the caller has the lock of the account. Everything is loaded with a number
     * of queries that does not depend on the number of items.
     *
     * @param  int  $deliveryId  the row of the email in the delivery log: it never counts as an email that carried an item
     * @param  bool  $recordedOnly  another try of an email whose answer did not arrive: only the items that its first try
     *                              held, never a newer one, so that the content is the same
     */
    public static function choose(User $user, NotificationMailChoices $choices, CarbonImmutable $now, int $deliveryId, bool $recordedOnly): NotificationMailContent
    {
        $itemIds = $choices->allows(KnowiiNotificationEmailGroup::RepliesAndMentions) ? self::itemIds($user, $now, $deliveryId, $recordedOnly) : [];
        if ($itemIds === []) {
            return new NotificationMailContent([], [], []);
        }

        $lines = Notification::query()->whereIn('id', array_keys($itemIds))->orderBy('id')->get();
        $found = self::load($lines, $itemIds);
        $checks = self::checks($user, $found);

        $items = [];
        $carried = [];
        $unviewable = [];
        $shown = [];
        foreach ($found as ['line' => $line, 'item' => $item, 'page' => $page, 'space' => $space]) {
            $community = $checks['communities']->get($line->community_id);
            if ($community === null || $space === null) {
                continue;
            }
            $isViewable = $checks['viewable'][$line->community_id.':'.$space->id] ?? false;
            if (! $isViewable) {
                $unviewable[$line->id] = $line->id;
            }
            $thread = self::threadOf($item, $page);
            $isHidden = static fn (Post|Comment|ChatMessage|CommunityResource|Event $other): bool => isset($checks['reported'][ModerationCases::itemKey($other)])
                || in_array($other instanceof CommunityResource ? $other->curator?->user_id : NotificationItem::actorOf($other), $checks['blocked'], true)
                || (! $other instanceof CommunityResource && ! $other instanceof Event && $other->isDeleted());
            $author = $item->author;
            $itemKey = ModerationCases::itemKey($item);
            if (! $isViewable
                || ! $choices->allowsCommunity($community->id)
                || $author === null
                || $isHidden($item)
                // An edit removed the mention
                || ($line->kind === KnowiiNotificationKind::Mention && ! isset($checks['mentions'][$itemKey]))
                || in_array($space->id, $checks['mutedSpaces'], true)
                || in_array($thread, $checks['mutedThreads'], true)
                || ($page instanceof Event && $page->isDraft() && ! Gate::forUser($user)->allows('view', $page))) {
                continue;
            }

            $carried[$line->id] = max($carried[$line->id] ?? 0, $item->id);
            // A mention of the member in a reply to them: two lines can hold one item
            if (isset($shown[$itemKey])) {
                continue;
            }
            $shown[$itemKey] = true;

            $quoted = match (true) {
                $item instanceof Post => null,
                $item->parent !== null => $item->parent,
                $page instanceof CommunityResource => null,
                default => $page,
            };
            $items[] = new NotificationMailItem(
                notificationId: $line->id,
                kind: $line->kind,
                item: $item,
                author: $author,
                community: $community,
                space: $space,
                page: $page,
                title: match (true) {
                    $page === null || $isHidden($page) => null,
                    $page instanceof CommunityResource => $page->name,
                    default => $page->title,
                },
                quoted: $quoted === null || $isHidden($quoted) ? null : $quoted,
                isRestricted: $space->visibility === KnowiiSpaceVisibility::Groups || $community->visibility !== KnowiiCommunityVisibility::Public,
                thread: $thread,
            );
        }
        usort($items, static fn (NotificationMailItem $a, NotificationMailItem $b): int => [$a->item->created_at, $a->item->id] <=> [$b->item->created_at, $b->item->id]);

        return new NotificationMailContent($items, $carried, array_values($unviewable));
    }

    /**
     * The ids of the items that wait, by line
     *
     * @return array<int, list<int>>
     */
    private static function itemIds(User $user, CarbonImmutable $now, int $deliveryId, bool $recordedOnly): array
    {
        $recorded = $recordedOnly
            ? MailDeliveryItem::query()->where('mail_delivery_id', $deliveryId)->whereNotNull('notification_id')->pluck('through_item_id', 'notification_id')->all()
            : null;

        $ids = [];
        foreach (self::select('notification_id, item_id', 'order by notification_id, item_id', [$user->id], $now, $deliveryId) as $row) {
            if (! is_numeric($row->notification_id) || ! is_numeric($row->item_id)) {
                continue;
            }
            [$line, $item] = [(int) $row->notification_id, (int) $row->item_id];
            if ($recorded === null || $item <= ($recorded[$line] ?? 0)) {
                $ids[$line][] = $item;
            }
        }

        return $ids;
    }

    /**
     * @param  literal-string  $columns
     * @param  literal-string  $end
     * @param  list<int>  $userIds
     * @return array<array-key, stdClass>
     */
    private static function select(string $columns, string $end, array $userIds, CarbonImmutable $now, int $deliveryId): array
    {
        $marks = static fn (array $values): string => implode(', ', array_fill(0, count($values), '?'));
        $kinds = array_column(self::KINDS, 'value');
        $counted = array_column(NotificationMailGate::COUNTED, 'value');
        $sql = strtr(self::WAITING, ['%COUNTED%' => $marks($counted), '%USERS%' => $marks($userIds), '%ANSWER%' => self::ANSWER]);

        /** @var array<array-key, stdClass> $rows */
        $rows = DB::select($sql.' select '.$columns.' from item where item_id > carried and created_at > ? '.$end, [
            $deliveryId, ...$counted, ...$userIds, ...$kinds, ...$kinds, $now->subHours(Constants::NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS),
        ]);

        return $rows;
    }

    /**
     * The items with their page, their space and what they answer
     *
     * @param  Collection<int, Notification>  $lines
     * @param  array<int, list<int>>  $itemIds
     * @return list<array{line: Notification, item: Post|Comment|ChatMessage, page: Post|CommunityResource|Event|null, space: ?Space}>
     */
    private static function load(Collection $lines, array $itemIds): array
    {
        $ids = ['post_id' => [], 'comment_id' => [], 'chat_message_id' => []];
        $columns = [];
        foreach ($lines as $line) {
            $column = match (true) {
                $line->post_id !== null => 'post_id',
                $line->comment_id !== null => 'comment_id',
                default => 'chat_message_id',
            };
            $columns[$line->id] = $column;
            $ids[$column] = [...$ids[$column], ...$itemIds[$line->id]];
        }

        $models = [
            'post_id' => $ids['post_id'] === [] ? new Collection : Post::query()->with('author')->findMany($ids['post_id']),
            'comment_id' => $ids['comment_id'] === [] ? new Collection : Comment::query()->with(['author', 'parent', 'post', 'communityResource.curator', 'event'])->findMany($ids['comment_id']),
            'chat_message_id' => $ids['chat_message_id'] === [] ? new Collection : ChatMessage::query()->with(['author', 'parent'])->findMany($ids['chat_message_id']),
        ];

        $found = [];
        $spaceIds = [];
        foreach ($lines as $line) {
            foreach ($itemIds[$line->id] as $id) {
                $item = $models[$columns[$line->id]]->find($id);
                if ($item === null) {
                    continue;
                }
                $page = match (true) {
                    $item instanceof Post => $item,
                    $item instanceof Comment => $item->subject(),
                    default => null,
                };
                $spaceId = $item instanceof ChatMessage ? $item->space_id : $page->space_id;
                $spaceIds[] = $spaceId;
                $found[] = ['line' => $line, 'item' => $item, 'page' => $page, 'space' => $spaceId];
            }
        }
        $spaces = Space::query()->with(['community', 'accessGroups', 'spaceGroup.accessGroups'])->findMany(array_values(array_unique(array_filter($spaceIds))));

        return array_map(static function (array $row) use ($spaces): array {
            $space = $spaces->find($row['space']);
            if ($space !== null) {
                $row['page']?->setRelation('space', $space);
                $row['page']?->setRelation('community', $space->community);
            }

            return ['line' => $row['line'], 'item' => $row['item'], 'page' => $row['page'], 'space' => $space];
        }, $found);
    }

    /**
     * What the checks of all the items need, read once
     *
     * @param  list<array{line: Notification, item: Post|Comment|ChatMessage, page: Post|CommunityResource|Event|null, space: ?Space}>  $found
     * @return array{communities: Collection<int, Community>, viewable: array<string, bool>, blocked: list<int>, mutedSpaces: list<int>, mutedThreads: list<string>, reported: array<string, true>, mentions: array<string, true>}
     */
    private static function checks(User $user, array $found): array
    {
        $user->load(['communities', 'accessGroups']);
        $toInt = static fn ($id): int => is_numeric($id) ? (int) $id : 0;
        $communities = [];
        $spaces = [];
        $about = [];
        $posts = [];
        $roots = [];
        foreach ($found as ['item' => $item, 'page' => $page, 'space' => $space]) {
            if ($space !== null) {
                $spaces[$space->id] = $space;
                $communities[$space->community->id] = $space->community;
            }
            foreach ([$item, $page, $item instanceof Post ? null : $item->parent] as $model) {
                if ($model !== null) {
                    $about[] = $model;
                }
            }
            if ($page instanceof Post) {
                $posts[] = $page->id;
            } elseif ($item instanceof ChatMessage) {
                $roots[] = $item->parent_id ?? $item->id;
            }
        }

        $viewable = CommunityRoles::withKnownAdminsIn($communities, [$user->id], static function () use ($user, $spaces): array {
            $viewable = [];
            foreach ($spaces as $space) {
                $viewable[$space->community_id.':'.$space->id] = NotificationAccess::canView($user, $space->community, $space);
            }

            return $viewable;
        });
        $mutedThreads = $posts === [] && $roots === [] ? [] : NotificationFollow::query()
            ->where('user_id', $user->id)
            ->where('state', KnowiiFollowState::Muted->value)
            ->where(static fn (Builder $query) => $query->whereIn('post_id', array_unique($posts))->orWhereIn('chat_message_id', array_unique($roots)))
            ->get(['post_id', 'chat_message_id'])
            ->map(static fn (NotificationFollow $follow): string => $follow->post_id !== null ? 'post:'.$follow->post_id : 'message:'.$follow->chat_message_id)
            ->all();

        return [
            'communities' => new Collection($communities),
            'viewable' => $viewable,
            'blocked' => array_values(DB::table('user_blocks')->where('blocker_id', $user->id)->pluck('blocked_id')->map($toInt)->all()),
            'mutedSpaces' => array_values(NotificationSpaceLevel::query()->where('user_id', $user->id)->whereIn('space_id', array_keys($spaces))->where('level', KnowiiSpaceNotificationLevel::None->value)->pluck('space_id')->map($toInt)->all()),
            'mutedThreads' => array_values($mutedThreads),
            'reported' => ModerationCases::openAmong($about),
            'mentions' => self::mentionsOf($user, $found),
        ];
    }

    /**
     * The items that mention the member now, with the keys of ModerationCases::itemKey(). One query, for the lines about a mention
     *
     * @param  list<array{line: Notification, item: Post|Comment|ChatMessage, page: Post|CommunityResource|Event|null, space: ?Space}>  $found
     * @return array<string, true>
     */
    private static function mentionsOf(User $user, array $found): array
    {
        $ids = ['post_id' => [], 'comment_id' => [], 'chat_message_id' => []];
        foreach ($found as ['line' => $line, 'item' => $item]) {
            if ($line->kind === KnowiiNotificationKind::Mention) {
                $ids[$item instanceof Post ? 'post_id' : ($item instanceof Comment ? 'comment_id' : 'chat_message_id')][] = $item->id;
            }
        }
        if (array_filter($ids) === []) {
            return [];
        }

        $mentions = Mention::query()
            ->where('user_id', $user->id)
            ->where(static fn (Builder $query) => $query->whereIn('post_id', $ids['post_id'])->orWhereIn('comment_id', $ids['comment_id'])->orWhereIn('chat_message_id', $ids['chat_message_id']))
            ->get(['id', ...array_keys($ids)]);
        $mentioned = [];
        foreach ($mentions as $mention) {
            foreach (array_keys($ids) as $column) {
                $id = $mention->getAttribute($column);
                if (is_int($id)) {
                    $mentioned[$column.':'.$id] = true;
                }
            }
        }

        return $mentioned;
    }

    /**
     * The key of the thread: the page with its comments, or the first message of the chat with its replies
     */
    private static function threadOf(Post|Comment|ChatMessage $item, Post|CommunityResource|Event|null $page): string
    {
        return match (true) {
            $item instanceof ChatMessage => 'message:'.($item->parent_id ?? $item->id),
            $page instanceof CommunityResource => 'resource:'.$page->id,
            $page instanceof Event => 'event:'.$page->id,
            default => 'post:'.($page->id ?? $item->id),
        };
    }
}
