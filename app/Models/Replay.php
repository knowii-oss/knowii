<?php

namespace App\Models;

use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\ReplayFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The replay of an event (#1936, ADR 0096): a stored film or a link, or the word of the team that there is none. At most one
 * row for an event, and no row means that nobody added anything. Whether the members have a replay is asked to the event
 * only: Event::hasPublishedReplay(), Event::publishedReplay() and Event::replayState().
 *
 * SaveReplay and RemoveReplay write it. Both lock the row of the event first.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $event_id
 * @property ?KnowiiReplaySource $source Null only when the team said that there is no replay
 * @property ?string $url The address of a link: never opened by the server
 * @property KnowiiReplayState $state
 * @property ?string $disk The name of the location of this film. Null for a link
 * @property ?string $path
 * @property ?int $size_bytes
 * @property ?int $duration_ms
 * @property ?Carbon $published_at Null: the people who run the event see it, and nobody else
 * @property ?int $published_by_id Null: not published, or the account was deleted
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Event $event
 *
 * @method static \Database\Factories\ReplayFactory factory($count = null, $state = [])
 * @method static Builder<static>|Replay newModelQuery()
 * @method static Builder<static>|Replay newQuery()
 * @method static Builder<static>|Replay query()
 *
 * @mixin \Eloquent
 */
class Replay extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<ReplayFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'event_id',
        'source',
        'url',
        'state',
        'disk',
        'path',
        'size_bytes',
        'duration_ms',
        'published_at',
        'published_by_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'event_id',
        'disk',
        'path',
        'published_by_id',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'source' => KnowiiReplaySource::class,
            'state' => KnowiiReplayState::class,
            'size_bytes' => 'integer',
            'duration_ms' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
