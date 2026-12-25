<?php

namespace App\Models;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiModerationSource;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportResult;
use App\Http\Resources\ModerationCaseResource;
use App\Support\CommunityRoles;
use App\Support\ContentPreview;
use App\Support\PlainText;
use App\Support\SpaceReaders;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Closure;
use Database\Factories\ModerationCaseFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * One reported item of a community and the decision of its team (#1394, ADR 0081). The reports of people are its rows of
 * `reports`; one person counts once. One case is open per item at a time.
 *
 * The case copies the item at the first report (its title, its text, the profile fields that members saw), and keeps its
 * author: a marker clears the author of the item, never the one of the case. The item column becomes null when the item
 * goes; `item_kind` and `item_cuid` still say what it was. The copy is cleared when the case closes without a decision.
 * A closed case is deleted with its reports some days after its close (config/retention.php), unless it is held.
 *
 * The case is for the team that may decide on it (slice R2a), never for the readers of the item: nothing marks a reported
 * item. The author learns a decision that acts on them (slice R2b); the reporters learn the result of the item only.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property KnowiiReportItemKind $item_kind
 * @property ?int $post_id
 * @property ?int $comment_id
 * @property ?int $chat_message_id
 * @property ?int $community_resource_id
 * @property ?int $event_id
 * @property ?int $profile_user_id
 * @property string $item_cuid
 * @property ?int $space_id
 * @property ?int $conversation_id
 * @property ?int $author_id
 * @property KnowiiModerationSource $source
 * @property KnowiiModerationCaseStatus $status
 * @property ?string $content_title
 * @property ?string $content_copy
 * @property ?Carbon $content_copied_at
 * @property ?KnowiiModerationContentAction $content_action
 * @property bool $member_removed
 * @property ?KnowiiModerationGround $ground
 * @property ?string $note
 * @property ?int $decided_by
 * @property ?Carbon $decided_at
 * @property ?Carbon $closed_at
 * @property ?Carbon $held_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Community $community
 * @property-read ?User $author
 * @property-read ?User $decider
 * @property-read ?Space $space
 * @property-read Collection<int, Report> $reports
 * @property-read ?int $reports_count
 *
 * @method static \Database\Factories\ModerationCaseFactory factory($count = null, $state = [])
 * @method static Builder<static>|ModerationCase newModelQuery()
 * @method static Builder<static>|ModerationCase newQuery()
 * @method static Builder<static>|ModerationCase query()
 * @method static Builder<static>|ModerationCase decidableBy(User $user, Community $community)
 * @method static Builder<static>|ModerationCase decisionsAbout(User $user)
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\ModerationCaseResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @mixin \Eloquent
 */
#[UseResource(ModerationCaseResource::class)]
class ModerationCase extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<ModerationCaseFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'item_kind',
        'post_id',
        'comment_id',
        'chat_message_id',
        'community_resource_id',
        'event_id',
        'profile_user_id',
        'item_cuid',
        'space_id',
        'conversation_id',
        'author_id',
        'source',
        'status',
        'content_title',
        'content_copy',
        'content_copied_at',
        'content_action',
        'member_removed',
        'ground',
        'note',
        'decided_by',
        'decided_at',
        'closed_at',
        'held_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'post_id',
        'comment_id',
        'chat_message_id',
        'community_resource_id',
        'event_id',
        'profile_user_id',
        'space_id',
        'conversation_id',
        'author_id',
        'decided_by',
    ];

    /**
     * A new model holds the defaults of the database (data rule 7)
     *
     * @var array<string, string|bool>
     */
    protected $attributes = [
        'source' => 'report',
        'status' => 'open',
        'member_removed' => false,
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'item_kind' => KnowiiReportItemKind::class,
            'source' => KnowiiModerationSource::class,
            'status' => KnowiiModerationCaseStatus::class,
            'content_action' => KnowiiModerationContentAction::class,
            'ground' => KnowiiModerationGround::class,
            'member_removed' => 'boolean',
            'content_copied_at' => 'datetime',
            'decided_at' => 'datetime',
            'closed_at' => 'datetime',
            'held_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * The person of the team who decided: for the team only, never for the author or a reporter
     *
     * @return BelongsTo<User, covariant $this>
     */
    final public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return HasMany<Report, covariant $this>
     */
    final public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    /**
     * The space of the item, null for a profile, a direct message, and an item whose space is gone
     *
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    /**
     * The first words of the copy as plain text, "" without a copy. The copy of a post, a comment, a message and an event
     * is Markdown (a copy without words says what it holds: "Picture"); the copy of a resource and of a profile is plain text (App\Support\ReportableItems).
     *
     * @param  int  $length  The longest excerpt, in characters
     */
    final public function copyExcerpt(int $length): string
    {
        $copy = (string) $this->content_copy;

        return match ($this->item_kind) {
            KnowiiReportItemKind::Resource, KnowiiReportItemKind::Profile => PlainText::cut(PlainText::oneLine($copy) ?? '', $length),
            default => ContentPreview::ofMarkdown($copy, $length)->summary,
        };
    }

    /**
     * Whether the copy holds words that the author can post again: a title or a text, not a picture alone
     */
    final public function copyHasWords(): bool
    {
        $copy = PlainText::oneLine((string) $this->content_copy);
        if (trim((string) $this->content_title) !== '' || $copy === null || in_array($this->item_kind, [KnowiiReportItemKind::Resource, KnowiiReportItemKind::Profile], true)) {
            return trim($this->content_title.$copy) !== '';
        }
        $preview = ContentPreview::ofMarkdown((string) $this->content_copy, 1);

        // A block of code has no excerpt, and it is a text
        return $preview->excerpt !== '' || $preview->imagesCount + $preview->videosCount === 0;
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }

    /**
     * The cases of the community that the user reads, as ModerationCasePolicy::view decides it, written for the database
     * (the queue and its count, slice R2a of the reports design): the right "delete content", an author of a lower rank
     * (a deleted account and a person who is not a member have rank 0, the owner has the highest), and for a person who is
     * not the owner or an admin, a space that they read (App\Support\SpaceReaders), or no space for a profile and a direct
     * message. The host of today of an event has a lower rank too. ModerationCaseAccessTest holds the two forms together.
     *
     * @param  Builder<ModerationCase>  $query
     * @return Builder<ModerationCase>
     */
    final public function scopeDecidableBy(Builder $query, User $user, Community $community): Builder
    {
        $query->where('moderation_cases.community_id', $community->id);
        if (! CommunityRoles::allows($user, $community, KnowiiModeratorPermission::DeleteContent)) {
            return $query->whereRaw('false');
        }

        // The roles of the same or a higher rank than the reader: their cases are not for the reader. The owner has none
        $rank = CommunityRoles::rankOfUser($user, $community);
        $notBelow = array_values(array_map(
            static fn (KnowiiCommunityMemberRole $role): string => $role->value,
            array_filter(KnowiiCommunityMemberRole::cases(), static fn (KnowiiCommunityMemberRole $role): bool => CommunityRoles::rankOf($role) >= $rank),
        ));
        $notBelowMember = static fn (string $userColumn): Closure => static function (QueryBuilder $member) use ($community, $notBelow, $userColumn): void {
            $member->selectRaw('1')
                ->from('community_members')
                ->where('community_members.community_id', $community->id)
                ->whereColumn('community_members.user_id', $userColumn)
                ->whereIn('community_members.role', $notBelow);
        };
        $query->where(static function (Builder $author) use ($community, $notBelowMember): void {
            $author->whereNull('moderation_cases.author_id')
                ->orWhere(static function (Builder $lower) use ($community, $notBelowMember): void {
                    $lower->where('moderation_cases.author_id', '!=', $community->owner_id)
                        ->whereNotExists($notBelowMember('moderation_cases.author_id'));
                });
        });
        // The host of today of an event: the same rule as for the author of the case
        $query->whereNotExists(static function (QueryBuilder $event) use ($community, $notBelowMember): void {
            $event->selectRaw('1')
                ->from('events')
                ->whereColumn('events.id', 'moderation_cases.event_id')
                ->where(static fn (QueryBuilder $host) => $host->where('events.host_id', $community->owner_id)
                    ->orWhereExists($notBelowMember('events.host_id')));
        });

        // The owner and the admins read every space, also a case whose space is gone
        if (CommunityRoles::isOwnerOrAdmin($user, $community)) {
            return $query;
        }

        return $query->where(static function (Builder $space) use ($user): void {
            $space->where(static fn (Builder $none) => $none->whereNull('moderation_cases.space_id')->whereIn('moderation_cases.item_kind', KnowiiReportItemKind::withoutSpace()))
                ->orWhereExists(SpaceReaders::exists('moderation_cases.space_id', $user->id));
        });
    }

    /**
     * The decisions that act on the person (decision 12 of the reports design): a decided case about their content that
     * removed it or removed them from the community. A "keep" acts on nobody. The statement of reasons, the API of the
     * person and their export read them.
     *
     * @param  Builder<ModerationCase>  $query
     * @return Builder<ModerationCase>
     */
    final public function scopeDecisionsAbout(Builder $query, User $user): Builder
    {
        return $query->where('moderation_cases.author_id', $user->id)->actingDecisions();
    }

    /**
     * The decided cases that removed the content, or its author from the community, or both: scopeDecisionsAbout() for any
     * person. The lines and the emails about a decision (#1480) read it too.
     *
     * @param  Builder<ModerationCase>  $query
     * @return Builder<ModerationCase>
     */
    final public function scopeActingDecisions(Builder $query): Builder
    {
        return $query->where('moderation_cases.status', KnowiiModerationCaseStatus::Decided->value)
            ->where(static fn (Builder $acting) => $acting->where('moderation_cases.content_action', '!=', KnowiiModerationContentAction::Kept->value)
                ->orWhere('moderation_cases.member_removed', true));
    }

    final public function isOpen(): bool
    {
        return $this->status === KnowiiModerationCaseStatus::Open;
    }

    /**
     * What a reporter reads about the item of the case (decision 13 of the reports design): never the rule, the note or
     * who decided. It is the one source of these words: the API of the reporter, their export and the screens read it. A kept
     * item whose author the team removed from the community says so. Report::resultForReporter() adds only the state of a
     * withdrawn report.
     */
    final public function resultForReporter(): KnowiiReportResult
    {
        return match ($this->status) {
            KnowiiModerationCaseStatus::Open => KnowiiReportResult::Open,
            KnowiiModerationCaseStatus::Gone => KnowiiReportResult::Gone,
            KnowiiModerationCaseStatus::NotDecided => KnowiiReportResult::NotDecided,
            KnowiiModerationCaseStatus::Decided => match (true) {
                $this->content_action?->removes() === true => KnowiiReportResult::Removed,
                $this->item_kind === KnowiiReportItemKind::Profile && $this->member_removed => KnowiiReportResult::RemovedFromCommunity,
                $this->member_removed => KnowiiReportResult::KeptMemberRemoved,
                default => KnowiiReportResult::Kept,
            },
        };
    }
}
