<?php

namespace App\Models;

use App\Enums\KnowiiRecordingEnd;
use App\Enums\KnowiiRecordingState;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\RecordingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One recording of a session of a live room (#1939, ADR 0094). A session has one at most that is not over. Its cuid is its name on the
 * recorder, in the room, and as the folder of its files.
 *
 * App\Support\Rooms\Recordings writes its state, and App\Support\Rooms\RecordingParts what is about its files.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $event_id
 * @property int $room_session_id
 * @property string $room_name The room that the recorder entered
 * @property KnowiiRecordingState $state
 * @property ?int $started_by_id Null: the account was deleted
 * @property ?int $first_list The number of the list that it begins with. Null: the recorder has not answered to the start yet
 * @property ?Carbon $started_at From when on it stores. Null: not yet, or never
 * @property ?Carbon $ended_at
 * @property ?KnowiiRecordingEnd $stop_reason
 * @property ?Carbon $unconfirmed_at When somebody took their yes back for the first time and nobody could confirm it. The film ends here
 * @property array<string, array{int, ?int}>|null $noes When each no came in and when the recorder had it, in milliseconds. No name. Null as soon as the files are checked
 * @property ?Carbon $unanswered_since Since when the recorder does not answer
 * @property int $stored_seconds
 * @property int $size_bytes What its files take. 0 after they were deleted
 * @property bool $had_people_left_out Somebody was there while it recorded, without a yes at the end of their place. No name and no number
 * @property ?Carbon $parts_checked_at When its files were compared with the proofs. Null: it has to be done, or done again
 * @property ?Carbon $parts_deleted_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Event $event
 * @property-read Community $community
 * @property-read RoomSession $roomSession
 * @property-read ?User $startedBy
 *
 * @method static \Database\Factories\RecordingFactory factory($count = null, $state = [])
 * @method static Builder<static>|Recording newModelQuery()
 * @method static Builder<static>|Recording newQuery()
 * @method static Builder<static>|Recording query()
 * @method static Builder<static>|Recording active()
 * @method static Builder<static>|Recording withSomething()
 *
 * @mixin \Eloquent
 */
class Recording extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<RecordingFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'event_id',
        'room_session_id',
        'room_name',
        'state',
        'started_by_id',
        'first_list',
        'started_at',
        'ended_at',
        'stop_reason',
        'unconfirmed_at',
        'noes',
        'unanswered_since',
        'stored_seconds',
        'size_bytes',
        'had_people_left_out',
        'parts_checked_at',
        'parts_deleted_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'event_id',
        'room_session_id',
        'room_name',
        'started_by_id',
        'first_list',
        'noes',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'state' => KnowiiRecordingState::class,
            'stop_reason' => KnowiiRecordingEnd::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'unconfirmed_at' => 'datetime',
            'noes' => 'array',
            'unanswered_since' => 'datetime',
            'had_people_left_out' => 'boolean',
            'parts_checked_at' => 'datetime',
            'parts_deleted_at' => 'datetime',
        ];
    }

    /**
     * The ones that are not over: the recorder can still be in the room
     *
     * @param  Builder<Recording>  $query
     * @return Builder<Recording>
     */
    final public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    /**
     * The ones where something is stored, or where nobody looked yet: a recording to which nobody said yes has no file
     *
     * @param  Builder<Recording>  $query
     * @return Builder<Recording>
     */
    final public function scopeWithSomething(Builder $query): Builder
    {
        return $query->where(static fn (Builder $files): Builder => $files->whereNull('parts_checked_at')->orWhere('size_bytes', '>', 0));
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
     * @return BelongsTo<RoomSession, covariant $this>
     */
    final public function roomSession(): BelongsTo
    {
        return $this->belongsTo(RoomSession::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_id');
    }

    /**
     * @return HasMany<RecordingPerson, covariant $this>
     */
    final public function people(): HasMany
    {
        return $this->hasMany(RecordingPerson::class);
    }

    /**
     * @return HasMany<RecordingTrack, covariant $this>
     */
    final public function tracks(): HasMany
    {
        return $this->hasMany(RecordingTrack::class);
    }
}
