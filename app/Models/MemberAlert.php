<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Nearly full" or "full": a message about the number of members of a plan that the managers of a community got (#1910, ADR 0090). While
 * the row stands, nobody gets the same message again, also when people leave and others come. It goes when the plan has another number,
 * and its notifications go with it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $percent 80 or 100
 * @property int $used How many people were in the community when the message was written, with the owner
 * @property int $most The number of the plan then
 * @property Carbon $created_at
 * @property-read Community $community
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAlert newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAlert newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAlert query()
 *
 * @mixin \Eloquent
 */
class MemberAlert extends Model
{
    use GeneratesCuid;

    public const UPDATED_AT = null;

    public const int NEARLY_FULL = 80;

    public const int FULL = 100;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'percent', 'used', 'most'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id'];

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }
}
