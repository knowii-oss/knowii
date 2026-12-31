<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFollowState;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiNotificationReason;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\MailDeliveryItem;
use App\Models\Mention;
use App\Models\Notification;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 *
 * A direct message is an item too, of its conversation and not of a line: it waits when it comes after the read marker of the
 * member, under the same conditions. The member still takes part in the conversation and belongs to its community, as
 * ConversationPolicy::view() asks: both are in the query, so a conversation that the member left makes nobody wait.
 */
final class NotificationMailItems
{
    /**
     * The kinds whose items this class reads: the kinds of the group `replies_and_mentions`
     *
     * @var list<KnowiiNotificationKind>
     */
    public const array KINDS = [KnowiiNotificationKind::Mention, KnowiiNotificationKind::CommentReply, KnowiiNotificationKind::PostComment, KnowiiNotificationKind::EventComment, KnowiiNotificationKind::LessonComment];

    /**
     * The items that wait, one row for each. A line holds the items of the same post, event, lesson or comment since the first one that
     * the member did not see: by date and not by id, because the jobs of two replies can run in any order. `carried` is the highest item of the line that an email
     * carried: the emails of the statuses of NotificationMailGate::COUNTED, without the email of the question itself.
     *
     * A `talk` is a conversation of the member. Its `carried` is the read marker, or the highest message that an email to this
     * member carried. The date of the last message only keeps the old conversations out of the work: the date of each message
     * decides
     */
    private const string WAITING = <<<'SQL'
        with line as (
            select n.id, n.user_id, n.community_id, n.kind, n.unseen_since, n.post_id, n.comment_id, n.chat_message_id,
                first_item.post_id as of_post, first_item.event_id as of_event, first_item.page_id as of_page, first_item.parent_id as of_comment,
                coalesce((
                    select max(carried.through_item_id)
                    from mail_delivery_items as carried
                    join mail_deliveries as delivery on delivery.id = carried.mail_delivery_id
                    where carried.notification_id = n.id and delivery.id <> ? and delivery.status in (%COUNTED%)
                ), 0) as carried
            from notifications as n
            left join comments as first_item on first_item.id = n.comment_id
            where n.user_id in (%USERS%) and n.seen_at is null and n.read_at is null and n.unseen_since is not null
                and n.kind in (?, ?, ?, ?, ?)
        ), talk as materialized (
            select participant.conversation_id, participant.user_id, conversation.community_id,
                greatest(participant.last_read_message_id, (
                    select max(carried.through_item_id)
                    from mail_delivery_items as carried
                    join mail_deliveries as delivery on delivery.id = carried.mail_delivery_id
                    where carried.conversation_id = participant.conversation_id and delivery.user_id = participant.user_id
                        and delivery.id <> ? and delivery.status in (%COUNTED%)
                )) as carried
            from conversation_participants as participant
            join conversations as conversation on conversation.id = participant.conversation_id
            join communities as community on community.id = conversation.community_id
            where participant.user_id in (%USERS%) and conversation.last_message_at > ?
                and (community.owner_id = participant.user_id or exists (
                    select 1 from community_members as membership
                    where membership.community_id = community.id and membership.user_id = participant.user_id
                ))
        ), item as (
            select line.id as notification_id, cast(null as bigint) as conversation_id, line.user_id, line.community_id, line.unseen_since as created_at,
                line.carried, coalesce(line.post_id, line.comment_id, line.chat_message_id) as item_id
            from line
            where line.kind = ?
            union all
            select line.id, null, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.parent_id = line.of_comment
            where line.kind = ? and %ANSWER%
            union all
            select line.id, null, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.post_id = line.of_post and answer.parent_id is null
            where line.kind = ? and %ANSWER%
            union all
            select line.id, null, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.event_id = line.of_event and answer.parent_id is null
            where line.kind = ? and %ANSWER%
            union all
            select line.id, null, line.user_id, line.community_id, answer.created_at, line.carried, answer.id
            from line
            join comments as answer on answer.page_id = line.of_page and answer.parent_id is null
            where line.kind = ? and %ANSWER%
            union all
            select null, talk.conversation_id, talk.user_id, talk.community_id, message.created_at, talk.carried, message.id
            from talk
            join chat_messages as message on message.conversation_id = talk.conversation_id
            where message.deleted_at is null and message.notice is null and message.author_id <> talk.user_id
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
        $rows = self::select('user_id, community_id, conversation_id is not null as is_message, min(created_at) as since', 'group by user_id, community_id, is_message', $userIds, $now, 0);
        foreach ($rows as $row) {
            if (is_numeric($row->user_id) && is_numeric($row->community_id) && is_string($row->since)) {
                $waiting[(int) $row->user_id][] = [
                    'group' => $row->is_message === true ? KnowiiNotificationEmailGroup::DirectMessages : KnowiiNotificationEmailGroup::RepliesAndMentions,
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
        ['lines' => $itemIds, 'conversations' => $messageIds] = self::itemIds($user, $choices, $now, $deliveryId, $recordedOnly);
        if ($itemIds === [] && $messageIds === []) {
            return new NotificationMailContent([], [], []);
        }

        $lines = $itemIds === [] ? new Collection : Notification::query()->whereIn('id', array_keys($itemIds))->orderBy('id')->get();
        [$found, $messages] = self::load($lines, $itemIds, $messageIds);
        $checks = self::checks($user, $found, $messages);

        $items = [];
        $carried = [];
        $unviewable = [];
        $shown = [];
        foreach ($found as ['line' => $line, 'item' => $item, 'page' => $page, 'space' => $space]) {
            $community = $checks['communities']->get($line->community_id);
            if ($community === null || $space === null) {
                continue;
            }
            // The space, the quiz of the lesson (#1440), and the right to join the open session (#1935)
            $isViewable = ($checks['viewable'][$line->community_id.':'.$space->id] ?? false)
                && ! ($item instanceof ChatMessage && $item->isOfSession() && ! SessionChat::reads($user, $item))
                && ! ($page instanceof Page && isset($checks['closed'][LessonCommentAccess::key($user->id, $page->id)]));
            if (! $isViewable) {
                $unviewable[$line->id] = $line->id;
            }
            $thread = self::threadOf($item, $page);
            // Nobody reports a lesson or a page, and it leaves no marker
            $isHidden = static fn (Post|Comment|ChatMessage|CommunityResource|Event|Page $other): bool => (! $other instanceof Page && isset($checks['reported'][ModerationCases::itemKey($other)]))
                || in_array($other instanceof CommunityResource ? $other->curator?->user_id : NotificationItem::actorOf($other), $checks['blocked'], true)
                || (! $other instanceof CommunityResource && ! $other instanceof Event && ! $other instanceof Page && $other->isDeleted());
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
                $page instanceof CommunityResource, $item instanceof ChatMessage => null,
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
                title: $page === null || $isHidden($page) ? null : $page->commentTitle(),
                quoted: $quoted === null || $isHidden($quoted) ? null : $quoted,
                isRestricted: $space->visibility === KnowiiSpaceVisibility::Groups || $community->visibility !== KnowiiCommunityVisibility::Public,
                thread: $thread,
                reason: $page instanceof Page && $line->kind === KnowiiNotificationKind::LessonComment && $page->author_id !== $user->id
                    ? KnowiiNotificationReason::ManagesLessons : $line->kind->reason(),
            );
        }

        $carriedMessages = [];
        foreach ($messages as ['conversation' => $conversation, 'message' => $message]) {
            $author = $message->author;
            if ($author === null
                || $message->isDeleted()
                || ! $choices->allowsCommunity($conversation->community_id)
                || isset($checks['reported'][ModerationCases::itemKey($message)])
                || in_array($author->id, $checks['blocked'], true)
                // Between two members, a block of either one ends the messages. A group stays open to both (ADR 0028)
                || ($conversation->isDirect() && in_array($author->id, $checks['blockedBy'], true))) {
                continue;
            }
            $carriedMessages[$conversation->id] = max($carriedMessages[$conversation->id] ?? 0, $message->id);
            $items[] = new NotificationMailMessage($conversation, $message, $author, $conversation->community);
        }
        usort($items, static fn (NotificationMailItem|NotificationMailMessage $a, NotificationMailItem|NotificationMailMessage $b): int => [$a->item->created_at, $a->item->id] <=> [$b->item->created_at, $b->item->id]);

        return new NotificationMailContent($items, $carried, array_values($unviewable), $carriedMessages);
    }

    /**
     * The ids of the items that wait and whose group is on: by line, and the messages by conversation
     *
     * @return array{lines: array<int, list<int>>, conversations: array<int, list<int>>}
     */
    private static function itemIds(User $user, NotificationMailChoices $choices, CarbonImmutable $now, int $deliveryId, bool $recordedOnly): array
    {
        $recorded = ['lines' => [], 'conversations' => []];
        foreach ($recordedOnly ? MailDeliveryItem::query()->where('mail_delivery_id', $deliveryId)->get() : [] as $record) {
            $record->conversation_id === null
                ? $recorded['lines'][(int) $record->notification_id] = $record->through_item_id
                : $recorded['conversations'][$record->conversation_id] = $record->through_item_id;
        }
        $isOn = [
            'lines' => $choices->allows(KnowiiNotificationEmailGroup::RepliesAndMentions),
            'conversations' => $choices->allows(KnowiiNotificationEmailGroup::DirectMessages),
        ];

        $ids = ['lines' => [], 'conversations' => []];
        foreach (self::select('notification_id, conversation_id, item_id', 'order by notification_id, conversation_id, item_id', [$user->id], $now, $deliveryId) as $row) {
            [$of, $key] = $row->conversation_id === null ? ['lines', $row->notification_id] : ['conversations', $row->conversation_id];
            if (! $isOn[$of] || ! is_numeric($key) || ! is_numeric($row->item_id)) {
                continue;
            }
            if (! $recordedOnly || (int) $row->item_id <= ($recorded[$of][(int) $key] ?? 0)) {
                $ids[$of][(int) $key][] = (int) $row->item_id;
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

        $after = $now->subHours(Constants::NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS);

        /** @var array<array-key, stdClass> $rows */
        $rows = DB::select($sql.' select '.$columns.' from item where item_id > carried and created_at > ? '.$end, [
            $deliveryId, ...$counted, ...$userIds, ...$kinds, $deliveryId, ...$counted, ...$userIds, $after, ...$kinds, $after,
        ]);

        return $rows;
    }

    /**
     * The items of the lines with their page, their space and what they answer, and the direct messages with their conversation.
     * The authors and the communities of all of them are read once
     *
     * @param  Collection<int, Notification>  $lines
     * @param  array<int, list<int>>  $itemIds
     * @param  array<int, list<int>>  $messageIds  by conversation
     * @return array{list<array{line: Notification, item: Post|Comment|ChatMessage, page: Post|CommunityResource|Event|Page|null, space: ?Space}>, list<array{conversation: Conversation, message: ChatMessage}>}
     */
    private static function load(Collection $lines, array $itemIds, array $messageIds): array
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
        $ids['chat_message_id'] = [...$ids['chat_message_id'], ...array_merge(...array_values($messageIds))];

        // The email needs the profile of the curator only, not the account that the relation loads for the picture
        $relations = ['parent', 'post', 'event', 'page', 'communityResource.curator' => static fn (Relation $query) => $query->without('user')];
        $models = [
            'post_id' => $ids['post_id'] === [] ? new Collection : Post::query()->findMany($ids['post_id']),
            'comment_id' => $ids['comment_id'] === [] ? new Collection : Comment::query()->with($relations)->findMany($ids['comment_id']),
            'chat_message_id' => $ids['chat_message_id'] === [] ? new Collection : ChatMessage::query()->with(['parent', 'event'])->findMany($ids['chat_message_id']),
        ];

        $all = [...$models['post_id'], ...$models['comment_id'], ...$models['chat_message_id']];
        $authorIds = array_map(static fn (Post|Comment|ChatMessage $item): ?int => $item->author_id, $all);
        $authors = User::query()->findMany(array_unique(array_filter($authorIds)));
        foreach ($all as $item) {
            $item->setRelation('author', $authors->find($item->author_id));
        }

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
                    // The event of a message of a session (#1935). A chat space is no page
                    default => $item->event,
                };
                $spaceId = $item instanceof ChatMessage ? $item->space_id ?? $page?->space_id : $page->space_id;
                $spaceIds[] = $spaceId;
                $found[] = ['line' => $line, 'item' => $item, 'page' => $page, 'space' => $spaceId];
            }
        }
        $spaces = Space::query()->with(['accessGroups', 'spaceGroup.accessGroups'])->findMany(array_values(array_unique(array_filter($spaceIds))));
        $conversations = Conversation::query()->findMany(array_keys($messageIds));
        $places = [...$spaces, ...$conversations];
        $communities = Community::query()->findMany(array_unique(array_map(static fn (Space|Conversation $place): int => $place->community_id, $places)));
        foreach ($places as $place) {
            $place->setRelation('community', $communities->find($place->community_id));
        }

        $messages = [];
        foreach ($conversations as $conversation) {
            foreach ($messageIds[$conversation->id] as $id) {
                $message = $models['chat_message_id']->find($id);
                if ($message !== null) {
                    $messages[] = ['conversation' => $conversation, 'message' => $message];
                }
            }
        }

        return [array_map(static function (array $row) use ($spaces): array {
            $space = $spaces->find($row['space']);
            if ($space !== null) {
                $row['page']?->setRelation('space', $space);
                $row['page']?->setRelation('community', $space->community);
            }

            return ['line' => $row['line'], 'item' => $row['item'], 'page' => $row['page'], 'space' => $space];
        }, $found), $messages];
    }

