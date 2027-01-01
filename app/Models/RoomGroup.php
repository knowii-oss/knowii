<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A small group of a round (#2048, ADR 0106): a part of the session with a room of its own on the media server
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $room_round_id
 * @property int $position From 1 on: "Group 2"
 * @property string $room_name The name of its room on the media server: random, and new when the room is made again
 * @property-read RoomRound $round
 * @property-read Collection<int, User> $people
 *
 * @mixin \Eloquent
 */
class RoomGroup extends Model
{
    use GeneratesCuid;

    protected $fillable = ['cuid', 'community_id', 'room_round_id', 'position', 'room_name'];

    protected $hidden = ['id', 'community_id', 'room_round_id', 'room_name'];

    /** @return BelongsTo<RoomRound, covariant $this> */
    final public function round(): BelongsTo
    {
        return $this->belongsTo(RoomRound::class, 'room_round_id');
    }

    /** @return BelongsToMany<User, covariant $this> Who belongs here. Where they are, only the media server knows */
    final public function people(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'room_group_people');
    }
}
