<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member who leads a cohort (#2062, ADR 0108). Its one writer is App\Support\CohortHosts, which keeps the access of the person beside
 * it. The row goes with the membership (Community::removeUser) and with the account.
 *
 * @property int $cohort_id
 * @property int $community_id
 * @property int $user_id
 * @property-read Carbon $added_at
 * @property-read Cohort $cohort
 */
class CohortHost extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['cohort_id', 'community_id', 'user_id', 'added_at'];

    /**
     * @var list<string>
     */
    protected $hidden = ['cohort_id', 'community_id', 'user_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['added_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Cohort, covariant $this>
     */
    final public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }
}