    /**
     * What the checks of all the items need, read once
     *
     * @param  list<array{line: Notification, item: Post|Comment|ChatMessage, page: Post|CommunityResource|Event|Page|null, space: ?Space}>  $found
     * @param  list<array{conversation: Conversation, message: ChatMessage}>  $messages
     * @return array{communities: Collection<int, Community>, viewable: array<string, bool>, closed: array<string, true>, blocked: list<int>, blockedBy: list<int>, mutedSpaces: list<int>, mutedThreads: list<string>, reported: array<string, true>, mentions: array<string, true>}
     */
    private static function checks(User $user, array $found, array $messages): array
    {
        $toInt = static fn ($id): int => is_numeric($id) ? (int) $id : 0;
        $communities = [];
        $spaces = [];
        $about = [];
        $posts = [];
        $roots = [];
        $lessons = [];
        foreach ($found as ['item' => $item, 'page' => $page, 'space' => $space]) {
            if ($space !== null) {
                $spaces[$space->id] = $space;
                $communities[$space->community->id] = $space->community;
            }
            foreach ([$item, $page, $item instanceof Post ? null : $item->parent] as $model) {
                if ($model !== null && ! $model instanceof Page) {
                    $about[] = $model;
                }
            }
            if ($page instanceof Post) {
                $posts[] = $page->id;
            } elseif ($page instanceof Page && $space !== null) {
                $lessons[] = [$user, $page];
            } elseif ($item instanceof ChatMessage) {
                $roots[] = $item->parent_id ?? $item->id;
            }
        }

        $writers = [];
        foreach ($messages as ['message' => $message]) {
            $about[] = $message;
            $writers[] = $message->author_id;
        }

        if ($spaces !== []) {
            $user->load(['communities', 'accessGroups']);
        }
        $viewable = $spaces === [] ? [] : CommunityRoles::withKnownAdminsIn($communities, [$user->id], static function () use ($user, $spaces): array {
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
        // The members that the reader blocked, and the writers of the messages who blocked the reader
        $blocks = DB::table('user_blocks')
            ->where('blocker_id', $user->id)
            ->when($writers !== [], static fn (QueryBuilder $query) => $query->orWhere(static fn (QueryBuilder $other) => $other->where('blocked_id', $user->id)->whereIn('blocker_id', array_unique($writers))))
            ->get(['blocker_id', 'blocked_id']);

        return [
            'communities' => new Collection($communities),
            'viewable' => $viewable,
            'closed' => LessonCommentAccess::closedAmong($lessons),
            'blocked' => array_values($blocks->where('blocker_id', $user->id)->pluck('blocked_id')->map($toInt)->all()),
            'blockedBy' => array_values($blocks->where('blocked_id', $user->id)->pluck('blocker_id')->map($toInt)->all()),
            'mutedSpaces' => $spaces === [] ? [] : array_values(NotificationSpaceLevel::query()->where('user_id', $user->id)->whereIn('space_id', array_keys($spaces))->where('level', KnowiiSpaceNotificationLevel::None->value)->pluck('space_id')->map($toInt)->all()),
            'mutedThreads' => array_values($mutedThreads),
            'reported' => ModerationCases::openAmong($about),
            'mentions' => self::mentionsOf($user, $found),
        ];
    }

    /**
     * The items that mention the member now, with the keys of ModerationCases::itemKey(). One query, for the lines about a mention
     *
     * @param  list<array{line: Notification, item: Post|Comment|ChatMessage, page: Post|CommunityResource|Event|Page|null, space: ?Space}>  $found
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
    private static function threadOf(Post|Comment|ChatMessage $item, Post|CommunityResource|Event|Page|null $page): string
    {
        return match (true) {
            $item instanceof ChatMessage => 'message:'.($item->parent_id ?? $item->id),
            $page instanceof CommunityResource => 'resource:'.$page->id,
            $page instanceof Event => 'event:'.$page->id,
            $page instanceof Page => 'page:'.$page->id,
            default => 'post:'.($page->id ?? $item->id),
        };
    }
}
