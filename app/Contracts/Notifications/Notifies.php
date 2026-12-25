<?php

namespace App\Contracts\Notifications;

use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventNotice;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Report;

/**
 * Tells the members that a new post, comment, chat message, lesson or event is about (#1474, #1475, ADR 0042). Callers never
 * write notification rows: they call notify() after they wrote the item, and the action holds every rule.
 */
interface Notifies
{
    /**
     * Queue the notifications of a new item: the level 1 rows (a reply, a mention) at once, and the level 2 rows
     * ("Following") by chunks. The fan-out of a new post waits 5 minutes (design 6.11) unless `$now` says to send it at
     * once. It does nothing inside Notify::silenced(), for a direct message, or for an item that is older than 15 minutes
     * (an event has no such guard: a draft can be old, and its publication is news; the action calls this once, at the
     * first publication, #1513).
     * The jobs run on the queue `notifications`, after the commit of the caller.
     */
    public function notify(Post|Comment|ChatMessage|Page|Event $item, bool $now = false): void;

    /**
     * Write the level 1 rows of a new item now. The queued job calls this: callers use notify().
     */
    public function deliver(Post|Comment|ChatMessage $item): void;

    /**
     * Write the level 2 rows of one chunk of recipients now, and queue the next chunk when this one was full. The queued
     * job calls this: callers use notify().
     *
     * @param  ?list<int>  $excluded  the members who get a level 1 row for the item; null: read them now
     * @param  int  $after  the id of the last member of the chunk before
     * @param  ?int  $size  the members of a chunk (default 500)
     */
    public function fanOut(Post|Comment|ChatMessage|Page|Event $item, ?array $excluded = null, int $after = 0, ?int $size = null): void;

    /**
     * Queue the lines of a moment of an event for the members who answered it (#1482, ADR 0080): a change (`$change`
     * says which), a reminder, the replay. At once, on the queue `notifications`, after the commit of the caller. Never
     * for `$actorId`, the person who made the change. It does nothing inside Notify::silenced().
     */
    public function notifyAnswers(Event $event, KnowiiEventNotice $notice, ?int $actorId = null, ?KnowiiEventChange $change = null): void;

    /**
     * Write the lines of one chunk of the answers now, and queue the next chunk when this one was full. The queued job
     * calls this: callers use notifyAnswers().
     *
     * @param  string  $startsAt  the start of the event when the moment happened (ISO 8601)
     * @param  int  $after  the id of the last member of the chunk before
     * @param  ?int  $size  the answers of a chunk (default 500)
     */
    public function deliverAnswers(Event $event, KnowiiEventNotice $notice, ?KnowiiEventChange $change, ?int $actorId, string $startsAt, int $after = 0, ?int $size = null): void;

    /**
     * Queue the lines and the emails about closed moderation cases (#1480, ADR 0081): to the author of the content when the
     * decision removed the content or the author, and to each reporter. The lines of the team about new reports on these cases
     * go. On the queue `notifications`, after the commit of the caller. Notify::silenced() does not stop it: a person has the right to read a decision about them.
     *
     * @param  list<int>  $caseIds
     */
    public function notifyModeration(array $caseIds): void;

    /**
     * Write the lines and queue the emails of these cases now. The queued job calls this: callers use notifyModeration().
     *
     * @param  list<int>  $caseIds
     */
    public function deliverModeration(array $caseIds): void;

    /**
     * Queue the lines about a new report for the people who may decide on its case (#1480, ADR 0081), but not for the person
     * who sent it. On the queue `notifications`, after the commit of the caller. It does nothing inside Notify::silenced(). A
     * mute of the space and a block of the reporter do not stop it: the person is told because they moderate the community.
     */
    public function notifyReport(Report $report): void;

    /**
     * Write the lines about this report now. The queued job calls this: callers use notifyReport().
     */
    public function deliverReport(int $reportId): void;
}
