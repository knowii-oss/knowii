<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Event;
use App\Models\Notification;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\Films\FilmMessages;
use App\Support\NotificationAccess;
use App\Support\NotificationEvents;
use App\Support\NotificationLines;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the rows that must go (#1474, ADR 0042, design 6.8, 6.9). The database cascades cover a deleted space,
 * community, event and account. This action covers the rest: access that changed, a member who left, a block,
 * a chat message, post or comment that is only a marker (a soft delete), and an item that a line with other items holds: the
 * line stays with the others, so the item goes through this action before its row does.
 */
final class PruneNotifications implements PrunesNotifications
{
    /**
     * A block and a delete can meet on the lines of a member
     */
    private const int ATTEMPTS = 3;

    final public function forAccess(Community $community, ?Space $space = null): int
    {
        $rows = Notification::query()->where('community_id', $community->id);

        if ($space !== null) {
            $rows->where('space_id', $space->id);
        } else {
            $rows->whereIn('space_id', $community->spaces()->where('visibility', KnowiiSpaceVisibility::Groups->value)->select('id'));
        }

        // The follows and the levels of the members who lost the access go too (#1475): only the rows count here
        NotificationAccess::pruneChoices($community, $space);

        // The rows about a new report have no space (#1480): their rule reads the role, the right and the space of the case. The
        // ones about a full storage (#1909) and a full community (#1910) have none either: their rule reads the role
        return NotificationAccess::prune($rows)
            + NotificationAccess::prune(self::ofNewReports()->where('community_id', $community->id))
            + NotificationAccess::prune(Notification::query()->whereIn('kind', [KnowiiNotificationKind::Storage->value, KnowiiNotificationKind::MemberPlaces->value])->where('community_id', $community->id));
    }

    final public function forMember(User $member, Community $community): int
    {
        // Their choices in this community go with them (#1475, ADR 0042)
        NotificationFollow::query()->where('user_id', $member->id)->where('community_id', $community->id)->delete();
        NotificationSpaceLevel::query()->where('user_id', $member->id)->whereIn('space_id', $community->spaces()->select('id'))->delete();
        NotificationEmailCommunityStop::query()->where('user_id', $member->id)->where('community_id', $community->id)->delete();

        // The lines about a decision on a report stay (#1480), and the one about a replay that they went out of (#1941): the person reads them also
        // after they left
        return $this->delete(Notification::query()->where('community_id', $community->id)->where('user_id', $member->id)->whereNotIn('kind', array_column(KnowiiNotificationKind::ofFormerMembers(), 'value')));
    }

    final public function forModerationCases(array $caseIds): int
    {
        return $caseIds === [] ? 0 : NotificationAccess::prune(self::ofNewReports()->whereIn('moderation_case_id', $caseIds));
    }

    final public function forBlock(User $blocker, User $blocked): int
    {
        return DB::transaction(function () use ($blocker, $blocked): int {
            // The lines that also hold items of other members stay with them
            NotificationEvents::changed(NotificationLines::keepWithoutBlocked($blocker, $blocked), isNews: false);

            // A kept place stays (#2064): its line names nobody then. toBase: the date of the line orders the list
            Notification::query()->where('user_id', $blocker->id)->where('kind', KnowiiNotificationKind::CohortPlace->value)->where('actor_id', $blocked->id)->toBase()->update(['actor_id' => null]);

            // "Caused": the last author of the row, or the author of its item (the first comment that the member did not read)
            return $this->delete(Notification::query()->where('user_id', $blocker->id)->where(function (Builder $query) use ($blocked): void {
                $query->where('actor_id', $blocked->id)
                    ->orWhereIn('post_id', Post::query()->where('author_id', $blocked->id)->select('id'))
                    ->orWhereIn('comment_id', Comment::query()->where('author_id', $blocked->id)->select('id'))
                    ->orWhereIn('chat_message_id', ChatMessage::query()->where('author_id', $blocked->id)->select('id'))
                    ->orWhereIn('page_id', Page::query()->where('author_id', $blocked->id)->select('id'))
                    // The "new event" rows of the events that the blocked member hosts (#1513) or created for another host (ADR
                    // 0053 point 5). The rows of the own answer of the blocker stay (#1482, events design 7.7): they never
                    // name the host
                    ->orWhere(static fn (Builder $inner) => $inner->where('kind', KnowiiNotificationKind::EventNew->value)
                        ->whereIn('event_id', Event::query()->where(static fn (Builder $events) => $events->where('host_id', $blocked->id)->orWhere('created_by', $blocked->id))->select('id')));
            }));
        }, self::ATTEMPTS);
    }

    final public function forChatMessage(int $chatMessageId): int
    {
        // A marker loses its follows (ADR 0043)
        NotificationFollow::query()->where('chat_message_id', $chatMessageId)->delete();

        return $this->withoutItems('chat_message_id', [$chatMessageId]);
    }

    final public function forPosts(array $postIds): int
    {
        if ($postIds === []) {
            return 0;
        }
        // A marker loses its follows (ADR 0043)
        NotificationFollow::query()->whereIn('post_id', $postIds)->delete();

        return $this->withoutItems('post_id', $postIds);
    }

    final public function forComments(array $commentIds): int
    {
        return $commentIds === [] ? 0 : $this->withoutItems('comment_id', $commentIds);
    }

    final public function forCommentsOfPosts(array $postIds): int
    {
        return $this->withCommentsOf('post_id', $postIds);
    }

    final public function forCommentsOfPages(array $pageIds): int
    {
        return $this->withCommentsOf('page_id', $pageIds);
    }

    final public function forPages(array $pageIds): int
    {
        return $pageIds === [] ? 0 : $this->withoutItems('page_id', $pageIds);
    }

    final public function forChatMessages(array $chatMessageIds): int
    {
        if ($chatMessageIds === []) {
            return 0;
        }
        // A marker loses its follows (ADR 0043)
        NotificationFollow::query()->whereIn('chat_message_id', $chatMessageIds)->delete();

        return $this->withoutItems('chat_message_id', $chatMessageIds);
    }

    final public function forDraftEvent(Event $event): int
    {
        // Every row of the event: "new event" and the rows of the members who answered (#1482)
        return $this->delete(Notification::query()->where('event_id', $event->id));
    }

    final public function forEventReminders(Event $event): int
    {
        return $this->delete(Notification::query()->where('event_id', $event->id)->whereIn('kind', [KnowiiNotificationKind::EventReminder24h->value, KnowiiNotificationKind::EventReminder1h->value]));
    }

    final public function forEventReplay(Event $event): int
    {
        return $this->delete(Notification::query()->where('event_id', $event->id)->whereIn('kind', [KnowiiNotificationKind::EventReplay->value, KnowiiNotificationKind::EventReplayYes->value]));
    }

    final public function forEventFilm(Event $event, ?string $key = null): int
    {
        $lines = Notification::query()->where('event_id', $event->id)->where('kind', KnowiiNotificationKind::EventRecording->value);

        return $this->delete($key === null
            ? $lines->whereNotIn('dedupe_key', [FilmMessages::KEY_OF_REQUESTS.$event->id, FilmMessages::KEY_OF_NEXT.$event->id, FilmMessages::KEY_OF_OUT.$event->id])
            : $lines->where('dedupe_key', $key.$event->id));
    }

    final public function forAnswer(User $member, Event $event, ?KnowiiEventAnswer $answer): int
    {
        $kept = $answer === null ? [] : array_values(array_filter(array_map(static fn (KnowiiEventNotice $notice): ?KnowiiNotificationKind => $notice->kindFor($answer), KnowiiEventNotice::cases())));
        $gone = array_values(array_map(
            static fn (KnowiiNotificationKind $kind): string => $kind->value,
            array_filter(KnowiiNotificationKind::ofEventAnswers(), static fn (KnowiiNotificationKind $kind): bool => ! in_array($kind, $kept, true)),
        ));

        return $gone === [] ? 0 : $this->delete(Notification::query()->where('user_id', $member->id)->where('event_id', $event->id)->whereIn('kind', $gone));
    }

    final public function forFormerHost(Event $event, int $formerHostId): int
    {
        return $this->delete(Notification::query()
            ->where('user_id', $formerHostId)
            ->where('kind', KnowiiNotificationKind::EventComment->value)
            ->whereIn('comment_id', Comment::query()->select('id')->where('event_id', $event->id)));
    }

    final public function forMutedSpace(User $member, Space $space): int
    {
        return $this->delete(Notification::query()->where('user_id', $member->id)->where('space_id', $space->id)->whereNull('read_at')->whereNotIn('kind', KnowiiNotificationKind::ofOwnReplay()));
    }

    final public function forMutedThread(User $member, Post|ChatMessage $thread): int
    {
        // The rows of a space are not about one thread: the ones that a new post or message in the space bundles stay
        $rows = Notification::query()
            ->where('user_id', $member->id)
            ->whereNull('read_at')
            ->whereNotIn('kind', [KnowiiNotificationKind::SpacePost->value, KnowiiNotificationKind::SpaceChat->value, KnowiiNotificationKind::LessonNew->value, KnowiiNotificationKind::EventNew->value]);

        return $this->delete($thread instanceof Post
            ? $rows->where(function (Builder $query) use ($thread): void {
                $query->where('post_id', $thread->id)->orWhereIn('comment_id', Comment::query()->where('post_id', $thread->id)->select('id'));
            })
            : $rows->where(function (Builder $query) use ($thread): void {
                $query->where('chat_message_id', $thread->id)->orWhereIn('chat_message_id', ChatMessage::query()->where('parent_id', $thread->id)->select('id'));
            }));
    }

    /**
     * Every comment of these items goes with them. A line about a comment holds items of one post, or of one lesson, only: no
     * line has an item that is left
     *
     * @param  'post_id'|'page_id'  $column
     * @param  list<int>  $ids
     */
    private function withCommentsOf(string $column, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($column, $ids): int {
            // The comments first, then the lines (NotificationLines). In the database: a post can have thousands of comments
            $comments = Comment::query()->whereIntegerInRaw($column, $ids)->select('id');
            DB::query()->fromSub((clone $comments)->orderBy('id')->lockForUpdate(), 'held')->count();

            return $this->delete(Notification::query()->whereIn('comment_id', $comments));
        });
    }

    /**
     * The items go: a line that holds other items stays with them (NotificationLines), any other line about them goes
     *
     * @param  'post_id'|'comment_id'|'chat_message_id'|'page_id'  $column
     * @param  list<int>  $ids
     */
    private function withoutItems(string $column, array $ids): int
    {
        return DB::transaction(function () use ($column, $ids): int {
            // No name in the event: a line that lost an item is no news, so the open pages say nothing
            NotificationEvents::changed(NotificationLines::keepWithout($column, $ids), isNews: false);

            return $this->delete(Notification::query()->whereIntegerInRaw($column, $ids));
        });
    }

    /**
     * @return Builder<Notification>
     */
    private static function ofNewReports(): Builder
    {
        return Notification::query()->where('kind', KnowiiNotificationKind::ReportNew->value);
    }

    /**
     * @param  Builder<Notification>  $rows
     */
    private function delete(Builder $rows): int
    {
        // In the order of the ids, as every action that locks lines
        $found = (clone $rows)->orderBy('notifications.id')->lockForUpdate()->get(['notifications.id', 'notifications.cuid', 'notifications.user_id', 'notifications.community_id']);
        if ($found->isEmpty()) {
            return 0;
        }

        Notification::query()->whereIntegerInRaw('id', $found->modelKeys())->delete();
        NotificationEvents::changed($found);

        return $found->count();
    }
}
