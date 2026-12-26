<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item that a member marked as done in a program (#1864, #1865, ADR 0085, point 10): a page, a whole space, an event, a
 * resource, the step of a web address, or the result of a stage. Exactly one of them. A lesson has no mark: its row is in
 * `lesson_progress`. So a course has none either: its lessons say it. Private to the member. Only
 * `App\Support\DoneItems` writes this table.
 *
 * @property-read int $id
 * @property int $user_id
 * @property int $community_id
 * @property ?int $page_id
 * @property ?int $program_step_id
 * @property ?int $space_id
 * @property ?int $event_id
 * @property ?int $community_resource_id
 * @property ?int $program_stage_id
 * @property Carbon $marked_at
 * @property-read ?Page $page
 * @property-read ?ProgramStep $step
 * @property-read ?ProgramStage $stage
 * @property-read ?Space $space
 * @property-read ?Event $event
 * @property-read ?CommunityResource $communityResource
 */
class ProgramMark extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['user_id', 'community_id', 'page_id', 'program_step_id', 'space_id', 'event_id', 'community_resource_id', 'program_stage_id', 'marked_at'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'user_id', 'community_id', 'page_id', 'program_step_id', 'space_id', 'event_id', 'community_resource_id', 'program_stage_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['marked_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Page, covariant $this>
     */
    final public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }

    /**
     * @return BelongsTo<ProgramStep, covariant $this>
     */
    final public function step(): BelongsTo
    {
        return $this->belongsTo(ProgramStep::class, 'program_step_id');
    }

    /**
     * The stage whose result the member has
     *
     * @return BelongsTo<ProgramStage, covariant $this>
     */
    final public function stage(): BelongsTo
    {
        return $this->belongsTo(ProgramStage::class, 'program_stage_id');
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
}
