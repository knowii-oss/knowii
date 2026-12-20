<?php

namespace App\Models;

use App\Enums\KnowiiReportReason;
use App\Http\Resources\ReportResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\ReportFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The notice of one person about the item of a moderation case (#1394, ADR 0081, article 16 of the Digital Services Act):
 * the reason, an optional text of plain text, and for "Against the law" the statement of good faith. One per person and
 * case. The reporter withdraws it while the case is open; the last report of an open case takes the case with it. It
 * goes with its case. The deletion of the account of the reporter clears its text and its reporter.
 *
 * The people who may decide on the case see who reported (slice R2a). The author of the item never does.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $moderation_case_id
 * @property ?int $reporter_id
 * @property KnowiiReportReason $reason
 * @property ?string $text
 * @property bool $good_faith
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Community $community
 * @property-read ModerationCase $moderationCase
 * @property-read ?User $reporter
 *
 * @method static \Database\Factories\ReportFactory factory($count = null, $state = [])
 * @method static Builder<static>|Report newModelQuery()
 * @method static Builder<static>|Report newQuery()
 * @method static Builder<static>|Report query()
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\ReportResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @mixin \Eloquent
 */
#[UseResource(ReportResource::class)]
class Report extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<ReportFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'moderation_case_id',
        'reporter_id',
        'reason',
        'text',
        'good_faith',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'moderation_case_id',
        'reporter_id',
    ];

    /**
     * @var array<string, bool>
     */
    protected $attributes = [
        'good_faith' => false,
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'reason' => KnowiiReportReason::class,
            'good_faith' => 'boolean',
        ];
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<ModerationCase, covariant $this>
     */
    final public function moderationCase(): BelongsTo
    {
        return $this->belongsTo(ModerationCase::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
