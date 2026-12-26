<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item that a member marked as done in a program (#1864, ADR 0085, point 10): a page, or the step of a web address.
 * Exactly one of the two. A lesson has no mark: its row is in `lesson_progress`. Private to the member. Only
 * `App\Support\DoneItems` writes this table.
 *
 * @property-read int $id
 * @property int $user_id
 * @property int $community_id
 * @property ?int $page_id
 * @property ?int $program_step_id
 * @property Carbon $marked_at
 * @property-read ?Page $page
 * @property-read ?ProgramStep $step
 */
class ProgramMark extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['user_id', 'community_id', 'page_id', 'program_step_id', 'marked_at'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'user_id', 'community_id', 'page_id', 'program_step_id'];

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
}
