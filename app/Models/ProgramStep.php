<?php

namespace App\Models;

use App\Enums\KnowiiProgramStepKind;
use App\Http\Resources\ProgramStepResource;
use App\Support\ProgramStepView;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\ProgramStepFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing to do or to read in a stage of a program (#1861, ADR 0085). It points at one target, and copies nothing of it.
 * A row is one step with one target: another target is another row, so `created_at` says when the content of the step
 * arrived. A step that is not a web address and that points at nothing has lost its target: the managers repair it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $program_id
 * @property int $program_stage_id
 * @property int $position The place in the stage
 * @property KnowiiProgramStepKind $kind It never changes
 * @property ?int $page_id
 * @property ?int $space_id A whole space. A course is one too
 * @property ?int $event_id
 * @property ?int $community_resource_id
 * @property ?string $url
 * @property ?string $title The words of the program. Null: the title of the target
 * @property ?int $minutes
 * @property bool $required
 * @property ?string $only_if The line of an optional step
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ProgramStage $stage
 * @property-read ?Page $page
 * @property-read ?Space $space
 * @property-read ?Event $event
 * @property-read ?CommunityResource $communityResource
 *
 * @method static \Database\Factories\ProgramStepFactory factory($count = null, $state = [])
 */
#[UseResource(ProgramStepResource::class)]
class ProgramStep extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<ProgramStepFactory> */
    use HasFactory;

    /**
     * What the reader of the answer gets of the step. Not a column: ProgramPaths sets it. Null: the step answers as closed
     */
    public ?ProgramStepView $view = null;

    /**
     * Whether the reader of the answer writes the programs of the community. Not a column: ProgramPaths sets it
     */
    public bool $readerManages = false;

    /**
     * Whether the reader of the answer did the step, and whether it came after their start. Not columns: ProgramProgress sets
     * them
     */
    public ?bool $isDone = null;

    public bool $isNew = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'program_id', 'program_stage_id', 'position', 'kind', 'page_id', 'space_id', 'event_id', 'community_resource_id', 'url', 'title', 'minutes', 'required', 'only_if'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'program_id', 'program_stage_id', 'page_id', 'space_id', 'event_id', 'community_resource_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'position' => 'integer',
            'kind' => KnowiiProgramStepKind::class,
            'minutes' => 'integer',
            'required' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ProgramStage, covariant $this>
     */
    final public function stage(): BelongsTo
    {
        return $this->belongsTo(ProgramStage::class, 'program_stage_id');
    }

    /**
     * @return BelongsTo<Page, covariant $this>
     */
    final public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }

    /**
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<CommunityResource, covariant $this>
     */
    final public function communityResource(): BelongsTo
    {
        return $this->belongsTo(CommunityResource::class);
    }

    /**
     * The id of the row that the step points at, in the column of its kind. Null for a web address, and for a target that was
     * deleted
     */
    final public function targetId(): ?int
    {
        return match ($this->kind) {
            KnowiiProgramStepKind::Page => $this->page_id,
            KnowiiProgramStepKind::Space => $this->space_id,
            KnowiiProgramStepKind::Event => $this->event_id,
            KnowiiProgramStepKind::Resource => $this->community_resource_id,
            KnowiiProgramStepKind::Link => null,
        };
    }

    /**
     * Whether the target of the step was deleted. A web address is in the row itself: it is never lost
     */
    final public function hasLostItsTarget(): bool
    {
        return $this->kind !== KnowiiProgramStepKind::Link && $this->targetId() === null;
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
