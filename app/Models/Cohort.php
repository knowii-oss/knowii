<?php

namespace App\Models;

use App\Enums\KnowiiCohortEntry;
use App\Enums\KnowiiCohortPhase;
use App\Enums\KnowiiCohortState;
use App\Http\Resources\CohortResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Cocur\Slugify\Slugify;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\CohortFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon as SupportCarbon;

/**
 * One run of a program with a group of people (#2062, ADR 0108): its dates, its hosts and the one access group that it owns. The days
 * are the ones of its time zone.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $program_id
 * @property string $title
 * @property-read string $slug It stays after a change of the title
 * @property KnowiiCohortState $state
 * @property KnowiiCohortEntry $entry
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on The last day, a day of the cohort
 * @property ?CarbonImmutable $entry_until The last day of the entry by the door. Null: the last day of the cohort
 * @property string $time_zone
 * @property ?int $places Null: no limit. The hosts take none
 * @property ?Carbon $opened_at The first opening
 * @property Carbon $created_at
 * @property Carbon $updated_at It is later after each change, also after two in one second: a client sends it back as `version_at`
 * @property-read Community $community
 * @property-read Program $program
 * @property-read AccessGroup $accessGroup
 * @property-read Collection<int, User> $hosts
 *
 * @method static \Database\Factories\CohortFactory factory($count = null, $state = [])
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\CohortResource>(class-string<TResource>|null $resourceClass = null)
 */
#[UseResource(CohortResource::class)]
class Cohort extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<CohortFactory> */
    use HasFactory;

    use Sluggable;

    private const string SLUG_WITHOUT_WORDS = 'cohort';

    /** The column holds 128 characters: the number of a second slug fits after it */
    private const int MAX_LENGTH_SLUG_BEFORE_ITS_NUMBER = 120;

    /** Whether the reader of the answer runs the cohort: a host, or a person who writes the programs. Not a column: CohortAccess sets it */
    public bool $readerRuns = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'program_id', 'title', 'state', 'entry', 'starts_on', 'ends_on', 'entry_until', 'time_zone', 'places', 'opened_at'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'program_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'state' => KnowiiCohortState::class,
            'entry' => KnowiiCohortEntry::class,
            'starts_on' => 'immutable_date:Y-m-d',
            'ends_on' => 'immutable_date:Y-m-d',
            'entry_until' => 'immutable_date:Y-m-d',
            'places' => 'integer',
            'opened_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsTo<Program, covariant $this>
     */
    final public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * The group that opens its spaces. Only the cohort changes who is in it
     *
     * @return HasOne<AccessGroup, covariant $this>
     */
    final public function accessGroup(): HasOne
    {
        return $this->hasOne(AccessGroup::class);
    }

    /**
     * The hosts, by name. CohortHosts is the one writer
     *
     * @return BelongsToMany<User, covariant $this>
     */
    final public function hosts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'cohort_hosts')->withPivot('added_at')->orderByRaw('lower(users.name)')->orderBy('users.id');
    }

    /**
     * The cohorts that a member knows of who does not write the programs: the ones that they host, and the open ones that the door lets
     * people in. A cohort for named people is not in it
     *
     * @param  Builder<Cohort>  $cohorts
     * @return Builder<Cohort>
     */
    final public function scopeKnownTo(Builder $cohorts, User $member): Builder
    {
        return $cohorts->where(static fn (Builder $known): Builder => $known
            ->where(static fn (Builder $open): Builder => $open->where('cohorts.state', KnowiiCohortState::Open)->where('cohorts.entry', KnowiiCohortEntry::Door))
            ->orWhereIn('cohorts.id', CohortHost::query()->where('user_id', $member->id)->select('cohort_id')));
    }

    /**
     * Where the cohort is now. Days are compared, and no midnight is made: a change of the clock can leave a day without one
     */
    final public function phase(): KnowiiCohortPhase
    {
        $today = CarbonImmutable::now($this->time_zone)->toDateString();

        return match (true) {
            $today < $this->starts_on->toDateString() => KnowiiCohortPhase::Coming,
            $today > $this->ends_on->toDateString() => KnowiiCohortPhase::Ended,
            default => KnowiiCohortPhase::Running,
        };
    }

    final public function hasEnded(): bool
    {
        return $this->phase() === KnowiiCohortPhase::Ended;
    }

    /**
     * The column has whole seconds: a second change in one second takes the next one, so `version_at` finds it
     */
    final public function freshTimestamp(): SupportCarbon
    {
        $now = SupportCarbon::now()->startOfSecond();
        $last = $this->exists ? $this->updated_at : null;

        return $last !== null && $now->lessThanOrEqualTo($last) ? SupportCarbon::instance($last)->addSecond() : $now;
    }

    /**
     * @return array<string, array<string, string|int|Closure>>
     */
    final public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'title',
                'method' => static function (string $title, string $separator): string {
                    $slug = (new Slugify)->slugify($title, $separator);

                    return $slug === '' ? self::SLUG_WITHOUT_WORDS : $slug;
                },
                'maxLength' => self::MAX_LENGTH_SLUG_BEFORE_ITS_NUMBER,
            ],
        ];
    }

    /**
     * Slugs only need to be unique within the program.
     *
     * @param  Builder<Cohort>  $query
     * @param  array<string, array<string>|bool|Closure|int|string|null>  $config
     * @return Builder<Cohort>
     */
    final public function scopeWithUniqueSlugConstraints(Builder $query, Model $model, string $attribute, array $config, string $slug): Builder
    {
        /** @var Cohort $model */
        return $query->where('program_id', $model->program_id);
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
