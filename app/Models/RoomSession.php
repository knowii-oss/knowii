<?php

namespace App\Models;

use App\Enums\KnowiiRoomEndReason;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\RoomSessionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One run of the live room of an event (#1931, ADR 0092). An event has one open session at most. Who is in it is not here: only
 * the media server knows it, while the session runs.
 *
 * App\Support\Rooms\RoomSessions writes it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $event_id
 * @property string $room_name The name of the room on the media server: random, and new when the room is made again
 * @property ?int $opened_by_id Null: the account was deleted
 * @property Carbon $opened_at
 * @property ?Carbon $ended_at Null: the session is open
 * @property ?KnowiiRoomEndReason $end_reason
 * @property ?Carbon $empty_since Since when nobody is there. Null: somebody was there at the last look
 * @property ?Carbon $without_host_since Since when nobody there can run the room
 * @property ?Carbon $recording_skipped_at When the team said "Not this time" to the recording that the event plans (#1939). A recording that starts clears it
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Event $event
 * @property-read Community $community
 *
 * @method static \Database\Factories\RoomSessionFactory factory($count = null, $state = [])
 * @method static Builder<static>|RoomSession newModelQuery()
 * @method static Builder<static>|RoomSession newQuery()
 * @method static Builder<static>|RoomSession query()
 * @method static Builder<static>|RoomSession open()
 *
 * @mixin \Eloquent
 */
class RoomSession extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<RoomSessionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'event_id',
        'room_name',
        'opened_by_id',
        'opened_at',
        'ended_at',
        'end_reason',
        'empty_since',
        'without_host_since',
        'recording_skipped_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'event_id',
        'room_name',
        'opened_by_id',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'ended_at' => 'datetime',
            'end_reason' => KnowiiRoomEndReason::class,
            'empty_since' => 'datetime',
            'without_host_since' => 'datetime',
            'recording_skipped_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<RoomSession>  $query
     * @return Builder<RoomSession>
     */
    final public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return HasMany<RoomSessionRemoval, covariant $this>
     */
    final public function removals(): HasMany
    {
        return $this->hasMany(RoomSessionRemoval::class);
    }
}
