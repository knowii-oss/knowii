<?php

namespace App\Contracts\Notifications;

use App\Enums\KnowiiEventAnswer;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Event;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;

/**
 * Deletes the notification rows that must go when access or relations change (#1474, ADR 0042, design 6.8, 6.9).
 */
interface PrunesNotifications
{
    /**
     * The rows of the "groups" spaces of the community (or of one space) whose recipient cannot view the space any more, and
     * the rows of the community about a new report whose recipient may not decide on its case any more (#1480).
     */
    public function forAccess(Community $community, ?Space $space = null): int;

    /**
     * The member leaves or is removed: their rows in the community, with their follows, their levels and the stop of its
     * email. The rows about a decision on a report stay, and the rows about a new report go (#1480). The count is the one of the
     * rows.
     */
    public function forMember(User $member, Community $community): int;

    /**
     * Moderation cases changed (#1480): the rows about a new report that no longer stand go. That is every one of a closed
     * case, and of an open case the ones of the people whom it does not wait for: a report was withdrawn. Call it before a
     * case is deleted, else the cascade takes the rows and nobody gets the live update.
     *
     * @param  list<int>  $caseIds
     */
    public function forModerationCases(array $caseIds): int;

    /**
     * The blocker blocked the member: the rows that the blocked member caused for the blocker. A row that also holds items of
     * other members stays with them, so the block is written before this.
     */
    public function forBlock(User $blocker, User $blocked): int;

    /**
     * A chat message was deleted (it stays as a marker): the rows about it. As for forPosts(), a row that holds other
     * messages stays.
     */
    public function forChatMessage(int $chatMessageId): int;

    /**
     * Posts, comments, chat messages or lessons are deleted or become markers (#1344): the rows about them, with one event
     * per recipient. A row that holds other items stays with them, so call this before the items go. The database cascades
     * only cover the rows that really go, and they delete the whole row. The count is the one of the deleted rows.
     *
     * @param  list<int>  $postIds
     */
    public function forPosts(array $postIds): int;

    /**
     * @param  list<int>  $commentIds
     */
    public function forComments(array $commentIds): int;

    /**
     * @param  list<int>  $chatMessageIds
     */
    public function forChatMessages(array $chatMessageIds): int;

    /**
     * The comments of posts that go with them. Every item of their rows is in the post, so the rows go
     *
     * @param  list<int>  $postIds
     */
    public function forCommentsOfPosts(array $postIds): int;

    /**
     * The same for the comments of lessons and pages (#1440)
     *
     * @param  list<int>  $pageIds
     */
    public function forCommentsOfPages(array $pageIds): int;

    /**
     * @param  list<int>  $pageIds
     */
    public function forPages(array $pageIds): int;

    /**
     * An event went back to draft (#1513): its lines go, for every member ("new event", and the lines of the members who
     * answered it, #1482). A draft is for its host, the owner and the admins.
     */
    public function forDraftEvent(Event $event): int;

    /**
     * The event moved or was cancelled (#1482): its reminders go, for every member. The line of the change replaces them,
     * and a reminder for the new start comes at its time.
     */
    public function forEventReminders(Event $event): int;

    /**
     * An event whose replay was told moved to a later time (#1936): the lines of that replay go, for every member. It is a new
     * session, and its own replay tells its members.
     */
    public function forEventReplay(Event $event): int;

    /**
     * The film of the event was published, removed or tried again, or a new one is on its way (#1940): the lines about the one of before
     * go, for the people who run the event.
     *
     * @param  ?string  $key  Only the line of this kind: about the people who did not agree, which goes with the last answer, or about the newer
     *                        film (FilmMessages::KEY_OF_REQUESTS, KEY_OF_NEXT). Null: every other one that waits for a decision
     */
    public function forEventFilm(Event $event, ?string $key = null): int;

    /**
     * The member changed or cleared their answer to the event (#1482): their lines of the event that the new answer does
     * not give go (Replay only keeps the change and the replay, No and no answer keep nothing).
     */
    public function forAnswer(User $member, Event $event, ?KnowiiEventAnswer $answer): int;

    /**
     * The event has another host (#1516): the rows "commented on your event" of the former host for this event go. They
     * say "You host this event", which is not true any more, and their count would grow with the comments that the new
     * host is told about.
     */
    public function forFormerHost(Event $event, int $formerHostId): int;

    /**
     * The member muted the space (#1475): their open rows of that space go, at every level. The next ones are never written.
     * Not the rows about their own part in a replay (#1941): no mute holds these back.
     */
    public function forMutedSpace(User $member, Space $space): int;

    /**
     * The member muted a thread (#1475): their open rows about the thread go, at every level: the rows about the post and
     * its comments, or about the chat message and its replies.
     */
    public function forMutedThread(User $member, Post|ChatMessage $thread): int;
}
