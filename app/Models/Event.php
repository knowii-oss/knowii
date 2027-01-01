<?php

namespace App\Models;

use App\Casts\TextWithAddresses;
use App\Constants;
use App\Contracts\Comments\HoldsComments;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventReplayState;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Http\Resources\EventResource;
use App\Support\CommunityRoles;
use App\Support\Films\ReplayRequests;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSize;
use App\Support\SpaceReaders;
use App\Traits\GeneratesCuid;
use App\Traits\UsesUploads;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A dated item of an events space (#1513, ADR 0053): a title, a Markdown description, a start and an end, a host, a
 * meeting address or a place, and a cover. The start and the end are UTC instants; `time_zone` is the zone in which the
 * host entered them. "Past" is derived from the end, never stored.
 *
 * Members answer it (#1515): Yes, Replay only or No, one row per member in `event_answers`. `capacity` limits the Yes
 * answers; `replay_expected` offers "Replay only". Members comment it (#1516), with the comments of posts and resources.
 * After the event the host adds a replay and notes (#1516). The replay has its own row (#1936, ADR 0096), and this class is
 * the one place that says whether the members have it: `hasPublishedReplay`, `publishedReplay` and `replayState`.
 *
 * In place of a meeting address, the event can have a live room (#1931, ADR 0092): `has_room`, and one row of `room_sessions` for
 * each session.
 *
 * Not to confuse with the broadcast events of `app/Events/`.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $space_id
 * @property ?int $host_id Null when the account of the host was deleted ("Deleted member")
 * @property ?int $created_by The account that created the event (ADR 0053 point 5). Null when that account was deleted
 * @property string $title
 * @property string $slug
 * @property string $body
 * @property string $body_html
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string $time_zone The IANA zone in which the host entered the time
 * @property ?string $meeting_url
 * @property bool $has_room The event takes place in a live room of the platform (#1931, ADR 0092): then it has no meeting address
 * @property ?string $place
 * @property KnowiiEventLocationVisibility $location_visibility
 * @property ?int $cover_upload_id
 * @property ?string $cover_alt Empty: a decorative image
 * @property ?int $capacity The limit of places (1 to 5 000), which counts the Yes answers only. Null: no limit
 * @property bool $replay_expected The host says that a replay will exist: members may answer "Replay only"
 * @property string $notes The notes of the host after the event, in Markdown. Empty: no notes
 * @property string $notes_html
 * @property KnowiiEventState $state
 * @property int $sequence Goes up when the time, the address, the place or the state changes
 * @property ?Carbon $published_notified_at When the "new event" lines were queued
 * @property ?Carbon $reminded_24h_at The 24-hour reminder was sent or skipped (#1482); null again when the start moves
 * @property ?Carbon $reminded_1h_at The 1-hour reminder was sent or skipped (#1482); null again when the start moves
 * @property ?Carbon $replay_notified_at When the replay was told, once (#1482)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read Space $space
 * @property-read ?User $host
 * @property-read ?User $creator
 * @property-read ?Upload $cover
 * @property-read ?Replay $replay For the people who run the event. A reader asks `publishedReplay`
 * @property-read ?Replay $nextReplay
 * @property-read Collection<int, ReplayRequest> $openReplayRequests For the people who run the event
 * @property-read Collection<int, UploadUsage> $uploadUsages
 * @property-read ?int $upload_usages_count
 * @property-read Collection<int, EventAnswer> $answers
 * @property-read ?int $answers_count
 * @property-read Collection<int, Comment> $comments
 * @property-read ?int $comments_count
 * @property-read Collection<int, RoomSession> $roomSessions
 * @property-read ?int $room_sessions_count
 *
 * @method static \Database\Factories\EventFactory factory($count = null, $state = [])
 * @method static Builder<static> newModelQuery()
 * @method static Builder<static> newQuery()
 * @method static Builder<static> query()
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\EventResource>(class-string<TResource>|null $resourceClass = null)
 * @method static Builder<static>|Event findSimilarSlugs(string $attribute, array<string, scalar|list<string>|null> $config, string $slug)
 * @method static Builder<static>|Event past()
 * @method static Builder<static>|Event readableBy(\App\Models\User $user)
 * @method static Builder<static>|Event upcoming()
 * @method static Builder<static>|Event visibleTo(?\App\Models\User $user, \App\Models\Community $community)
 * @method static Builder<static>|Event whereBody($value)
 * @method static Builder<static>|Event whereBodyHtml($value)
 * @method static Builder<static>|Event whereCapacity($value)
 * @method static Builder<static>|Event whereCommunityId($value)
 * @method static Builder<static>|Event whereCoverAlt($value)
 * @method static Builder<static>|Event whereCoverUploadId($value)
 * @method static Builder<static>|Event whereCreatedAt($value)
 * @method static Builder<static>|Event whereCreatedBy($value)
 * @method static Builder<static>|Event whereCuid($value)
 * @method static Builder<static>|Event whereEndsAt($value)
 * @method static Builder<static>|Event whereHasRoom($value)
 * @method static Builder<static>|Event whereHostId($value)
 * @method static Builder<static>|Event whereId($value)
 * @method static Builder<static>|Event whereLocationVisibility($value)
 * @method static Builder<static>|Event whereMeetingUrl($value)
 * @method static Builder<static>|Event whereNotes($value)
 * @method static Builder<static>|Event whereNotesHtml($value)
 * @method static Builder<static>|Event wherePlace($value)
 * @method static Builder<static>|Event wherePublishedNotifiedAt($value)
 * @method static Builder<static>|Event whereReminded1hAt($value)
 * @method static Builder<static>|Event whereReminded24hAt($value)
 * @method static Builder<static>|Event whereReplayExpected($value)
 * @method static Builder<static>|Event whereReplayNotifiedAt($value)
 * @method static Builder<static>|Event whereSequence($value)
 * @method static Builder<static>|Event whereSlug($value)
 * @method static Builder<static>|Event whereSpaceId($value)
 * @method static Builder<static>|Event whereStartsAt($value)
 * @method static Builder<static>|Event whereState($value)
 * @method static Builder<static>|Event whereTimeZone($value)
 * @method static Builder<static>|Event whereTitle($value)
 * @method static Builder<static>|Event whereUpdatedAt($value)
 * @method static Builder<static>|Event withPublishedReplay()
 * @method static Builder<static>|Event withUniqueSlugConstraints(\Illuminate\Database\Eloquent\Model $model, string $attribute, array<string, scalar|list<string>|null> $config, string $slug)
 *
 * @mixin \Eloquent
 */
#[UseResource(EventResource::class)]
class Event extends Model implements HoldsComments
{
    use GeneratesCuid;

    /** @use HasFactory<EventFactory> */
    use HasFactory;

    use Sluggable;
    use UsesUploads;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'space_id',
        'host_id',
        'created_by',
        'title',
        'slug',
        'body',
        'body_html',
        'starts_at',
        'ends_at',
        'time_zone',
        'meeting_url',
        'has_room',
        'place',
        'location_visibility',
        'cover_upload_id',
        'cover_alt',
        'capacity',
        'replay_expected',
        'notes',
        'notes_html',
        'state',
        'sequence',
        'published_notified_at',
        'reminded_24h_at',
        'reminded_1h_at',
        'replay_notified_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'space_id',
        'host_id',
        'created_by',
        'cover_upload_id',
    ];

    /**
     * What a read already knows of the answers of this event (App\Support\EventAnswers::preload): the answer of a
     * reader by user id, and the number of Yes answers. A list then asks the database once, not once per event. Never
     * stored, never serialized.
     *
     * @var array<int, ?KnowiiEventAnswer>
     */
    private array $knownAnswers = [];

    private ?int $knownYesCount = null;

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'body' => TextWithAddresses::class,
            'notes' => TextWithAddresses::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'has_room' => 'boolean',
            'location_visibility' => KnowiiEventLocationVisibility::class,
            'capacity' => 'integer',
            'replay_expected' => 'boolean',
            'state' => KnowiiEventState::class,
            'sequence' => 'integer',
            'published_notified_at' => 'datetime',
            'reminded_24h_at' => 'datetime',
            'reminded_1h_at' => 'datetime',
            'replay_notified_at' => 'datetime',
        ];
    }

    /**
     * Past: the end is before now. Never stored (a stored state would need a job to change it, and to change it back
     * when the host moves the event).
     */
    final public function isPast(): bool
    {
        return $this->ends_at->isPast();
    }

    /**
     * Started: the start is now or before now
     */
    final public function hasStarted(): bool
    {
        return ! $this->starts_at->isFuture();
    }

    final public function isDraft(): bool
    {
        return $this->state === KnowiiEventState::Draft;
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    /**
     * The account that created the event (ADR 0053 point 5): only the owner and the admins read it
     *
     * @return BelongsTo<User, covariant $this>
     */
    final public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Upload, covariant $this>
     */
    final public function cover(): BelongsTo
    {
        return $this->belongsTo(Upload::class, 'cover_upload_id');
    }

    /**
     * The answers of members (#1515): one row per member, no row for a member who did not answer
     *
     * @return HasMany<EventAnswer, covariant $this>
     */
    final public function answers(): HasMany
    {
        return $this->hasMany(EventAnswer::class);
    }

    /**
     * The sessions of the live room of the event (#1931), the ended ones too
     *
     * @return HasMany<RoomSession, covariant $this>
     */
    final public function roomSessions(): HasMany
    {
        return $this->hasMany(RoomSession::class);
    }

    /**
     * The recordings of its sessions that stored something, also when the files went since, or where nobody looked yet
     *
     * @return HasMany<Recording, covariant $this>
     */
    final public function recordingsWithSomething(): HasMany
    {
        return $this->hasMany(Recording::class)->select(['id', 'event_id'])->whereNotNull('started_at')
            ->where(static fn (Builder $stored): Builder => $stored->withSomething()->orWhere(static fn (Builder $gone): Builder => $gone->whereNotNull('parts_deleted_at')->whereHas('people')));
    }

    /**
     * The row of the replay (#1936), published or not
     *
     * @return HasOne<Replay, covariant $this>
     */
    final public function replay(): HasOne
    {
        $replay = $this->hasOne(Replay::class)->where('is_next', false);
        $replay->select('replays.*')->selectSub(ReplayRequests::overOf('replays.event_id'), Replay::IS_HELD);

        return $replay;
    }

    /** @return HasOne<Replay, covariant $this> A newer film, until the people who run the event publish it in the place of `replay`, or keep that one (#1941) */
    final public function nextReplay(): HasOne
    {
        return $this->hasOne(Replay::class)->where('is_next', true);
    }

    /**
     * Who says that they are in the replay and did not agree (#1941), and has no answer yet. The first day first
     *
     * @return HasMany<ReplayRequest, covariant $this>
     */
    final public function openReplayRequests(): HasMany
    {
        return $this->hasMany(ReplayRequest::class)->whereNull('answered_at')->orderBy('due_at')->orderBy('id');
    }

    /**
     * The replay that the members have, or null: `replayState` holds the rule
     */
    final public function publishedReplay(): ?Replay
    {
        // Without a day of publication, no other question: a list of events did not load what the last ones need
        return $this->replay?->published_at !== null && $this->replayState() === KnowiiEventReplayState::Published ? $this->replay : null;
    }

    final public function hasPublishedReplay(): bool
    {
        return $this->publishedReplay() !== null;
    }

    /**
     * The rule of a published replay (`replayState`) for the database. It has one binding: the moment of now
     *
     * @param  literal-string  $events  The table or the alias of the events
     * @return literal-string
     */
    public static function publishedReplaySql(string $events): string
    {
        return '('.$events.".state <> 'cancelled' AND EXISTS (SELECT 1 FROM replays WHERE replays.event_id = ".$events.".id AND replays.state = 'ready' AND replays.published_at IS NOT NULL) AND ".self::isNotHeldSql($events).')';
    }

    /**
     * The members have the replay, or they get it back (`KnowiiEventReplayState::Again`): the event is no lost step of a program
     */
    final public function keepsItsReplay(): bool
    {
        return in_array($this->replayState(), [KnowiiEventReplayState::Published, KnowiiEventReplayState::Again], true);
    }

    /**
     * The same for the database, of an event that is not cancelled. It has one binding: the moment of now
     *
     * @param  literal-string  $events  The table or the alias of the events
     * @return literal-string
     */
    public static function keptReplaySql(string $events): string
    {
        return '(EXISTS (SELECT 1 FROM replays WHERE replays.event_id = '.$events.".id AND replays.published_at IS NOT NULL AND (replays.state = 'ready' OR (replays.source = 'recording' AND replays.state IN ('waiting', 'making')))) AND ".self::isNotHeldSql($events).')';
    }

    /**
     * ReplayRequests::isHeld for the database
     *
     * @param  literal-string  $events  The table or the alias of the events
     * @return literal-string
     */
    private static function isNotHeldSql(string $events): string
    {
        return 'NOT EXISTS (SELECT 1 FROM replay_requests WHERE replay_requests.event_id = '.$events.'.id AND replay_requests.answered_at IS NULL AND replay_requests.due_at <= ?)';
    }

    /**
     * The events whose replay the members have
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    final public function scopeWithPublishedReplay(Builder $query): Builder
    {
        return $query->whereRaw(self::publishedReplaySql('events'), [now()]);
    }

    /**
     * What the members read about the replay (#1936, ADR 0096), worked out at each read. A replay that is not published
     * changes nothing: the answer is the one of an event without a replay. Only a planned one is not planned any more when the film of the
     * recording failed (#1941), or when its session went by without a recording (`isWithoutRecording`). From the day on that a person who did not agree has no answer, the members have none, also before the next minute
     * takes it offline (FilmsThatGo::takeOffline). A cancelled event gives no replay: its row stays
     * for the people who run it, and the members have it again when the event is back
     */
    final public function replayState(): KnowiiEventReplayState
    {
        $replay = $this->replay;
        $isPublished = $replay?->published_at !== null && ! $replay->isHeld();

        return match (true) {
            $this->state === KnowiiEventState::Cancelled => KnowiiEventReplayState::Absent,
            $isPublished && $replay->state === KnowiiReplayState::Ready => KnowiiEventReplayState::Published,
            $isPublished && $replay->source === KnowiiReplaySource::Recording && in_array($replay->state, [KnowiiReplayState::Waiting, KnowiiReplayState::Making], true) => KnowiiEventReplayState::Again,
            $replay?->state === KnowiiReplayState::None => KnowiiEventReplayState::Unavailable,
            ! $this->replay_expected => KnowiiEventReplayState::Absent,
            // Nobody makes the film of its recording any more, until the people who run the event try again or remove it
            $replay?->source === KnowiiReplaySource::Recording && $replay->state === KnowiiReplayState::Failed => KnowiiEventReplayState::Unavailable,
            // The team said "Not this time", or nobody pressed "Record": then nobody speaks of a replay
            $this->isWithoutRecording() => $this->roomSessions->contains(fn (RoomSession $session): bool => $session->recording_skipped_at !== null && $this->wasTheTimeOf($session)) ? KnowiiEventReplayState::Unavailable : KnowiiEventReplayState::Absent,
            $this->replayPlannedUntil()->isFuture() => KnowiiEventReplayState::Planned,
            default => KnowiiEventReplayState::Unavailable,
        };
    }

    /**
     * What the people who run the event see of the replay, as one short text: a change of the replay names the version that the
     * person saw (ReplayChange). The same row gives the same text, and nothing is stored. A film that waits and a film that is
     * made are the same replay: it goes from one to the other by itself, many times, and what the person can do stays. A film that begins
     * again after a removal, a failure or a new recording is another one, also in the same state
     */
    final public function replayVersion(): string
    {
        return self::versionOf($this->replay);
    }

    /** The same for the newer film: it takes the place of the replay, so it is about both */
    final public function nextReplayVersion(): string
    {
        return substr(hash('sha256', $this->replayVersion().self::versionOf($this->nextReplay)), 0, 16);
    }

    private static function versionOf(?Replay $replay): string
    {
        $state = $replay?->state === KnowiiReplayState::Making ? KnowiiReplayState::Waiting : $replay?->state;

        return substr(hash('sha256', serialize([$replay?->cuid, $replay?->waiting_since?->getTimestamp(), $state?->value, $replay?->source?->value, $replay?->url, $replay?->path, $replay?->published_at !== null, $replay?->taken_out_at !== null])), 0, 16);
    }

    /**
     * A replay was to come from the live room, the session is over, and nothing of it was recorded. Without a published link or video there is
     * none. An event in another place, or on an instance without a recorder, still waits for its link
     */
    final public function isWithoutRecording(): bool
    {
        if ($this->replay?->source === KnowiiReplaySource::Recording || ! Recordings::isPlanned($this)) {
            return false;
        }
        $sessions = $this->roomSessions;
        $isOver = $this->isPast() || $sessions->contains($this->wasTheTimeOf(...));

        return $isOver && ! $sessions->contains(static fn (RoomSession $session): bool => $session->ended_at === null) && $this->recordingsWithSomething->isEmpty();
    }

    /**
     * The session went on after the planned start: it was no try before it, and not of another day
     */
    private function wasTheTimeOf(RoomSession $session): bool
    {
        return $session->ended_at !== null && $session->ended_at >= $this->starts_at;
    }

    /**
     * From this moment on, a planned replay that did not come is not available
     */
    final public function replayPlannedUntil(): Carbon
    {
        return $this->ends_at->copy()->addDays(Constants::EVENT_REPLAY_WAIT_DAYS);
    }

    /**
     * The comments on the event (#1516), oldest first, as the comments of a resource
     *
     * @return HasMany<Comment, covariant $this>
     */
    final public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->orderBy('created_at')->orderBy('id');
    }

    public static function commentColumn(): string
    {
        return 'event_id';
    }

    /**
     * The chat of the sessions of the event (#1935): every message, whoever reads. SessionChat says which ones a reader gets. The name
     * is the one of the route parameter {message}, for scoped bindings
     *
     * @return HasMany<ChatMessage, covariant $this>
     */
    final public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    public static function commentPayloadKey(): string
    {
        return 'event_cuid';
    }

    public static function commentPage(): array
    {
        return ['name' => 'events.show', 'parameter' => 'eventSlug'];
    }

    final public function commentTitle(): string
    {
        return $this->title;
    }

    /**
     * The answer of the member to this event, or null: what a read loaded for them, else the database
     */
    final public function answerOf(User $user): ?KnowiiEventAnswer
    {
        if (array_key_exists($user->id, $this->knownAnswers)) {
            return $this->knownAnswers[$user->id];
        }

        return $this->answers()->where('user_id', $user->id)->first()?->answer;
    }

    /**
     * The number of Yes answers that take a place: the ones of the members who can read the space of the event today
     * (EventAnswer::scopeOfReaders). The Yes of a member who lost the access takes no place until the access is back
     */
    final public function yesCount(): int
    {
        return $this->knownYesCount ?? $this->answers()->ofReaders()->where('answer', KnowiiEventAnswer::Yes->value)->count();
    }

    /**
     * The places that are left, never below 0: a host may lower the limit under the number of Yes answers, and members
     * whose access comes back may bring an event over its limit. Null: no limit
     */
    final public function placesLeft(): ?int
    {
        $limit = $this->placesLimit();

        return $limit === null ? null : max(0, $limit - $this->yesCount());
    }

    /**
     * How many Yes answers the event takes: `capacity`, and never more than its live room holds (#1932). Null: no limit
     */
    final public function placesLimit(): ?int
    {
        return RoomSize::limitOf($this);
    }

    /**
     * Whether a read already loaded the answer of this member (EventAnswers::preload)
     */
    final public function knowsAnswerOf(User $user): bool
    {
        return array_key_exists($user->id, $this->knownAnswers);
    }

    /**
     * Give the event what a read loaded: the answer of one reader, and the number of Yes answers when the read counted
     * them (null: not counted)
     */
    final public function knowAnswers(User $user, ?KnowiiEventAnswer $answer, ?int $yesCount): void
    {
        $this->knownAnswers[$user->id] = $answer;
        $this->knownYesCount = $yesCount;
    }

    /**
     * Forget what a read loaded: after a write of an answer, the next read asks the database again
     */
    final public function forgetAnswers(): void
    {
        $this->knownAnswers = [];
        $this->knownYesCount = null;
    }

    /**
     * The events that a reader may see in a list: never a draft, except their own drafts as host, and every draft for
     * the owner and the admins. The reader must already be allowed to read the space (SpacePolicy::view).
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    final public function scopeVisibleTo(Builder $query, ?User $user, Community $community): Builder
    {
        if ($user !== null && CommunityRoles::isOwnerOrAdmin($user, $community)) {
            return $query;
        }

        return $query->where(static function (Builder $inner) use ($user, $community): void {
            $inner->where('state', '!=', KnowiiEventState::Draft->value);
            if ($user !== null && $user->belongsToCommunity($community)) {
                $inner->orWhere('host_id', $user->id);
            }
        });
    }

    /**
     * The events of the spaces that one user can read today as a member of their community (#1515, "Your events"): the
     * reading rule of SpacePolicy::view for the database (App\Support\SpaceReaders, the rule of the answers that count).
     * A person who is not a member of the community gets none, also in a public space. It says nothing of the state: the
     * caller decides which drafts the user may see.
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    final public function scopeReadableBy(Builder $query, User $user): Builder
    {
        return $query->whereExists(SpaceReaders::exists('events.space_id', $user->id));
    }

    /**
     * Upcoming: the end is now or later. The drafts first (the people who may see them must not lose them under the
     * published events, design 6.1 point 5), then the next start first. The API and the page of a space use the same
     * order (#1514).
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    final public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('ends_at', '>=', now())
            // PostgreSQL sorts true after false: descending puts the drafts first
            ->orderByRaw('(state = ?) desc', [KnowiiEventState::Draft->value])
            ->orderBy('starts_at')
            ->orderBy('id');
    }

    /**
     * Past: the end is before now, the newest start first
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    final public function scopePast(Builder $query): Builder
    {
        return $query->where('ends_at', '<', now())->orderByDesc('starts_at')->orderByDesc('id');
    }

    /**
     * @return array<string, array<string, string>>
     */
    final public function sluggable(): array
    {
        return [
            'slug' => [
                // Made once from the title: the slug stays when the title changes, so links keep working
                'source' => 'title',
            ],
        ];
    }

    /**
     * Slugs only need to be unique within the space.
     *
     * @param  Builder<Event>  $query
     * @param  array<string, scalar|list<string>|null>  $config
     * @return Builder<Event>
     */
    final public function scopeWithUniqueSlugConstraints(Builder $query, Model $model, string $attribute, array $config, string $slug): Builder
    {
        /** @var Event $model */
        return $query->where('space_id', $model->space_id);
    }

    /**
     * Record the uploads that the event shows: the images of the description, of the notes (#1516) and the cover, so that
     * `uploads:prune` keeps them. syncUploadUsages() deletes every row first, so the cover comes after it.
     */
    final public function syncUploads(): void
    {
        // The images of the description and of the notes (#1516)
        $this->syncUploadUsages($this->body."\n".$this->notes);
        if ($this->cover_upload_id !== null) {
            $this->uploadUsages()->firstOrCreate(['upload_id' => $this->cover_upload_id]);
        }
    }

    protected function itemForeignKey(): string
    {
        return 'event_id';
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
