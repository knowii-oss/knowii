<?php

namespace App\Http\Resources;

use App\Constants;
use App\Enums\KnowiiNotificationKind;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Post;
use App\Support\CohortMessages;
use App\Support\ContentPreview;
use App\Support\Films\FilmMessages;
use App\Support\MemberAlertMessages;
use App\Support\ModerationMessages;
use App\Support\OwnershipOffers;
use App\Support\Rooms\RoomSessions;
use App\Support\StorageMessages;
use Illuminate\Http\Request;

/**
 * A notification of the current member (#1474, ADR 0042). The row holds no text: the title and the excerpt come from
 * the live content, and the bundled authors from NotificationBundles. The list loads the relations of all its rows at
 * once, so serializing a page runs no query per row.
 *
 * @mixin Notification
 */
class NotificationResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Notification $notification */
        $notification = $this->resource;
        $community = $notification->community;
        $space = $notification->space;

        return [
            'cuid' => $notification->cuid,
            'kind' => $notification->kind,
            'level' => $notification->kind->level(),
            // The code that the client turns into the sentence "Why did I get this?" (#1475)
            'reason' => $notification->reason(),
            // For a thread that the member follows: why they follow it (wrote, replied, manual)
            'follow_reason' => $notification->getAttributes()['follow_reason'] ?? null,
            'community' => ['cuid' => $community->cuid, 'slug' => $community->slug, 'name' => $community->name],
            'space' => $space === null ? null : ['cuid' => $space->cuid, 'slug' => $space->slug, 'name' => $space->name, 'type' => $space->type],
            // The last author, or null when the account was deleted ("Deleted member")
            'actor' => $notification->actor?->toResource(AuthorResource::class),
            // Up to 3 authors of the bundle (newest first, blocked and deleted authors left out), and the others
            'actors' => $this->whenLoaded('bundledActors', fn () => $notification->bundledActors->toResourceCollection(AuthorResource::class), []),
            'others_count' => $notification->getAttributes()['others_count'] ?? 0,
            // The live posts, comments, replies or lessons that a bundled row holds (set by the list)
            'items_count' => $notification->getAttributes()['items_count'] ?? 0,
            'message' => self::messageOf($notification),
            // The marker of a deleted post or comment shows nothing of the old content (#1344)
            'title' => self::titleOf($notification),
            'excerpt' => self::excerptOf($notification),
            // What the client needs to open the exact item
            'target' => self::targetOf($notification),
            // The start of the event of a row about an event (`event_new`, #1513, and the rows of the members who answered
            // it, #1482): the client writes it in the zone of the reader. Null for the other kinds
            'event_starts_at' => $notification->event?->starts_at,
            // The end of the event of a row about an event (#1482): a move shows the new range. Null for the other kinds, and for
            // the own replays (excerptOf)
            'event_ends_at' => in_array($notification->kind, KnowiiNotificationKind::ofOwnReplay(), true) ? null : $notification->event?->ends_at,
            // What an `event_changed` row says (#1482): moved, details, cancelled, restored. Null for the other kinds
            'event_change' => $notification->event_change,
            // The day of a row `event_recording` (#1941), else null: the client writes it after the message, in the zone of the reader
            'goes_at' => FilmMessages::dayOf($notification),
            // Whether the reader is in the replay that a row `event_replay` or `event_replay_yes` is about, as it is now (#1941). Null: our server does
            // not know it, or not that they were there, and for the other kinds
            'in_the_replay' => ($notification->getAttributes()['in_the_replay'] ?? null),
            // The 1-hour reminder of an event with a meeting address or a live room (#1931) says "Join" (#1482, ADR 0080), until the event ends.
            // The row exists only for a Yes, which sees the address (ADR 0053 point 6, `viewLocation`): a new answer deletes
            // it. False otherwise
            'can_join' => $notification->kind === KnowiiNotificationKind::EventReminder1h && $notification->event !== null && ($notification->event->meeting_url !== null || RoomSessions::isInRoom($notification->event)) && ! $notification->event->isPast(),
            // The group and the end of a row about the end of an access (#1452): the client writes the end in the zone of the
            // reader. Null for the other kinds
            'access' => self::accessOf($notification),
            'seen_at' => $notification->seen_at,
            'read_at' => $notification->read_at,
            'created_at' => $notification->created_at,
            'updated_at' => $notification->updated_at,
        ];
    }

    /**
     * The whole line, for a line about a report or a decision on a report (#1480), a full storage (#1909), a full community and a question
     * without an answer (#1910), a film (#1940) and a cohort (#2064): the client writes no sentence of its own. Null for the other kinds. Also
     * used by the "Catch up" lines
     */
    public static function messageOf(Notification $notification): ?string
    {
        return ModerationMessages::ofLine($notification) ?? StorageMessages::ofLine($notification) ?? MemberAlertMessages::ofLine($notification) ?? OwnershipOffers::messageOf($notification) ?? FilmMessages::ofLine($notification) ?? CohortMessages::ofLine($notification);
    }

    /**
     * The title, built from the live content. The marker of a deleted post or comment shows nothing of the old content (#1344)
     */
    public static function titleOf(Notification $notification): ?string
    {
        $post = $notification->post ?? $notification->comment?->post;
        // A new event, a comment on an event (#1516), or a message of its session (#1935)
        $event = $notification->event ?? $notification->comment->event ?? $notification->chatMessage?->event;

        if ($event !== null) {
            return $event->title;
        }

        // A new lesson, or a comment on a lesson or a page (#1440)
        return ($notification->page ?? $notification->comment?->page)->title ?? ($post === null || $post->isDeleted() ? null : $post->title);
    }

    /**
     * The plain text excerpt, built from the live content. None for a line of KnowiiNotificationKind::ofOwnReplay (#1941)
     */
    public static function excerptOf(Notification $notification): string
    {
        if (in_array($notification->kind, KnowiiNotificationKind::ofOwnReplay(), true)) {
            return '';
        }
        $comment = $notification->comment;
        $post = $notification->post ?? $comment?->post;

        return self::excerpt($notification->event ?? $notification->page ?? ($post !== null && $comment === null ? $post : ($comment ?? $notification->chatMessage)));
    }

    /**
     * What the client needs to open the exact item (also used by the "Catch up" lines, #1476)
     *
     * @return array{post_slug: ?string, post_cuid: ?string, comment_cuid: ?string, chat_message_cuid: ?string, thread_cuid: ?string, resource_cuid: ?string, resource_slug: ?string, page_slug: ?string, event_cuid: ?string, event_slug: ?string, report_cuid: ?string, decision_cuid: ?string, moderation_case_cuid: ?string, storage_alert_cuid: ?string, access_group_cuid: ?string, member_alert_cuid?: string, ownership_offer_cuid?: string, program_slug?: string, cohort_slug?: string}
     */
    public static function targetOf(Notification $notification): array
    {
        $comment = $notification->comment;
        $post = $notification->post ?? $comment?->post;
        $message = $notification->chatMessage;

        return [
            'post_slug' => $post?->slug,
            // The thread to follow or to mute: a post (#1497). A chat thread is `thread_cuid`, or the message itself
            'post_cuid' => $post?->cuid,
            'comment_cuid' => $comment?->cuid,
            'chat_message_cuid' => $message?->cuid,
            'thread_cuid' => $message?->parent?->cuid,
            'resource_cuid' => $comment?->communityResource?->cuid,
            // The page of a resource is addressed by its slug
            'resource_slug' => $comment?->communityResource?->slug,
            // A new lesson of a course (#1475), or the lesson or the page of a comment (#1440): addressed by its slug
            'page_slug' => ($notification->page ?? $comment?->page)?->slug,
            // A new event (#1513), or the event of a comment (#1516) or of a message of its session (#1935): the event page opens it,
            // at the comment or at the message
            'event_cuid' => ($notification->event ?? $comment->event ?? $message?->event)?->cuid,
            'event_slug' => ($notification->event ?? $comment->event ?? $message?->event)?->slug,
            // The report of the reader, or the decision about the reader (#1480): "Your reports" opens it. A reporter never
            // gets the cuid of the case
            'report_cuid' => is_string($notification->getAttributes()['report_cuid'] ?? null) ? $notification->getAttributes()['report_cuid'] : null,
            'decision_cuid' => $notification->kind === KnowiiNotificationKind::ModerationDecision ? $notification->moderationCase?->cuid : null,
            // The case that waits for the reader, who may decide on it (#1480): the page of the case opens it
            'moderation_case_cuid' => $notification->kind === KnowiiNotificationKind::ReportNew ? $notification->moderationCase?->cuid : null,
            // A message about the storage of the community (#1909): the page "Storage" of the community opens it
            'storage_alert_cuid' => $notification->storageAlert?->cuid,
            // The group of a line about the end of an access (#1452): "Your access" on the page about the community opens it
            'access_group_cuid' => $notification->accessGroupGrant?->accessGroup->cuid,
            // A message about the members of the community (#1910): its page "Plan" opens it. Only a line of this kind has the key
            ...$notification->memberAlert === null ? [] : ['member_alert_cuid' => $notification->memberAlert->cuid],
            // A question about a new owner (#1910): its section of the settings opens it. Only a line of this kind has the key
            ...$notification->ownershipOffer === null ? [] : ['ownership_offer_cuid' => $notification->ownershipOffer->cuid],
            // A line about a cohort (#2064): its page opens it, or the one of its program. Only a line of these kinds has the keys
            ...CohortMessages::targetOf($notification),
        ];
    }

    /**
     * The access group and the end of a row about the end of an access (also used by the "Catch up" lines)
     *
     * @return ?array{group: array{cuid: string, name: string}, ends_at: ?string}
     */
    public static function accessOf(Notification $notification): ?array
    {
        $grant = $notification->accessGroupGrant;

        return $grant === null ? null : [
            'group' => ['cuid' => $grant->accessGroup->cuid, 'name' => $grant->accessGroup->name],
            'ends_at' => $grant->ends_at?->toIso8601String(),
        ];
    }

    /**
     * The first words of the item as plain text, 300 characters at most, one line: App\Support\ContentPreview
     */
    private static function excerpt(Post|Comment|ChatMessage|Page|Event|null $item): string
    {
        if ($item === null) {
            return '';
        }

        return ContentPreview::ofHtml($item->body_html, Constants::NOTIFICATIONS_EXCERPT_LENGTH)->summary;
    }
}
