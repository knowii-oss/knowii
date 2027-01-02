<?php

namespace App\Models;

use App\Http\Resources\CohortPlaceResource;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A place that a host keeps for a member (#2063, ADR 0108). It counts as a place of the cohort until the person says "No, thank you"
 * (`declined_at`), and goes when they enter. The row goes with the membership.
 *
 * @property-read int $id
 * @property int $cohort_id
 * @property int $community_id
 * @property int $user_id
 * @property ?int $given_by_id
 * @property Carbon $given_at
 * @property ?Carbon $declined_at
 * @property-read Cohort $cohort
 * @property-read User $user
 */
#[UseResource(CohortPlaceResource::class)]
class CohortPlace extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['cohort_id', 'community_id', 'user_id', 'given_by_id', 'given_at', 'declined_at'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'cohort_id', 'community_id', 'user_id', 'given_by_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['given_at' => 'datetime', 'declined_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Cohort, covariant $this>
     */
    final public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
