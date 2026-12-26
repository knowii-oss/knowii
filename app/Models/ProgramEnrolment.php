<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A program that a member started (#1864, ADR 0085, point 11). Private to the member: no cuid, no API resource of its own.
 * The program answers with it, to that person only (`App\Support\ProgramProgress`).
 *
 * @property-read int $id
 * @property int $user_id
 * @property int $community_id
 * @property int $program_id
 * @property Carbon $started_at
 * @property ?int $last_step_id The step that the person opened last. Null: none yet, or it left the program
 * @property ?int $last_page_id The lesson that the person opened last in a course that is a step (#1865)
 * @property Carbon $last_activity_at
 * @property ?Carbon $completed_at A later change of the program does not take it away
 * @property-read Program $program
 * @property-read ?ProgramStep $lastStep
 * @property-read ?Page $lastPage
 */
class ProgramEnrolment extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['user_id', 'community_id', 'program_id', 'started_at', 'last_step_id', 'last_page_id', 'last_activity_at', 'completed_at'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'user_id', 'community_id', 'program_id', 'last_step_id', 'last_page_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_step_id' => 'integer',
            'last_page_id' => 'integer',
            'last_activity_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Program, covariant $this>
     */
    final public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * @return BelongsTo<ProgramStep, covariant $this>
     */
    final public function lastStep(): BelongsTo
    {
        return $this->belongsTo(ProgramStep::class, 'last_step_id');
    }

    /**
     * @return BelongsTo<Page, covariant $this>
     */
    final public function lastPage(): BelongsTo
    {
        return $this->belongsTo(Page::class, 'last_page_id');
    }
}
