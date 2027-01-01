<?php

namespace App\Models;

use App\Http\Resources\AccessGroupResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named group of members of a community, for example "Paid members" (#1241, ADR 0025). The spaces with the "groups"
 * visibility open to the members of their groups.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property string $name
 * @property ?string $description
 * @property bool $for_new_members Every new member gets this group (#1398, ADR 0083): never on a group that an entitlement rule feeds
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ?int $cohort_id The cohort that owns the group (#2062, ADR 0108). Null for every group that people manage
 * @property-read Community $community
 * @property-read int|null $members_count
 * @property-read int|null $spaces_count
 * @property-read int|null $space_groups_count
 * @property-read int|null $rules_count
 * @property-read bool|null $rules_exists
 */
#[UseResource(AccessGroupResource::class)]
class AccessGroup extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = ['cuid', 'community_id', 'name', 'description', 'for_new_members', 'cohort_id'];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'cohort_id'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'for_new_members' => 'boolean',
        ];
    }

    /**
     * Whether every new member gets this group (#1398, ADR 0083). A model built in memory does not hold the column yet: no.
     */
    final public function isForNewMembers(): bool
    {
        return filter_var($this->getAttributes()['for_new_members'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The groups that people of the community manage: never the one of a cohort. Each list, form, link, rule, import and export reads
     * these. What opens a space reads them all
     *
     * @param  Builder<covariant AccessGroup>  $groups
     */
    final public function scopeOfPeople(Builder $groups): void
    {
        $groups->whereNull($groups->qualifyColumn('cohort_id'));
    }

    /**
     * The group of a cohort (#2062, ADR 0108). A model built in memory does not hold the column: no
     */
    final public function isOfCohort(): bool
    {
        return ($this->getAttributes()['cohort_id'] ?? null) !== null;
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    /**
     * @return BelongsToMany<User, covariant $this>
     */
    final public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'access_group_members')->withPivot('created_at');
    }

    /**
     * The reasons of the people in the group, the ended ones too (#1452, ADR 0088)
     *
     * @return HasMany<AccessGroupGrant, covariant $this>
     */
    final public function grants(): HasMany
    {
        return $this->hasMany(AccessGroupGrant::class);
    }

    /**
     * The entitlement keys that give a member this group (#1386, ADR 0047)
     *
     * @return HasMany<AccessGroupRule, covariant $this>
     */
    final public function rules(): HasMany
    {
        return $this->hasMany(AccessGroupRule::class);
    }

    /**
     * @return BelongsToMany<Space, covariant $this>
     */
    final public function spaces(): BelongsToMany
    {
        return $this->belongsToMany(Space::class, 'access_group_space');
    }

    /**
     * The space groups that the group opens whole (#1422, ADR 0041): every space of them with the "groups" visibility,
     * the spaces added later included.
     *
     * @return BelongsToMany<SpaceGroup, covariant $this>
     */
    final public function spaceGroups(): BelongsToMany
    {
        return $this->belongsToMany(SpaceGroup::class, 'access_group_space_group');
    }

    /**
     * The programs whose door the group is in (#1867, ADR 0085)
     *
     * @return BelongsToMany<Program, covariant $this>
     */
    final public function programs(): BelongsToMany
    {
        return $this->belongsToMany(Program::class, 'access_group_program');
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
