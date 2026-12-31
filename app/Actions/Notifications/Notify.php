<?php

namespace App\Actions\Notifications;

use App\Constants;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiNotificationKind;
use App\Events\Notifications\NotificationsChanged;
use App\Jobs\FanOutNotifications;
use App\Jobs\NotifyEventAnswers;
use App\Jobs\TellAboutModerationCases;
use App\Jobs\TellAboutNewReport;
use App\Jobs\WriteNotifications;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\User;
use App\Support\ModerationNotices;
use App\Support\NotificationAccess;
use App\Support\NotificationItem;
use App\Support\NotificationMailWaits;
use App\Support\SessionChat;
use App\Support\SpaceNotificationLevels;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * The one place that decides who is told, and writes the rows (#1474, ADR 0042, design 3, 6.6, 6.8, 6.9, 6.10).
 *
 * - `post_comment`: a first-level comment on a post tells the author of the post. Subject: the comment.
 * - `event_comment`: a first-level comment on an event tells the host of the event (#1516). Subject: the comment.
 * - `comment_reply`: a reply to a comment tells the author of that comment. Subject: the reply.
 * - `mention`: a mention in a post, a comment or a chat message tells the mentioned member. Subject: the item. In the chat of a
 *   session (#1935), a member who may join and is not in the room.
 *
 * One row per recipient and per item. When one comment gives a member several reasons, the order is mention, reply,
 * comment. Nobody is told about their own action, nor about an edit (the update actions never call this), nor when
 * they cannot view the item, nor when they blocked the author. While the member has an unread row for the same thing,
 * a new comment bundles into it (the row says "New" again) instead of adding a row. Mentions do not bundle, and three
 * unread mention rows from one author in an hour are the most a member gets from them: one more mention makes the newest of
 * these rows "New" again, and causes no email.
 *
 * Level 2, "Following" (#1475), has six kinds, all written by fanOut() in chunks of 500 members, one queued job per chunk
 * (LevelTwoFanOut holds the audience, LevelTwoWriter the bulk writes):
 *
 * - `thread_comment`: a new comment in a post thread tells the members who follow the thread.
 * - `thread_reply`: a new reply in a chat thread tells the members who follow the thread.
 * - `space_post`: a new post in a discussion space tells the members whose level for the space is "Everything", after 5 minutes.
 * - `space_chat`: a new first-level message in a chat space tells the members who chose "Everything" for it.
 * - `lesson_new`: a new lesson in a course tells the members who started the course.
 * - `event_new`: the first publication of an event tells the members whose level for the events space is "Everything",
 *   after 5 minutes (#1513, ADR 0053). One row per member and event: they do not bundle.
 *
 * A member who gets a level 1 row for the item gets no level 2 row for it. A muted space or thread gives the member nothing
 * at any level: the level 1 kinds respect it too. Reactions give nothing.
 *
 * The members who answered an event (#1482, ADR 0080) are told by notifyAnswers(), with the job NotifyEventAnswers and
 * EventAnswerFanOut: `event_changed` (Yes and Replay only), `event_reminder_24h` and `event_reminder_1h` (Yes),
 * `event_replay` (Replay only, level 1) and `event_replay_yes` (Yes, level 2). These lines have no author.
 *
 * Callers use notify(): it queues the jobs on the queue `notifications`, after the commit of the caller. The jobs call
 * deliver() and fanOut(). Imports and seeders wrap their work in Notify::silenced().
 */
final class Notify implements Notifies
{
    /**
     * A new item joins an open line (bundle(), and a new report on a case: ModerationNotices)
     */
    public const string BUNDLE = <<<'SQL'
        update notifications
        set actor_id = :actor, seen_at = null, updated_at = :now,
            unseen_since = case when seen_at is null then least(unseen_since, cast(:older as timestamp)) else cast(:date as timestamp) end
        where id = :id
        SQL;

    /**
     * One more mention of a person who reached the storm cap (renew())
     */
    private const string RENEW = <<<'SQL'
        update notifications
        set unseen_since = case when seen_at is null then unseen_since end, seen_at = null, updated_at = :now
        where id = :id
        SQL;

    /**
     * How many silenced() callbacks are running: bigger than 0 means silence
     */
    private static int $silencedDepth = 0;

    /**
     * Run the callback without any notification: imports, seeders, bulk actions (design 6.10).
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    final public static function silenced(Closure $callback)
    {
        self::$silencedDepth++;

        try {
            return $callback();
        } finally {
            self::$silencedDepth--;
        }
    }

    final public static function isSilenced(): bool
    {
        return self::$silencedDepth > 0;
    }

    final public function notify(Post|Comment|ChatMessage|Page|Event $item, bool $now = false): void
    {
        if (self::isSilenced()) {
            return;
        }
        // No notifications for direct messages (a later slice)
        if ($item instanceof ChatMessage && $item->isDirectMessage()) {
            return;
        }
        // An event is told at its first publication (#1513): a draft can be old, so the age guard does not apply. No level 1
        // row (no reply, no mention); the job reads the event again after the wait (still published, not started)
        if ($item instanceof Event) {
            $fanOut = FanOutNotifications::dispatch($item);
            if (! $now) {
                $fanOut->delay(now()->addMinutes(Constants::NOTIFICATIONS_POST_FANOUT_DELAY_MINUTES));
            }

            return;
        }
        // The second guard: an item that is old at the moment of the event is history, not news
        if ($item->created_at->lt(now()->subMinutes(Constants::NOTIFICATIONS_ITEM_MAX_AGE_MINUTES))) {
            return;
        }

        // Level 1: a reply, a mention (a page has neither)
        if (! $item instanceof Page) {
            WriteNotifications::dispatch($item);
        }

        // Level 2: the followers of the thread, the members at "Everything", the members of the course. The job decides if
        // the item gives a kind (the space type is its to read). A new post waits 5 minutes: an edit inside the wait
        // changes the content and tells nobody, a deletion inside the wait tells nobody (design 6.11)
        if (($item instanceof Comment && $item->post_id === null) || ($item instanceof Page && $item->isSection()) || ($item instanceof ChatMessage && $item->isOfSession())) {
            return;
        }
        $fanOut = FanOutNotifications::dispatch($item);
        if ($item instanceof Post && ! $now) {
            $fanOut->delay(now()->addMinutes(Constants::NOTIFICATIONS_POST_FANOUT_DELAY_MINUTES));
        }
    }

    final public function fanOut(Post|Comment|ChatMessage|Page|Event $item, ?array $excluded = null, int $after = 0, ?int $size = null): void
    {
        $fanOut = app(LevelTwoFanOut::class);
        $kind = $fanOut->kindOf($item);
        if ($kind === null) {
            return;
        }

        $size ??= Constants::NOTIFICATIONS_FANOUT_CHUNK;
        $excluded ??= $item instanceof Page || $item instanceof Event ? [] : array_keys($this->reasons($item));

        $next = $fanOut->chunk($item, $kind, $excluded, $after, $size);
        if ($next !== null) {
            FanOutNotifications::dispatch($item, $excluded, $next, $size);
        }
    }

    final public function notifyAnswers(Event $event, KnowiiEventNotice $notice, ?int $actorId = null, ?KnowiiEventChange $change = null): void
    {
        if (self::isSilenced()) {
            return;
        }

        NotifyEventAnswers::dispatch($event, $notice, $notice === KnowiiEventNotice::Changed ? $change : null, $actorId, $event->starts_at->toIso8601String());
    }

    final public function deliverAnswers(Event $event, KnowiiEventNotice $notice, ?KnowiiEventChange $change, ?int $actorId, string $startsAt, int $after = 0, ?int $size = null): void
    {
        $size ??= Constants::NOTIFICATIONS_FANOUT_CHUNK;

        $next = app(EventAnswerFanOut::class)->chunk($event, $notice, $change, $actorId, $startsAt, $after, $size);
        if ($next !== null) {
            NotifyEventAnswers::dispatch($event, $notice, $change, $actorId, $startsAt, $next, $size);
        }
    }

    final public function notifyModeration(array $caseIds): void
    {
        if ($caseIds !== []) {
            TellAboutModerationCases::dispatchInGroups($caseIds);
        }
    }

    final public function deliverModeration(array $caseIds): void
    {
        // A closed case waits for nobody: the lines about its new reports go first
        app(PrunesNotifications::class)->forModerationCases($caseIds);
        ModerationCase::query()->with('community')->whereKey($caseIds)->orderBy('id')->get()->each(ModerationNotices::tell(...));
    }

    final public function notifyReport(Report $report): void
    {
        if (! self::isSilenced()) {
            TellAboutNewReport::dispatch($report->id);
        }
    }

    final public function deliverReport(int $reportId): void
    {
        $report = Report::query()->find($reportId);
        if ($report !== null) {
            ModerationNotices::tellTeam($report);
        }
    }

    final public function deliver(Post|Comment|ChatMessage $item): void
    {
        if ($item instanceof ChatMessage && $item->isDirectMessage()) {
            return;
        }
        // A chat message is only soft-deleted: one that was deleted before the job ran tells nobody
        if ($item instanceof ChatMessage && $item->isDeleted()) {
            return;
        }

        $actorId = $item->author_id;
        if ($actorId === null) {
            return;
        }

        $reasons = $this->reasons($item);
        unset($reasons[$actorId]);
        if ($reasons === []) {
            return;
        }

        $community = $item->community;
        $space = NotificationItem::spaceOf($item);

        // A muted space or thread gives nothing, a reply and a mention included (design 1.2.10, 2.2.6)
        foreach (SpaceNotificationLevels::mutedAmong($space, NotificationItem::threadOf($item), array_keys($reasons)) as $mutedId) {
            unset($reasons[$mutedId]);
        }
        if ($reasons === []) {
            return;
        }

        // A member who blocked the author gets nothing (ADR 0028, design 6.9)
        $blockers = DB::table('user_blocks')->where('blocked_id', $actorId)->whereIn('blocker_id', array_keys($reasons))->pluck('blocker_id')->all();

        $recipients = User::query()->with(['communities', 'accessGroups'])->whereIn('id', array_keys($reasons))->get();
        // Nobody is told about a comment that a quiz keeps from them, a mention included (#1440)
        $closed = NotificationAccess::closedByQuiz($recipients, $item);
        if ($item instanceof ChatMessage && $item->event !== null) {
            $recipients = SessionChat::awayFrom($item->event, $recipients);
        }
        foreach (NotificationAccess::viewers($recipients, $community, $space) as $recipient) {
            if (in_array($recipient->id, $blockers, true) || isset($closed[$recipient->id])) {
                continue;
            }

            $this->write($recipient, $reasons[$recipient->id], $item, $community, $space, $actorId);
        }
    }

    /**
     * The members to tell and their reason, by user id. One reason per member: mention first, then reply, then comment
     * (on a post, on an event for its host, or on a lesson for the person who answers for it).
     *
     * @return array<int, KnowiiNotificationKind>
     */
    private function reasons(Post|Comment|ChatMessage $item): array
    {
        $reasons = [];
        $add = static function (?int $userId, KnowiiNotificationKind $kind) use (&$reasons): void {
            if ($userId !== null && ! isset($reasons[$userId])) {
                $reasons[$userId] = $kind;
            }
        };

        foreach ($item->mentions()->pluck('user_id') as $userId) {
            $add(is_numeric($userId) ? (int) $userId : null, KnowiiNotificationKind::Mention);
        }

        if ($item instanceof Comment) {
            if ($item->parent_id !== null) {
                $add($item->parent?->author_id, KnowiiNotificationKind::CommentReply);
            } elseif ($item->post_id !== null) {
                $add($item->post?->author_id, KnowiiNotificationKind::PostComment);
            } elseif ($item->event_id !== null) {
                // The host as `host_id` says: deliver() then checks that the host can still read the space
                $add($item->event?->host_id, KnowiiNotificationKind::EventComment);
            } elseif ($item->page !== null) {
                $add(self::answersFor($item->page), KnowiiNotificationKind::LessonComment);
            }
        }

        return $reasons;
    }

    /**
     * Who gets the comments of a lesson (#1440, ADR 0097): its author, while this person manages the lessons of the space, else
     * the owner of the community. So a comment always has somebody
     */
    private static function answersFor(Page $page): int
    {
        $author = $page->author;

        return $author !== null && Gate::forUser($author)->allows('managePages', $page->space) ? $author->id : $page->community->owner_id;
    }

    private function write(User $recipient, KnowiiNotificationKind $kind, Post|Comment|ChatMessage $item, Community $community, ?Space $space, int $actorId): void
    {
        $column = match (true) {
            $item instanceof Post => 'post_id',
            $item instanceof Comment => 'comment_id',
            default => 'chat_message_id',
        };

        // A retry of the job never writes a second row for the same item
        if (Notification::query()->where('user_id', $recipient->id)->where('kind', $kind->value)->where($column, $item->id)->exists()) {
            return;
        }

        if ($kind === KnowiiNotificationKind::Mention) {
            $lines = $this->unreadMentionsOf($recipient, $actorId);
            // No more lines, but one is "New" again: an answer that starts with "@username" (#1584) is never silent. The newest
            // line of the same thread, because the new mention is below it; else the newest line.
            // A line that is deleted at this moment leaves its place to a new one
            if ($lines->count() >= Constants::NOTIFICATIONS_MENTION_CAP && $this->renew($this->lineOfThread($lines, $item) ?? $lines->firstOrFail(), $recipient)) {
                return;
            }
        }

        $dedupeKey = $this->dedupeKey($kind, $item, $column);
        if ($kind !== KnowiiNotificationKind::Mention) {
            $open = $this->openRow($recipient, $dedupeKey);
            // A line whose last item is deleted at this moment is gone: the new item then gets its own line
            if ($open !== null && $this->bundle($open, $actorId, $recipient, $community, $item)) {
                return;
            }
        }

        try {
            $row = DB::transaction(static function () use ($recipient, $kind, $item, $community, $space, $actorId, $column, $dedupeKey): Notification {
                $row = Notification::create([
                    'user_id' => $recipient->id,
                    'community_id' => $community->id,
                    'space_id' => $space?->id,
                    'kind' => $kind,
                    'actor_id' => $actorId,
                    $column => $item->id,
                    'dedupe_key' => $dedupeKey,
                    'unseen_since' => $item->created_at,
                ]);
                NotificationMailWaits::add($recipient->id);

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            // Another job wrote the open row first (one open row per member and thing): join it
            $open = $this->openRow($recipient, $dedupeKey);
            if ($open !== null && $kind !== KnowiiNotificationKind::Mention) {
                $this->bundle($open, $actorId, $recipient, $community, $item);
            }

            return;
        }

        NotificationsChanged::dispatch($recipient->cuid, $community->cuid, $row->cuid);
    }

    /**
     * The thing that rows bundle on: the post, the event or the lesson for a comment, the parent comment for a reply, the item for a
     * mention
     */
    private function dedupeKey(KnowiiNotificationKind $kind, Post|Comment|ChatMessage $item, string $column): string
    {
        return match ($kind) {
            KnowiiNotificationKind::PostComment => 'post_comment:post:'.($item instanceof Comment ? $item->post_id : $item->id),
            // One open row per event, never one for every event (#1516)
            KnowiiNotificationKind::EventComment => 'event_comment:event:'.($item instanceof Comment ? $item->event_id : $item->id),
            // One open row per lesson (#1440)
            KnowiiNotificationKind::LessonComment => 'lesson_comment:page:'.($item instanceof Comment ? $item->page_id : $item->id),
            KnowiiNotificationKind::CommentReply => 'comment_reply:comment:'.($item instanceof Comment ? $item->parent_id : $item->id),
            KnowiiNotificationKind::Mention => 'mention:'.$column.':'.$item->id,
            // The level 2 kinds are written by fanOut(), not here
            default => throw new LogicException('The kind '.$kind->value.' is not a level 1 kind'),
        };
    }

    private function openRow(User $recipient, string $dedupeKey): ?Notification
    {
        return Notification::query()->where('user_id', $recipient->id)->where('dedupe_key', $dedupeKey)->whereNull('read_at')->first();
    }

    /**
     * A new comment on a thing with an unread row: the last author changes, the line is "New" again, and it moves up
     * the list. The subject stays the first comment that the member did not read (design 6.6).
     *
     * `unseen_since` keeps the older date while the line is not seen, and takes the date of the comment when it was seen. One
     * statement, on the row as it is at that moment: two jobs give the right date in any order.
     *
     * @return bool whether the line was still there
     */
    private function bundle(Notification $open, int $actorId, User $recipient, Community $community, Post|Comment|ChatMessage $item): bool
    {
        $isJoined = DB::transaction(static function () use ($open, $actorId, $recipient, $item): bool {
            // The accounts first, as each path that takes the row of the mail that waits (ADR 0084, point 36)
            User::query()->whereKey([$actorId, $recipient->id])->orderBy('id')->lock('for key share')->pluck('id');
            if (DB::update(self::BUNDLE, ['actor' => $actorId, 'now' => now(), 'older' => $item->created_at, 'date' => $item->created_at, 'id' => $open->id]) === 0) {
                return false;
            }
            NotificationMailWaits::add($recipient->id);

            return true;
        });
        if ($isJoined) {
            NotificationsChanged::dispatch($recipient->cuid, $community->cuid, $open->cuid);
        }

        return $isJoined;
    }

    /**
     * A mention over the storm cap: the line is "New" again and moves up the list, with the mention that it has. It causes no
     * email (ADR 0084): `unseen_since` stays for a line that waits for its email, and it goes for a line that the member saw,
     * because the mention of that line needs no email any more.
     *
     * @return bool whether the line was still there
     */
    private function renew(Notification $line, User $recipient): bool
    {
        $isRenewed = DB::update(self::RENEW, ['now' => now(), 'id' => $line->id]) > 0;
        if ($isRenewed) {
            // The mentions of one person can be in several communities
            NotificationsChanged::dispatch($recipient->cuid, $line->loadMissing('community')->community->cuid, $line->cuid);
        }

        return $isRenewed;
    }

    /**
     * The first of these lines whose item is in the thread of the new item
     *
     * @param  Collection<int, Notification>  $lines
     */
    private function lineOfThread(Collection $lines, Post|Comment|ChatMessage $item): ?Notification
    {
        $thread = NotificationItem::threadOf($item);
        if ($thread === null) {
            return null;
        }

        return $lines->loadMissing(['post', 'comment', 'chatMessage'])->first(static function (Notification $line) use ($thread): bool {
            $other = $line->post ?? $line->comment ?? $line->chatMessage;

            return $other !== null && NotificationItem::threadOf($other) === $thread;
        });
    }

    /**
     * Storm cap (design 6.10.2): the unread mention rows from the same author, less than one hour old, newest first
     *
     * @return Collection<int, Notification>
     */
    private function unreadMentionsOf(User $recipient, int $actorId): Collection
    {
        return Notification::query()
            ->where('user_id', $recipient->id)
            ->where('kind', KnowiiNotificationKind::Mention->value)
            ->where('actor_id', $actorId)
            ->whereNull('read_at')
            ->where('created_at', '>', now()->subMinutes(Constants::NOTIFICATIONS_MENTION_CAP_MINUTES))
            ->orderByDesc('id')
            ->get();
    }
}
