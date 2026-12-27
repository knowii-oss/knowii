<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Nearly full" or "full": a message about a storage that the managers got (#1909, ADR 0089). It is about a community, or about
 * an account, whose personal communities share one storage. While the row stands, nobody gets the same message again. It goes
 * when the use was under 70 %, and its notifications go with it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property ?int $community_id
 * @property ?int $user_id
 * @property int $percent 80 or 100
 * @property int $used_bytes The use when the message was written
 * @property int $limit_bytes The limit when the message was written
 * @property Carbon $created_at
 * @property-read ?Community $community
 * @property-read ?User $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StorageAlert newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StorageAlert newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StorageAlert query()
 *
 * @mixin \Eloquent
 */
class StorageAlert extends Model
{
    use GeneratesCuid;

    public const UPDATED_AT = null;

    public const int NEARLY_FULL = 80;

    public const int FULL = 100;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'user_id', 'percent', 'used_bytes', 'limit_bytes'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'user_id'];

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * The account whose personal communities share the storage
     *
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
