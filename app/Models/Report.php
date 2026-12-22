<?php

namespace App\Models;

use App\Enums\KnowiiReportReason;
use App\Enums\KnowiiReportResult;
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
 * A case that the operator holds stays whole until its release: a withdrawn report stays with it (`withdrawn_at`), out of
 * every list, count and route, and in the export of its reporter only; the deletion of the account of its reporter keeps
 * its text. The release
 * deletes the withdrawn reports, the case when no report is left and it is open, and the texts of the reporters who
 * deleted their account (HoldModerationCaseCommand).
 *
 * The people who may decide on the case see who reported (slice R2a). The author of the item never does: the report keeps
 * how many members other than the author could read the item when it arrived (`readers_at_report`, App\Support\ItemReaders),
 * and the export of the author leaves out a report on an item that only its reporters could read.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $moderation_case_id
 * @property ?int $reporter_id
 * @property KnowiiReportReason $reason
 * @property ?string $text
 * @property bool $good_faith
 * @property ?int $readers_at_report The members other than the author who could read the item at the time of the report
 * @property ?Carbon $withdrawn_at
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
        'readers_at_report',
        'withdrawn_at',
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
     * The address of the item for its reporter, null when there is nothing to open. Set for the reports that an answer
     * holds (ReportableItems::attachUrls()), not stored
     */
    public ?string $itemUrl = null;

    /**
     * @var array<string, bool>
     */
    protected $attributes = [
        'good_faith' => false,
    ];

    /**
     * The name of the global scope that leaves out the withdrawn reports. Only the release of a held case reads them.
     */
    public const string NOT_WITHDRAWN = 'not_withdrawn';

    protected static function booted(): void
    {
        // A withdrawn report of a held case is kept for the operator: no list, count or route reads it, only the export of
        // its reporter
        static::addGlobalScope(self::NOT_WITHDRAWN, static function (Builder $query): void {
            $query->whereNull('reports.withdrawn_at');
        });
    }

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'reason' => KnowiiReportReason::class,
            'good_faith' => 'boolean',
            'readers_at_report' => 'integer',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * What the reporter reads about their report: "Withdrawn" for a report that they withdrew from a case that the operator
     * holds, else the result of the item (ModerationCase::resultForReporter(), the one source of these words)
     */
    final public function resultForReporter(): KnowiiReportResult
    {
        return $this->withdrawn_at !== null ? KnowiiReportResult::Withdrawn : $this->moderationCase->resultForReporter();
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
