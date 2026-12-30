<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * What the instance knows of an added place for the files of the members (#1943, ADR 0100). `storage:check` writes it. The settings say
 * where the place is, and its mark says whether a folder is this place.
 *
 * @property-read int $id
 * @property string $name The name in STORAGE_PLACES
 * @property string $holds `private-files` or `images`: written once
 * @property string $mark The same words as in the file of the place (App\Support\Files\PlaceMark)
 * @property Carbon $opened_at
 * @property ?string $problem The last problem that a process found, in plain words
 * @property ?Carbon $problem_at
 * @property ?string $problem_from The name of the server or of the container that found it
 */
class StoragePlace extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'holds', 'mark', 'opened_at', 'problem', 'problem_at', 'problem_from'];

    /**
     * @var list<string>
     */
    protected $hidden = ['mark'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['opened_at' => 'datetime', 'problem_at' => 'datetime'];
    }
}
