<?php

namespace App\Models;

use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiFollowReason;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiNotificationReason;
use App\Enums\KnowiiReportReason;
use App\Http\Resources\NotificationResource;
use App\Support\InvitationGrants;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\NotificationFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A notification (#1474, ADR 0042): one row per recipient, about one item (a post, a comment, a chat message, a
 * lesson, an event, a moderation case, a message about a storage, a reason for an access or a question about a new owner, exactly one, ADR 0014). It holds no text of content: the list builds titles and excerpts from the live content.
 *
 * Seen means the line was on screen, read means it was opened or marked done (design 6.1). An open row (not read)
 * bundles the next comments on the same thing; a read row is never opened again.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $user_id
 * @property int $community_id
 * @property ?int $space_id
 * @property KnowiiNotificationKind $kind
 * @property ?int $actor_id
 * @property ?int $post_id
 * @property ?int $comment_id
 * @property ?int $chat_message_id
 * @property ?int $page_id
 * @property ?int $event_id
 * @property ?int $moderation_case_id The case of a line about a report or a decision on a report (#1480)
 * @property ?int $storage_alert_id The message of a line about a storage that is nearly full or full (#1909)
 * @property ?int $access_group_grant_id The reason of a line about the end of an access (#1452)
 * @property ?int $member_alert_id The message of a line about a community that is nearly full or full (#1910)
 * @property ?int $ownership_offer_id The question of a line about a new owner (#1910)
 * @property ?int $cohort_id The cohort of a line about one (#2064)
 * @property ?int $cohort_host_id The host whom a line of the kind `cohort_host` is about (#2064). Null when their account is gone
 * @property ?KnowiiEventChange $event_change What a line of the kind `event_changed` says (#1482); null for the other kinds
 * @property string $dedupe_key
 * @property ?Carbon $seen_at
 * @property ?Carbon $read_at
 * @property ?Carbon $unseen_since The date of the first item of the line that the member did not see (#1393); null for a line that waits for no email
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Community $community
 * @property-read ?Space $space
 * @property-read ?User $actor
 * @property-read ?Post $post
 * @property-read ?Comment $comment
 * @property-read ?ChatMessage $chatMessage
 * @property-read ?Page $page
 * @property-read ?Event $event
 * @property-read ?ModerationCase $moderationCase
 * @property-read ?StorageAlert $storageAlert
 * @property-read ?AccessGroupGrant $accessGroupGrant
 * @property-read ?MemberAlert $memberAlert
 * @property-read ?OwnershipOffer $ownershipOffer
 * @property-read ?Cohort $cohort
 * @property-read ?User $cohortHost
 * @property-read Collection<int, User> $bundledActors The authors that a bundled row names (set by the list, not stored)
 * @property-read int $others_count The authors that a bundled row does not name (set by the list, not stored)
 * @property-read int $items_count The live posts, comments, replies or lessons that a bundled row holds (set by the list, not stored)
 * @property-read ?bool $in_the_replay Whether the recipient is in the replay of a row about one (set by the list, not stored)
 * @property-read ?string $report_cuid The report of the recipient, for a line of the kind `report_result` (set by the list, not stored)
 * @property-read ?KnowiiFollowReason $follow_reason Why the member follows the thread of a level 2 thread row (set by the list, not stored)
 *
 * @method static \Database\Factories\NotificationFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification query()
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\NotificationResource>(class-string<TResource>|null $resourceClass = null)
 * @method static Builder<static>|Notification following()
 * @method static Builder<static>|Notification needingYou()
 * @method static Builder<static>|Notification readableWith(User $user)
 * @method static Builder<static>|Notification whereAccessGroupGrantId($value)
 * @method static Builder<static>|Notification whereActorId($value)
 * @method static Builder<static>|Notification whereChatMessageId($value)
 * @method static Builder<static>|Notification whereCommentId($value)
 * @method static Builder<static>|Notification whereCommunityId($value)
 * @method static Builder<static>|Notification whereCreatedAt($value)
 * @method static Builder<static>|Notification whereCuid($value)
 * @method static Builder<static>|Notification whereDedupeKey($value)
 * @method static Builder<static>|Notification whereEventChange($value)
 * @method static Builder<static>|Notification whereEventId($value)
 * @method static Builder<static>|Notification whereId($value)
 * @method static Builder<static>|Notification whereKind($value)
 * @method static Builder<static>|Notification whereModerationCaseId($value)
 * @method static Builder<static>|Notification wherePageId($value)
 * @method static Builder<static>|Notification wherePostId($value)
 * @method static Builder<static>|Notification whereReadAt($value)
 * @method static Builder<static>|Notification whereSeenAt($value)
 * @method static Builder<static>|Notification whereSpaceId($value)
 * @method static Builder<static>|Notification whereUnseenSince($value)
 * @method static Builder<static>|Notification whereUpdatedAt($value)
 * @method static Builder<static>|Notification whereUserId($value)
 *
 * @mixin \Eloquent
 */
#[UseResource(NotificationResource::class)]
class Notification extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<NotificationFactory> */
    use HasFactory;

    /**
     * The reasons of the reports of the other people, for a line of the kind `report_new`. Set for the lines that an answer
     * holds (NotificationBundles::attach()), not stored
     *
     * @var list<KnowiiReportReason>
     */
    public array $reportReasons = [];

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'user_id',
        'community_id',
        'space_id',
        'kind',
        'actor_id',
        'post_id',
        'comment_id',
        'chat_message_id',
        'page_id',
        'event_id',
        'moderation_case_id',
        'storage_alert_id',
        'access_group_grant_id',
        'member_alert_id',
        'ownership_offer_id',
        'cohort_id',
        'cohort_host_id',
        'event_change',
        'dedupe_key',
        'seen_at',
        'read_at',
        'unseen_since',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'user_id',
        'community_id',
        'space_id',
        'actor_id',
        'post_id',
        'comment_id',
        'chat_message_id',
        'page_id',
        'event_id',
        'moderation_case_id',
        'storage_alert_id',
        'access_group_grant_id',
        'member_alert_id',
        'ownership_offer_id',
        'cohort_id',
        'cohort_host_id',
        'dedupe_key',
        'unseen_since',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'kind' => KnowiiNotificationKind::class,
            'event_change' => KnowiiEventChange::class,
            'seen_at' => 'datetime',
            'read_at' => 'datetime',
            'unseen_since' => 'datetime',
        ];
    }

    /**
     * The recipient
     *
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    /**
     * The member who caused the row. Null when their account is deleted.
     *
     * @return BelongsTo<User, covariant $this>
     */
    final public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return BelongsTo<Post, covariant $this>
     */
    final public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * @return BelongsTo<Comment, covariant $this>
     */
    final public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    /**
     * @return BelongsTo<ChatMessage, covariant $this>
     */
    final public function chatMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class);
    }

    /**
     * @return BelongsTo<Page, covariant $this>
     */
    final public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }

    /**
     * The item of an `event_new` row (#1513), and of the rows of the members who answered the event (#1482)
     *
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * The item of a line about a decision on a report (#1480): App\Support\ModerationMessages gives its words
     *
     * @return BelongsTo<ModerationCase, covariant $this>
     */
    final public function moderationCase(): BelongsTo
    {
        return $this->belongsTo(ModerationCase::class);
    }

    /**
     * The item of a line about a storage that is nearly full or full (#1909): App\Support\StorageMessages gives its words
     *
     * @return BelongsTo<StorageAlert, covariant $this>
     */
    final public function storageAlert(): BelongsTo
    {
        return $this->belongsTo(StorageAlert::class);
    }

    /**
     * The item of a line about the end of an access (#1452): the client writes its words from the group and the end
     *
     * @return BelongsTo<AccessGroupGrant, covariant $this>
     */
    final public function accessGroupGrant(): BelongsTo
    {
        return $this->belongsTo(AccessGroupGrant::class);
    }

    /**
     * The item of a line about a community that is nearly full or full (#1910): App\Support\MemberAlertMessages gives its words
     *
     * @return BelongsTo<MemberAlert, covariant $this>
     */
    final public function memberAlert(): BelongsTo
    {
        return $this->belongsTo(MemberAlert::class);
    }

    /**
     * The item of a line about a new owner, after a yes or without an answer (#1910): App\Support\OwnershipOffers gives its words
     *
     * @return BelongsTo<OwnershipOffer, covariant $this>
     */
    final public function ownershipOffer(): BelongsTo
    {
        return $this->belongsTo(OwnershipOffer::class);
    }

    /**
     * The item of a line about a cohort (#2064): App\Support\CohortMessages gives its words
     *
     * @return BelongsTo<Cohort, covariant $this>
     */
    final public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function cohortHost(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cohort_host_id');
    }

    /**
     * The rows that the credential of the member reads: a kind that needs a second ability (KnowiiNotificationKind::ability())
     * shows only to a token that has it
     *
     * @param  Builder<Notification>  $query
     * @return Builder<Notification>
     */
    final public function scopeReadableWith(Builder $query, User $user): Builder
    {
        $readable = array_filter(KnowiiNotificationKind::cases(), static fn (KnowiiNotificationKind $kind): bool => $kind->ability() === null || InvitationGrants::tokenAllows($user, $kind->ability()));

        return $query->whereIn('kind', array_column($readable, 'value'));
    }

    /**
     * The rows of the levels that the bell and the list show, "Needs you": level 0 and level 1 (design 2.1). The one about a kept place is there
     * while a host keeps it, and the one about a host of a cohort while the person is in it (#2064)
     *
     * @param  Builder<Notification>  $query
     * @return Builder<Notification>
     */
    final public function scopeNeedingYou(Builder $query): Builder
    {
        $place = CohortPlace::query()->whereNull('declined_at')->whereColumn('cohort_places.cohort_id', 'notifications.cohort_id')->whereColumn('cohort_places.user_id', 'notifications.user_id');
        $member = CohortMember::query()->whereNull('ended_at')->whereColumn('cohort_members.cohort_id', 'notifications.cohort_id')->whereColumn('cohort_members.user_id', 'notifications.user_id');

        return $query->whereIn('kind', [...KnowiiNotificationKind::valuesOfLevel(0), ...KnowiiNotificationKind::valuesOfLevel(1)])
            ->where(static fn (Builder $lines): Builder => $lines->whereNotIn('kind', [KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost])
                ->orWhere(static fn (Builder $line): Builder => $line->where('kind', KnowiiNotificationKind::CohortPlace)->whereExists($place))
                ->orWhere(static fn (Builder $line): Builder => $line->where('kind', KnowiiNotificationKind::CohortHost)->whereExists($member)));
    }

    /**
     * The rows of level 2, "Following": never counted, never listed after 14 days (design 2.1, 6.3)
     *
     * @param  Builder<Notification>  $query
     * @return Builder<Notification>
     */
    final public function scopeFollowing(Builder $query): Builder
    {
        return $query->whereIn('kind', KnowiiNotificationKind::valuesOfLevel(2));
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }

    /**
     * Why the member got the line: the reason of its kind. A comment on a lesson goes to the owner of the community when the
     * author of the lesson does not manage the lessons any more (#1440)
     */
    final public function reason(): KnowiiNotificationReason
    {
        return $this->kind === KnowiiNotificationKind::LessonComment && $this->comment?->page?->author_id !== $this->user_id
            ? KnowiiNotificationReason::ManagesLessons
            : $this->kind->reason();
    }
}
