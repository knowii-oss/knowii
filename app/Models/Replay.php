<?php

namespace App\Models;

use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\ReplayFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The replay of an event (#1936, ADR 0096): a stored film or a link, or the word of the team that there is none. At most one
 * row for an event, and no row means that nobody added anything. Whether the members have a replay is asked to the event
 * only: Event::hasPublishedReplay(), Event::publishedReplay() and Event::replayState().
 *
 * An event can have one newer film beside it (`is_next`, #1941), which only the people who run it see (MakeNextReplay).
 *
 * SaveReplay and RemoveReplay write it, and FilmMaking and FinishFilms while it is the film of a recording (#1939). To make, to publish or to
 * remove it, each one locks the row of the event first.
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
 * @property ?int $progress In percent, while the film is made
 * @property ?KnowiiFilmProblem $failed_reason Why the film waits, or why there is none
 * @property ?string $work_order What the film is made from (FilmWork::sumOf). Also while it waits, when pieces of it are there
 * @property ?string $work_sum The sum of the order, as the film maker counts it
 * @property ?string $work_path Where the film that is copied now will be
 * @property int $tries
 * @property ?Carbon $waiting_since
 * @property ?Carbon $next_try_at
 * @property ?int $missing_ms The time in which something is not in the film. Before it is stored: what the first film did not have
 * @property array<string, ?int>|null $recordings What the stored film is made from: the cuid of each recording, and where it begins in the film, in
 *                                                milliseconds (null: nothing of it could be read). Null: all recordings of the event, until the first film is stored
 * @property ?Carbon $taken_out_at Somebody in this film was taken out (#1941), and it cannot be made again: nobody publishes it any more
 * @property ?Carbon $goes_at When this film is deleted, because of `taken_out_at` (FilmsThatGo)
 * @property int $goes_told How many of the messages about it the people who run the event have
 * @property ?Carbon $made_again_at When its film was stored, if it is one that was made again without somebody (#1941)
 * @property bool $is_next The newer film, that nobody published yet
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
     * With the row of Event::replay only: the days of a person who did not agree are over (ReplayRequests::overOf)
     */
    public const string IS_HELD = 'is_held';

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
        'progress',
        'failed_reason',
        'work_order',
        'work_sum',
        'work_path',
        'tries',
        'waiting_since',
        'next_try_at',
        'missing_ms',
        'recordings',
        'taken_out_at',
        'goes_at',
        'goes_told',
        'made_again_at',
        'is_next',
    ];

    /** @var array<string, bool> */
    protected $attributes = ['is_next' => false];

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
        'work_order',
        'work_sum',
        'work_path',
        'recordings',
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
            'failed_reason' => KnowiiFilmProblem::class,
            'waiting_since' => 'datetime',
            'next_try_at' => 'datetime',
            'recordings' => 'array',
            'taken_out_at' => 'datetime',
            'goes_at' => 'datetime',
            'made_again_at' => 'datetime',
            'is_next' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * When this row was read through its event: nobody answered a person who did not agree, so the members do not have it (#1941)
     */
    final public function isHeld(): bool
    {
        return ($this->attributes[self::IS_HELD] ?? false) === true;
    }

    /**
     * Its film is made again without somebody (#1941), or that failed: only a film that was stored has the list of its recordings, and the
     * next one, which nobody waits for
     */
    final public function isMadeAgain(): bool
    {
        return ! $this->is_next && $this->source === KnowiiReplaySource::Recording && $this->recordings !== null && $this->state !== KnowiiReplayState::Ready;
    }

    /**
     * Who is in its stored film
     *
     * @return HasMany<ReplayPerson, covariant $this>
     */
    final public function people(): HasMany
    {
        return $this->hasMany(ReplayPerson::class);
    }
}
