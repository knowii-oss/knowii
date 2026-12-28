<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A person whom the team removed from a session of a live room (#1931, ADR 0092): they do not come back to this session, and do
 * not run it (EventPolicy::joinRoom, runRoom). The rows go when the session ends.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $room_session_id
 * @property int $user_id
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 *
 * @method static Builder<static>|RoomSessionRemoval newModelQuery()
 * @method static Builder<static>|RoomSessionRemoval newQuery()
 * @method static Builder<static>|RoomSessionRemoval query()
 *
 * @mixin \Eloquent
 */
class RoomSessionRemoval extends Model
{
    use GeneratesCuid;

    /**
     * Whether the team removed this person from the open session of the event
     */
    public static function holds(User $user, Event $event): bool
    {
        return self::ofOpenSession($event)->where('user_id', $user->id)->exists();
    }

    /**
     * The people whom the team removed from the open session of the event
     *
     * @return Builder<self>
     */
    public static function ofOpenSession(Event $event): Builder
    {
        /** @var Builder<self> $removals */
        $removals = self::query()->whereIn('room_session_id', RoomSession::query()->open()->where('event_id', $event->id)->select('id'));

        return $removals;
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'room_session_id',
        'user_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'room_session_id',
        'user_id',
    ];
}
