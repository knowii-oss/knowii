<?php

namespace App\Models;

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiModerationSource;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportResult;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\ModerationCaseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
 * @property-read Collection<int, Report> $reports
 * @property-read ?int $reports_count
 *
 * @method static \Database\Factories\ModerationCaseFactory factory($count = null, $state = [])
 * @method static Builder<static>|ModerationCase newModelQuery()
 * @method static Builder<static>|ModerationCase newQuery()
 * @method static Builder<static>|ModerationCase query()
 *
 * @mixin \Eloquent
 */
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

    final public function isOpen(): bool
    {
        return $this->status === KnowiiModerationCaseStatus::Open;
    }

    /**
     * What a reporter reads about the item of the case (decision 13 of the reports design): never the rule, the note or
     * who decided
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
                default => KnowiiReportResult::Kept,
            },
        };
    }
}
