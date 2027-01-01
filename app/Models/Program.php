<?php

namespace App\Models;

use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramState;
use App\Http\Resources\ProgramResource;
use App\Support\ProgramCounts;
use App\Support\ProgramProgress;
use App\Support\ProgramWayIn;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Closure;
use Cocur\Slugify\Slugify;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\ProgramFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A path of a community to one outcome (#1861, ADR 0085): stages with steps that point at what exists. A program opens
 * nothing: each step follows the reading rule of its target. The steps for a reader come from ProgramPaths only.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property string $title
 * @property-read string $slug It stays after a change of the title
 * @property ?string $emoji
 * @property ?string $outcome One line. Null in a draft only
 * @property ?string $description Plain text of several lines
 * @property KnowiiProgramState $state
 * @property int $position The order of the list of programs
 * @property int $version One more at each change of the program or of its path
 * @property ?Carbon $published_at The first publication
 * @property ?string $start_here_for For whom, in the words of the managers. Not null: the program is in the list "Start here"
 * @property KnowiiProgramDoor $door Who can start it (#1867)
 * @property ?string $way_in_name The words of the link for the people whom the door does not let in. With `way_in_url`, or null
 * @property ?string $way_in_url
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read Collection<int, ProgramStage> $stages
 * @property-read ?int $access_groups_count
 * @property-read Collection<int, ProgramLink> $nextLinks For the export only: NextPrograms gives a reader their list
 * @property-read Collection<int, AccessGroup> $accessGroups The groups of the door. For the people who write the programs only
 *
 * @method static \Database\Factories\ProgramFactory factory($count = null, $state = [])
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\ProgramResource>(class-string<TResource>|null $resourceClass = null)
 */
#[UseResource(ProgramResource::class)]
class Program extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<ProgramFactory> */
    use HasFactory;

    use Sluggable;

    /**
     * The slug of a title without a letter and without a digit
     */
    private const string SLUG_WITHOUT_WORDS = 'program';

    /**
     * The column holds 128 characters: the number of a second slug fits after it
     */
    private const int MAX_LENGTH_SLUG_BEFORE_ITS_NUMBER = 120;

    /**
     * Whether the reader of the answer writes the programs of the community. Not a column: ProgramPaths and the controller
     * set it
     */
    public bool $readerManages = false;

    /**
     * The numbers of the program: its steps, its time. Not a column: ProgramPaths sets it
     */
    public ?ProgramCounts $counts = null;

    /**
     * What the reader of the answer did in the program, never another person. Not a column: ProgramProgress sets it
     */
    public ?ProgramProgress $progress = null;

    /**
     * Whether the reader of the answer can start the program. Not a column: ProgramProgress sets it with the path, and
     * ProgramWayIn for a list
     */
    public ?bool $canStart = null;

    /**
     * How the reader gets access when the door does not let them in (#1867). Null for everybody else. Not a column
     */
    public ?ProgramWayIn $wayIn = null;

    /**
     * What comes next, as the reader of the answer gets it (#1868). Not a column: NextPrograms sets it, and it is null in a list
     *
     * @var Collection<int, Program>|null
     */
    public ?Collection $next = null;

    /**
     * The programs that the reader can start and did not start, when they completed this one and nothing of `$next` is left to
     * start. Not a column: NextPrograms sets it
     *
     * @var Collection<int, Program>|null
     */
    public ?Collection $others = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'title', 'emoji', 'outcome', 'description', 'state', 'position', 'version', 'published_at', 'start_here_for', 'door', 'way_in_name', 'way_in_url'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'state' => KnowiiProgramState::class,
            'door' => KnowiiProgramDoor::class,
            'position' => 'integer',
            'version' => 'integer',
            'published_at' => 'datetime',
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
     * The stages, in their order
     *
     * @return HasMany<ProgramStage, covariant $this>
     */
    final public function stages(): HasMany
    {
        return $this->hasMany(ProgramStage::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Its runs with a group of people (#2062, ADR 0108). A reader gets the ones that they know of: Cohort::knownTo()
     *
     * @return HasMany<Cohort, covariant $this>
     */
    final public function cohorts(): HasMany
    {
        return $this->hasMany(Cohort::class);
    }

    /**
     * The access groups of the door, by name (#1867). None while every member can start the program
     *
     * @return BelongsToMany<AccessGroup, covariant $this>
     */
    final public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class, 'access_group_program')->orderBy('access_groups.name')->orderBy('access_groups.id');
    }

    /**
     * What comes next, in the order of the managers (#1868), with the drafts and the archived ones: for the export only. A person
     * reads it through NextPrograms
     *
     * @return HasMany<ProgramLink, covariant $this>
     */
    final public function nextLinks(): HasMany
    {
        return $this->hasMany(ProgramLink::class)->orderBy('position');
    }

    /**
     * The starts of the members: each one is private to its person (ProgramProgress)
     *
     * @return HasMany<ProgramEnrolment, covariant $this>
     */
    final public function enrolments(): HasMany
    {
        return $this->hasMany(ProgramEnrolment::class);
    }

    /**
     * The programs whose door lets the person in, for a query. The same rule as ProgramPolicy::start has for a member, without
     * the people who write the programs
     *
     * @param  Builder<Program>  $programs
     * @return Builder<Program>
     */
    final public function scopeLetsIn(Builder $programs, User $user): Builder
    {
        return $programs->where(static fn (Builder $door): Builder => $door->where('programs.door', KnowiiProgramDoor::Members)
            ->orWhereHas('accessGroups.members', static fn (Builder $member): Builder => $member->whereKey($user->id)));
    }

    /**
     * The groups of the door are gone or not chosen yet: nobody can start the program but the people who write it (#1867)
     */
    final public function hasDoorWithoutGroup(): bool
    {
        return $this->door === KnowiiProgramDoor::Groups && $this->accessGroups->isEmpty();
    }

    final public function isDraft(): bool
    {
        return $this->state === KnowiiProgramState::Draft;
    }

    /**
     * Nobody new can start it, and the people who started it go on (#1868)
     */
    final public function isArchived(): bool
    {
        return $this->state === KnowiiProgramState::Archived;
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
     * Slugs only need to be unique within the community.
     *
     * @param  Builder<Program>  $query
     * @param  array<string, array<string>|bool|Closure|int|string|null>  $config
     * @return Builder<Program>
     */
    final public function scopeWithUniqueSlugConstraints(Builder $query, Model $model, string $attribute, array $config, string $slug): Builder
    {
        /** @var Program $model */
        return $query->where('community_id', $model->community_id);
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
