<?php

namespace App\Models;

use App\Enums\KnowiiCohortEnd;
use App\Http\Resources\CohortMemberResource;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person who said yes to a cohort (#2063, ADR 0108), with the date of the yes and the number of the text that they read (CohortNotice).
 * While the row is open, the person is in the access group of the cohort: CohortPeople changes the two together. The row goes with the
 * membership, but for who was taken out.
 *
 * @property-read int $id
 * @property int $cohort_id
 * @property int $community_id
 * @property int $user_id
 * @property Carbon $notice_at
 * @property int $notice_version
 * @property Carbon $entered_at
 * @property ?Carbon $ended_at
 * @property ?KnowiiCohortEnd $end_reason
 * @property-read Cohort $cohort
 * @property-read User $user
 */
#[UseResource(CohortMemberResource::class)]
class CohortMember extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['cohort_id', 'community_id', 'user_id', 'notice_at', 'notice_version', 'entered_at', 'ended_at', 'end_reason'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'cohort_id', 'community_id', 'user_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['notice_at' => 'datetime', 'notice_version' => 'integer', 'entered_at' => 'datetime', 'ended_at' => 'datetime', 'end_reason' => KnowiiCohortEnd::class];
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
