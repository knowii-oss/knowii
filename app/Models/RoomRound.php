<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The time in which the small groups of a live session are open (#2048, ADR 0106). A session has one open round at most. The rows are a state
 * of the open session: they go when it ends. App\Support\Rooms\RoomRounds writes them.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $room_session_id
 * @property Carbon $closes_at
 * @property ?Carbon $closed_at Null: nobody closed it yet. From `closes_at` on it is over all the same
 * @property Carbon $created_at When it opened
 *
 * @mixin \Eloquent
 */
class RoomRound extends Model
{
    use GeneratesCuid;

    protected $fillable = ['cuid', 'community_id', 'room_session_id', 'closes_at', 'closed_at'];

    protected $hidden = ['id', 'community_id', 'room_session_id'];

    /** @return array<string, string> */
    final public function casts(): array
    {
        return ['closes_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return HasMany<RoomGroup, covariant $this> */
    final public function groups(): HasMany
    {
        return $this->hasMany(RoomGroup::class)->orderBy('position');
    }
}
