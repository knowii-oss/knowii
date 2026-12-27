<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A program that comes after another one of its community (#1868, ADR 0085). What a reader gets of it comes from NextPrograms only:
 * a draft and an archived program are for the people who write the programs
 *
 * @property-read int $id
 * @property int $community_id
 * @property int $program_id
 * @property int $next_program_id
 * @property int $position
 * @property string $for_whom One line, in the words of the managers
 * @property-read Program $nextProgram
 */
class ProgramLink extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['community_id', 'program_id', 'next_program_id', 'position', 'for_whom'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'program_id', 'next_program_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * @return BelongsTo<Program, covariant $this>
     */
    final public function nextProgram(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'next_program_id');
    }
}
