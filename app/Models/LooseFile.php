<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A file that no row of the members names: not yet, or not any more (#1943, ADR 0100). App\Support\Files\NewLines writes the line of a new
 * file, App\Support\Files\LooseFiles the one of a file that has to go from its place.
 *
 * @property-read int $id
 * @property string $place
 * @property string $path It ends with "/" for a folder with all that is in it
 * @property string $state
 * @property ?Carbon $gone_at When the place said for the first time that the file is gone
 * @property int $tries The tries that failed
 * @property Carbon $next_try_at When somebody looks at the line again
 * @property ?string $problem What the last try that failed said
 * @property Carbon $created_at
 */
class LooseFile extends Model
{
    public const UPDATED_AT = null;

    /**
     * A file that somebody adds. Its row is not there yet
     */
    public const string NEW = 'new';

    /**
     * A file that has to go
     */
    public const string GOING = 'going';

    /**
     * @var list<string>
     */
    protected $fillable = ['place', 'path', 'state', 'gone_at', 'tries', 'next_try_at', 'problem', 'created_at'];

    /**
     * The files that have to go, and that their place still has as far as we know
     *
     * @param  Builder<LooseFile>  $query
     * @return Builder<LooseFile>
     */
    final public function scopeStillThere(Builder $query): Builder
    {
        return $query->where('state', self::GOING)->whereNull('gone_at');
    }

    /**
     * These lines, for a statement that changes them: it takes its locks in the order of everybody (LooseFiles::going), so two of them
     * never wait for each other
     *
     * @param  Builder<LooseFile>  $lines
     * @return Builder<LooseFile>
     */
    final public static function inOrder(Builder $lines): Builder
    {
        return self::query()->whereIn('id', $lines->select('id')->orderBy('place')->orderBy('path')->lock('for update'));
    }

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['gone_at' => 'datetime', 'next_try_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
