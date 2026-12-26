<?php

namespace App\Models;

use App\Http\Resources\ProgramStageResource;
use App\Support\ProgramCounts;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\ProgramStageFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A part of a program with one result that proves it is done (#1861, ADR 0085)
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $program_id
 * @property int $position
 * @property ?string $title Null while the program has one stage
 * @property ?string $text Why this stage: plain text of several lines
 * @property ?string $result What the person has when the stage is done: one line
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Program $program
 * @property-read Collection<int, ProgramStep> $steps
 *
 * @method static \Database\Factories\ProgramStageFactory factory($count = null, $state = [])
 */
#[UseResource(ProgramStageResource::class)]
class ProgramStage extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<ProgramStageFactory> */
    use HasFactory;

    /**
     * The numbers of its steps for the reader, and how many of the ones that count they did. Set by ProgramPaths::load
     */
    public ?ProgramCounts $counts = null;

    public int $done = 0;

    /**
     * Whether the reader said that they have the result (#1865). Set by ProgramPaths::load
     */
    public bool $hasResult = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'program_id', 'position', 'title', 'text', 'result'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'program_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'position' => 'integer',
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
     * The steps, in their order
     *
     * @return HasMany<ProgramStep, covariant $this>
     */
    final public function steps(): HasMany
    {
        return $this->hasMany(ProgramStep::class)->orderBy('position')->orderBy('id');
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
