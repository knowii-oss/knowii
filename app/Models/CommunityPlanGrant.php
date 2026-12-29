<?php

namespace App\Models;

use App\Enums\KnowiiPlanEndKind;
use App\Http\Resources\CommunityPlanGrantResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A plan, or an exemption, that an administrator of the instance gave to a community by hand (#1910, ADR 0090). GiveCommunityPlan and
 * EndCommunityPlan write it, and CommunityPlan ends it after its last day. A row that ended stays, and never runs again.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property string $plan_key The key of the plan in the file of the instance, or `all` for an exemption
 * @property string $reason The owner and the admins of the community read it
 * @property ?int $given_by_id Null: the command line, or an account that is gone
 * @property Carbon $starts_on
 * @property ?Carbon $ends_on The last day, in UTC: it counts in full. Null: it has no last day
 * @property ?Carbon $ended_at
 * @property ?KnowiiPlanEndKind $end_kind
 * @property ?int $ended_by_id
 * @property ?string $end_reason Only for an end by hand. The owner and the admins of the community read it
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read ?User $givenBy
 * @property-read ?User $endedBy
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityPlanGrant running()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityPlanGrant newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityPlanGrant newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityPlanGrant query()
 *
 * @mixin \Eloquent
 */
#[UseResource(CommunityPlanGrantResource::class)]
class CommunityPlanGrant extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'community_id',
        'plan_key',
        'reason',
        'given_by_id',
        'starts_on',
        'ends_on',
        'ended_at',
        'end_kind',
        'ended_by_id',
        'end_reason',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'given_by_id', 'ended_by_id', 'givenBy', 'endedBy'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'ended_at' => 'datetime',
            'end_kind' => KnowiiPlanEndKind::class,
        ];
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }

    /**
     * The ones that hold today
     *
     * @param  Builder<self>  $query
     */
    final public function scopeRunning(Builder $query): void
    {
        $today = CarbonImmutable::now('UTC')->toDateString();
        $query->whereNull('ended_at')->where('starts_on', '<=', $today)
            ->where(static fn (Builder $end) => $end->whereNull('ends_on')->orWhere('ends_on', '>=', $today));
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_id');
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_id');
    }
}
