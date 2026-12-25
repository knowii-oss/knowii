<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiReportItemKind;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Models\UserProfile;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * The only place that knows the kinds of items that a member reports (#1394, ADR 0081): it finds an item of a kind in a
 * community, tells whether a person can read it, and reads its author, its space or its conversation, its copy and the
 * address of its page.
 * A new kind is one case of KnowiiReportItemKind, one branch in find(), in readable() and in attachUrls(), and its column in
 * `moderation_cases`.
 */
final class ReportableItems
{
    /**
     * The labels of the profile fields in the copy of a profile, in the order of the member page
     */
    private const array PROFILE_FIELDS = [
        'headline' => 'Headline',
        'bio' => 'Bio',
        'location' => 'Location',
        'phone' => 'Phone',
    ];

    /**
     * The item of this kind and cuid in the community, or null. A chat message of a conversation is a `direct_message`,
     * never a `chat_message`, and the reverse. A profile is the one of a member of the community.
     */
    public static function find(Community $community, KnowiiReportItemKind $kind, string $cuid): ?ReportableItem
    {
        return match ($kind) {
            KnowiiReportItemKind::Post => self::post(Post::query()->where('community_id', $community->id)->where('cuid', $cuid)->first(), $community),
            KnowiiReportItemKind::Comment => self::comment(Comment::query()->where('community_id', $community->id)->where('cuid', $cuid)->first(), $community),
            KnowiiReportItemKind::ChatMessage => self::chatMessage(ChatMessage::query()->where('community_id', $community->id)->whereNotNull('space_id')->where('cuid', $cuid)->first(), $community),
            KnowiiReportItemKind::DirectMessage => self::directMessage(ChatMessage::query()->where('community_id', $community->id)->whereNotNull('conversation_id')->where('cuid', $cuid)->first(), $community),
            KnowiiReportItemKind::Resource => self::resource(CommunityResource::query()->where('community_id', $community->id)->where('cuid', $cuid)->first(), $community),
            KnowiiReportItemKind::Event => self::event(Event::query()->where('community_id', $community->id)->where('cuid', $cuid)->first(), $community),
            KnowiiReportItemKind::Profile => self::profile(User::query()->with('profile')->where('cuid', $cuid)->first(), $community),
        };
    }

    /**
     * The item as it is now, with its row locked until the end of the transaction: the membership for a profile. Null for an
     * item that went. A delete at the same moment is over when this answers.
     */
    public static function lock(Community $community, KnowiiReportItemKind $kind, string $cuid): ?ReportableItem
    {
        $model = self::find($community, $kind, $cuid)?->model;
        if ($model === null) {
            return null;
        }
        $model instanceof User
            ? CommunityMember::query()->where('community_id', $community->id)->where('user_id', $model->id)->lockForUpdate()->first()
            : $model->newQuery()->whereKey($model->id)->lockForUpdate()->first();

        return self::find($community, $kind, $cuid);
    }

    /**
     * Whether the person reads the item, with the rule of its page. A profile is read by the members of the community only
     * (the member directory, ADR 0056). A direct message is read by the participants of its conversation who are still
     * members (ConversationPolicy::view), and, through a token, only with the ability `messages:read` (ADR 0028, point 8).
     * A draft event is read by its host, the owner and the admins only (EventPolicy::view).
     */
    public static function readable(User $user, ReportableItem $item): bool
    {
        $gate = Gate::forUser($user);

        return match (true) {
            $item->model instanceof Post, $item->model instanceof Comment, $item->model instanceof CommunityResource, $item->model instanceof Event => $gate->allows('view', $item->model),
            $item->model instanceof ChatMessage && $item->model->conversation !== null => $gate->allows('view', $item->model->conversation)
                && InvitationGrants::tokenAllows($user, 'messages:read'),
            $item->model instanceof ChatMessage => $item->model->space !== null && $gate->allows('view', $item->model->space),
            $item->model instanceof User => $user->belongsToCommunity($item->community),
        };
    }

    /**
     * Sets on each report the address of its item for its reporter: only while the item exists, is not a marker, and the
     * reporter reads it today (readable(), the policies of the pages). A person who left the community gets the address of
     * an item in a public space only; a participant who left the conversation and a token without `messages:read` get null
     * for a direct message. The reports have their case and their community.
     *
     * The items of one kind load together, with what the policies read. One query for each item stays for a direct message
     * (its participants) and for an item in a "groups" space (the role of the reader): a page of the list bounds it.
     *
     * @param  iterable<Report>  $reports
     */
    public static function attachUrls(User $reporter, iterable $reports): void
    {
        $byKind = [];
        foreach ($reports as $report) {
            $byKind[$report->moderationCase->item_kind->value][] = $report;
        }

        // What SpacePolicy::view() reads
        $space = ['space.community', 'space.accessGroups', 'space.spaceGroup.accessGroups'];

        foreach ($byKind as $value => $ofKind) {
            $kind = KnowiiReportItemKind::from($value);
            $ids = [];
            foreach ($ofKind as $report) {
                $id = $report->moderationCase->getAttribute($kind->column());
                if (is_int($id)) {
                    $ids[] = $id;
                }
            }
            $models = match ($kind) {
                KnowiiReportItemKind::Post => Post::query()->with($space)->findMany($ids),
                KnowiiReportItemKind::Comment => Comment::query()->with([
                    'post' => static fn (Relation $query) => $query->with($space),
                    'communityResource' => static fn (Relation $query) => $query->with($space),
                    'event' => static fn (Relation $query) => $query->with($space),
                ])->findMany($ids),
                KnowiiReportItemKind::ChatMessage => ChatMessage::query()->with(['conversation', ...$space])->findMany($ids),
                KnowiiReportItemKind::DirectMessage => ChatMessage::query()->with('conversation.community')->findMany($ids),
                KnowiiReportItemKind::Resource => CommunityResource::query()->with([...$space, 'resource', 'curator'])->findMany($ids),
                KnowiiReportItemKind::Event => Event::query()->with(['community', ...$space])->findMany($ids),
                KnowiiReportItemKind::Profile => User::query()->with(['profile', 'communities'])->findMany($ids),
            };
            foreach ($ofKind as $report) {
                $model = $models->find($report->moderationCase->getAttribute($kind->column()));
                $item = match (true) {
                    $model instanceof Post => self::post($model, $report->community),
                    $model instanceof Comment => self::comment($model, $report->community),
                    $model instanceof ChatMessage => $kind === KnowiiReportItemKind::DirectMessage ? self::directMessage($model, $report->community) : self::chatMessage($model, $report->community),
                    $model instanceof CommunityResource => self::resource($model, $report->community),
                    $model instanceof Event => self::event($model, $report->community),
                    $model instanceof User => self::profile($model, $report->community),
                    default => null,
                };
                $report->itemUrl = $item !== null && ! $item->isMarker && self::readable($reporter, $item) ? self::urlForReader($item) : null;
            }
        }
    }

    /**
     * The address of the item for a person who reads it: a comment has its anchor in the page, a direct message opens its
     * conversation
     */
    private static function urlForReader(ReportableItem $item): ?string
    {
        return match (true) {
            // WARNING: aligned with commentAnchor() (CommentSection.tsx)
            $item->model instanceof Comment => $item->pageUrl.'#comment-'.$item->model->cuid,
            $item->model instanceof ChatMessage && $item->model->conversation !== null => route('messages.show', ['communitySlug' => $item->community->slug, 'conversationCuid' => $item->model->conversation->cuid]),
            default => $item->pageUrl,
        };
    }

    private static function post(?Post $post, Community $community): ?ReportableItem
    {
        if ($post === null) {
            return null;
        }

        return new ReportableItem(
            kind: KnowiiReportItemKind::Post,
            model: $post,
            community: $community,
            spaceId: $post->space_id,
            conversationId: null,
            authorId: $post->author_id,
            isMarker: $post->isDeleted(),
            title: $post->title,
            copy: $post->body,
            editedAt: $post->edited_at,
            hasEditTime: true,
            pageUrl: route('posts.show', ['communitySlug' => $community->slug, 'spaceSlug' => $post->space->slug, 'postSlug' => $post->slug]),
        );
    }

    private static function comment(?Comment $comment, Community $community): ?ReportableItem
    {
        if ($comment === null) {
            return null;
        }
        $subject = $comment->subject();

        return new ReportableItem(
            kind: KnowiiReportItemKind::Comment,
            model: $comment,
            community: $community,
            spaceId: $subject->space_id,
            conversationId: null,
            authorId: $comment->author_id,
            isMarker: $comment->isDeleted(),
            title: null,
            copy: $comment->body,
            editedAt: $comment->edited_at,
            hasEditTime: true,
            pageUrl: self::subjectUrl($subject, $community),
        );
    }

    private static function chatMessage(?ChatMessage $message, Community $community): ?ReportableItem
    {
        if ($message === null || $message->space === null) {
            return null;
        }

        return new ReportableItem(
            kind: KnowiiReportItemKind::ChatMessage,
            model: $message,
            community: $community,
            spaceId: $message->space_id,
            conversationId: null,
            authorId: $message->author_id,
            isMarker: $message->isDeleted() || $message->isNotice(),
            title: null,
            copy: $message->body,
            editedAt: $message->edited_at,
            hasEditTime: true,
            pageUrl: route('spaces.show', ['communitySlug' => $community->slug, 'spaceSlug' => $message->space->slug]),
        );
    }

    /**
     * A message of a conversation. It has no page that the team can open: only the participants read a conversation
     * (decision 10 of the reports design), so it has no address.
     */
    private static function directMessage(?ChatMessage $message, Community $community): ?ReportableItem
    {
        if ($message === null || $message->conversation_id === null) {
            return null;
        }

        return new ReportableItem(
            kind: KnowiiReportItemKind::DirectMessage,
            model: $message,
            community: $community,
            spaceId: null,
            conversationId: $message->conversation_id,
            authorId: $message->author_id,
            // A deleted message, and the line "left the conversation"
            isMarker: $message->isDeleted() || $message->isNotice(),
            title: null,
            copy: $message->body,
            editedAt: $message->edited_at,
            hasEditTime: true,
            pageUrl: null,
        );
    }

    private static function resource(?CommunityResource $resource, Community $community): ?ReportableItem
    {
        if ($resource === null) {
            return null;
        }
        // The address lives on the link (`resources.url`), which every community that adds it shares (ADR 0081, point 10)
        $lines = array_values(array_filter([
            (string) $resource->description,
            $resource->resource->url !== null && $resource->resource->url !== '' ? 'Address: '.$resource->resource->url : '',
        ], static fn (string $line): bool => $line !== ''));

        return new ReportableItem(
            kind: KnowiiReportItemKind::Resource,
            model: $resource,
            community: $community,
            spaceId: $resource->space_id,
            conversationId: null,
            // The curator is a profile: its user is the author. A resource without a curator has none
            authorId: $resource->curator?->user_id,
            isMarker: false,
            title: $resource->name,
            copy: implode("\n\n", $lines),
            editedAt: null,
            hasEditTime: false,
            pageUrl: route('resources.show', ['communitySlug' => $community->slug, 'spaceSlug' => $resource->space->slug, 'resourceSlug' => $resource->slug]),
        );
    }

    /**
     * An event: its author is its host, never the account that created it for another host (ADR 0053, point 5). A deleted
     * account of the host leaves an event without an author; a host who left the community stays its author.
     */
    private static function event(?Event $event, Community $community): ?ReportableItem
    {
        if ($event === null) {
            return null;
        }

        return new ReportableItem(
            kind: KnowiiReportItemKind::Event,
            model: $event,
            community: $community,
            spaceId: $event->space_id,
            conversationId: null,
            authorId: $event->host_id,
            isMarker: false,
            title: $event->title,
            copy: self::eventCopy($event),
            editedAt: null,
            hasEditTime: false,
            pageUrl: route('events.show', ['communitySlug' => $community->slug, 'spaceSlug' => $event->space->slug, 'eventSlug' => $event->slug]),
        );
    }

    /**
     * What every member who reads the event sees on its page: the description, the time in the zone of the event, the notes
     * and the replay link. Never the meeting link or the place: fewer people read them (EventPolicy::viewLocation), and a
     * decision does not need them.
     */
    private static function eventCopy(Event $event): string
    {
        $at = static fn (Carbon $time): string => $time->copy()->setTimezone($event->time_zone)->format('j F Y H:i');

        return implode("\n\n", array_filter([
            $event->body,
            'When: '.$at($event->starts_at).' to '.$at($event->ends_at).' ('.$event->time_zone.')',
            $event->notes !== '' ? 'Notes: '.$event->notes : '',
            $event->replay_url !== null && $event->replay_url !== '' ? 'Replay: '.$event->replay_url : '',
        ], static fn (string $line): bool => $line !== ''));
    }

    private static function profile(?User $user, Community $community): ?ReportableItem
    {
        if ($user === null || ! $user->belongsToCommunity($community)) {
            return null;
        }

        return new ReportableItem(
            kind: KnowiiReportItemKind::Profile,
            model: $user,
            community: $community,
            spaceId: null,
            conversationId: null,
            authorId: $user->id,
            isMarker: false,
            title: $user->name,
            copy: self::profileCopy($user),
            editedAt: null,
            hasEditTime: false,
            pageUrl: route('members.show', ['communitySlug' => $community->slug, 'username' => $user->username]),
        );
    }

    /**
     * What the other members see on the member page (the cut of MemberProfileResource, ADR 0020), one field a line. The
     * email address is never in it.
     */
    private static function profileCopy(User $user): string
    {
        $lines = ['Username: '.$user->username];
        /** @var UserProfile|null $profile Users created outside the registration may have no profile */
        $profile = $user->profile;
        $labels = [...self::PROFILE_FIELDS, ...array_fill_keys(Constants::SOCIAL_MEDIA_LINK_PROPERTIES, 'Link')];
        foreach ($labels as $field => $label) {
            $value = $profile?->getAttribute($field);
            // showsField() holds the choice of the member, and a value that is a text
            if ($profile !== null && is_string($value) && $profile->showsField($field)) {
                $lines[] = $label.': '.$value;
            }
        }

        return implode("\n", $lines);
    }

    private static function subjectUrl(Post|CommunityResource|Event $subject, Community $community): string
    {
        $parameters = ['communitySlug' => $community->slug, 'spaceSlug' => $subject->space->slug];

        return match (true) {
            $subject instanceof Post => route('posts.show', [...$parameters, 'postSlug' => $subject->slug]),
            $subject instanceof CommunityResource => route('resources.show', [...$parameters, 'resourceSlug' => $subject->slug]),
            $subject instanceof Event => route('events.show', [...$parameters, 'eventSlug' => $subject->slug]),
        };
    }
}
