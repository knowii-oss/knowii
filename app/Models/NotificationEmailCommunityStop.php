<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A community whose notification email a member stopped (#1393, ADR 0084). No row means that its email goes, with the other
 * choices of the member. Private: only the member reads it. It lives while the member is in the community.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $user_id
 * @property int $community_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Community $community
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailCommunityStop newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailCommunityStop newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailCommunityStop query()
 *
 * @mixin \Eloquent
 */
class NotificationEmailCommunityStop extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'community_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'user_id',
        'community_id',
    ];

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }
}
