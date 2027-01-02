<?php

namespace App\Models;

use App\ApiRoutes;
use App\Contracts\Conversations\LeavesConversations;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Notifications\TracksSpaceVisits;
use App\Enums\KnowiiCohortEnd;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Events\Communities\CommunityCreated;
use App\Events\Communities\CommunityDeleted;
use App\Events\Communities\CommunityUpdated;
use App\Http\Resources\CommunityResource;
use App\Support\AccessGroupMemberships;
use App\Support\ContentFiles;
use App\Support\Files\PlacesOfNewCommunities;
use App\Support\OwnershipOffers;
use App\Support\Rooms\RoomSessions;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;
use Database\Factories\CommunityFactory;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * App\Models\Community
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property string $name
 * @property string $slug
 * @property ?string $description
 * @property KnowiiCommunityVisibility $visibility
 * @property array<string, bool> $moderator_permissions
 * @property bool $direct_messages_enabled The owner turns direct messages off (#1186)
 * @property KnowiiCommunityJoinPolicy $join_policy Who can join: by invitation or open (#1486)
 * @property ?Carbon $owner_joined_at When an owner who was a member joined (ADR 0035). Null for the person who made the community
 * @property ?Carbon $joins_paused_until Until when nobody new can join by themselves (#1910). joinsPausedUntil() says whether it is over
 * @property bool $indexing_enabled Search engines may index the public spaces: off by default (#1487)
 * @property ?Carbon $dpa_accepted_at When the owner accepted the data processing agreement; null for a personal community (#1353), and when the instance had no agreement text (#1653)
 * @property ?Carbon $dpa_version The `updated` date of the agreement at that time; null when it is not known (#1353)
 * @property ?int $landing_space_id Where a new member lands after a join, or null for the community home (#1398, ADR 0083)
 * @property ?string $plan_key The plan of the community, by its key in the file of the instance (#1910, ADR 0090). Only CommunityPlan writes it and the next two, and Features answers what they mean. Null: no plan was ever settled
 * @property ?string $kept_plan_key The plan of before, which counts until the end of the change to a smaller one
 * @property ?Carbon $plan_lost_on The day of that change
 * @property-read string $images_place Where the new images of the community go (#1943, ADR 0100). FilePlaces reads it and the next two. The row of a file says where the file is
 * @property-read string $course_files_place Where the new files of its courses go
 * @property-read string $films_place Where its new films go
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property int $owner_id
 * @property-read ?Space $landingSpace
 * @property-read \Illuminate\Database\Eloquent\Collection<int, AccessGroup> $newMemberAccessGroups
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $users
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SpaceGroup> $spaceGroups
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Space> $spaces
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CommunityInvitation> $communityInvitations
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InvitationImport> $invitationImports
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InviteLink> $inviteLinks
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\CommunityResource> $communityResources
 * @property-read ?int $community_invitations_count
 * @property-read User $owner
 * @property-read ?CommunityMember $communityMember
 * @property-read ?int $users_count
 * @property-read ?int $space_groups_count
 * @property-read ?int $spaces_count
 * @property-read ?int $programs_count
 *
 * @method static \Database\Factories\CommunityFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community findSimilarSlugs(string $attribute, array<mixed> $config, string $slug)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereCuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereOwnerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereSlug($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community whereVisibility($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Community withUniqueSlugConstraints(\Illuminate\Database\Eloquent\Model $model, string $attribute, array<mixed> $config, string $slug)
 * @method TResource toResource<TResource of \Illuminate\Http\Resources\Json\JsonResource = \App\Http\Resources\CommunityResource>(class-string<TResource>|null $resourceClass = null)
 *
 * @mixin \Eloquent
 */
#[UseResource(CommunityResource::class)]
class Community extends Model
{
    // Automatically generate cuid2 for the model
    use GeneratesCuid;

    /** @use HasFactory<CommunityFactory> */
    use HasFactory;

    // Automatically generate slugs
    // Reference: https://github.com/cviebrock/eloquent-sluggable
    use Sluggable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'name',
        'slug',
        'description',
        'visibility',
        'owner_id',
        'moderator_permissions',
        'direct_messages_enabled',
        'join_policy',
        'joins_paused_until',
        'indexing_enabled',
        'dpa_accepted_at',
        'dpa_version',
        'landing_space_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'invitations',
        'owner_id',
        'landing_space_id',
        'owner_joined_at',
        'joins_paused_until',
        'plan_key',
        'kept_plan_key',
        'plan_lost_on',
        'images_place',
        'course_files_place',
        'films_place',
    ];

    /**
     * A new community gets the places of the settings for its files (#1943), whoever makes it. Without these settings, the defaults of
     * the database are the places of today
     */
    #[Override]
    protected static function booted(): void
    {
        static::creating(static function (Community $community): void {
            foreach (PlacesOfNewCommunities::columns() as $column => $place) {
                if ($community->getAttribute($column) === null) {
                    $community->setAttribute($column, $place);
                }
            }
        });
    }

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => CommunityCreated::class,
        'updated' => CommunityUpdated::class,
        'deleted' => CommunityDeleted::class,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'visibility' => KnowiiCommunityVisibility::class,
            'moderator_permissions' => 'array',
            'direct_messages_enabled' => 'boolean',
            'join_policy' => KnowiiCommunityJoinPolicy::class,
            'owner_joined_at' => 'datetime',
            'joins_paused_until' => 'datetime',
            'indexing_enabled' => 'boolean',
            'dpa_accepted_at' => 'datetime',
            'dpa_version' => 'date',
            'plan_lost_on' => 'date',
        ];
    }

    /**
     * The rights of the moderators, complete: a right that is not stored takes its default (#1240, ADR 0017).
     *
     * @return array<string, bool>
     */
    final public function moderatorPermissions(): array
    {
        // A community built in memory does not hold the database default (rules, Data 7)
        $stored = array_key_exists('moderator_permissions', $this->getAttributes()) ? $this->moderator_permissions : [];
        $permissions = [];

        foreach (KnowiiModeratorPermission::defaults() as $key => $default) {
            $permissions[$key] = (bool) ($stored[$key] ?? $default);
        }

        return $permissions;
    }

    final public function moderatorsCan(KnowiiModeratorPermission $permission): bool
    {
        return $this->moderatorPermissions()[$permission->value];
    }

    /**
     * Get the owner.
     *
     * @return BelongsTo<User, covariant $this>
     */
    final public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id', 'id');
    }

    /**
     * Get all of the users including the owner.
     *
     * @return Collection<int, User>
     */
    final public function allUsers(): Collection
    {
        return $this->users->merge([$this->owner]);
    }

    // FIXME should it be BelongsToMany<User or CommunityMember ?
    /**
     * Get all of the users that belong to the community.
     *
     * @return BelongsToMany<User, covariant $this, CommunityMember, 'communityMember'>
     */
    final public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, CommunityMember::class)
            ->withPivot('role')
            ->withTimestamps()
            ->as('communityMember');
    }

    /**
     * Determine if the given user belongs to the community.
     */
    final public function hasUser(User $user): bool
    {
        return $this->users->contains($user) || $user->ownsCommunity($this);
    }

    /**
     * Get a community member by their user ID.
     */
    final public function getMemberById(int $userId): ?CommunityMember
    {
        return CommunityMember::query()
            ->where('community_id', $this->id)
            ->where('user_id', $userId)
            ->first();
    }

    /**
     * Determine if the given email address belongs to a user in the community.
     */
    final public function hasUserWithEmail(string $email): bool
    {
        $email = mb_strtolower($email);

        return $this->allUsers()->contains(function ($user) use ($email) {
            return mb_strtolower($user->email) === $email;
        });
    }

    /**
     * The conversations of direct messages in the community (#1186). Named after the route parameter, for scoped
     * bindings.
     *
     * @return HasMany<Conversation, covariant $this>
     */
    final public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Whether members can start conversations and send direct messages (#1186). A model built in memory does not
     * hold the column yet: on by default.
     */
    final public function allowsDirectMessages(): bool
    {
        return filter_var($this->getAttributes()['direct_messages_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Who can join the community (#1486). A model built in memory does not hold the column yet: by invitation.
     */
    final public function joinPolicy(): KnowiiCommunityJoinPolicy
    {
        return array_key_exists('join_policy', $this->getAttributes()) ? $this->join_policy : KnowiiCommunityJoinPolicy::Invitation;
    }

    /**
     * Until when nobody new can join by themselves, or null: no pause (#1910). The one place that compares with the clock: a pause ends by
     * itself.
     */
    final public function joinsPausedUntil(): ?Carbon
    {
        return $this->joins_paused_until?->isFuture() === true ? $this->joins_paused_until : null;
    }

    /**
     * Whether search engines may index the public spaces of the community (#1487). Off by default, and a model built in
     * memory does not hold the column yet: off. Never a personal community.
     */
    final public function allowsIndexing(): bool
    {
        return $this->visibility !== KnowiiCommunityVisibility::Personal
            && filter_var($this->getAttributes()['indexing_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether any signed-in person with a verified address can join by themselves (#1486). Never a personal community.
     */
    final public function isOpen(): bool
    {
        return $this->visibility !== KnowiiCommunityVisibility::Personal && $this->joinPolicy() === KnowiiCommunityJoinPolicy::Open;
    }

    /**
     * The people whom a manager removed: they cannot join again by themselves (#1486).
     *
     * @return HasMany<CommunityJoinBlock, covariant $this>
     */
    final public function joinBlocks(): HasMany
    {
        return $this->hasMany(CommunityJoinBlock::class);
    }

    /**
     * The moderation cases of the community (#1394, ADR 0081): the scoped binding of the routes of the queue. Who reads
     * which case is ModerationCasePolicy and ModerationCase::scopeDecidableBy().
     *
     * @return HasMany<ModerationCase, covariant $this>
     */
    final public function moderationCases(): HasMany
    {
        return $this->hasMany(ModerationCase::class);
    }

    /**
     * Get the space groups of the community, in navigation order.
     *
     * @return HasMany<SpaceGroup, covariant $this>
     */
    final public function spaceGroups(): HasMany
    {
        return $this->hasMany(SpaceGroup::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The access groups that the people of the community manage (#1241, ADR 0025): never the one of a cohort (#2062). The API binds one of
     * them here.
     *
     * @return HasMany<AccessGroup, covariant $this>
     */
    final public function accessGroups(): HasMany
    {
        return $this->hasMany(AccessGroup::class)->ofPeople();
    }

    /**
     * The address of the group of a cohort is one of nothing for every read (#2062). An action that changes a group gets it, and refuses it
     * with its words after it asked for the right (CohortGroups)
     *
     * @param  string  $childType
     * @param  string  $value
     * @param  string|null  $field
     */
    final public function resolveChildRouteBinding($childType, $value, $field): ?Model
    {
        return $childType === ApiRoutes::PARAM_ACCESS_GROUP && ! request()->isMethodSafe()
            ? AccessGroup::query()->where('community_id', $this->id)->where('cuid', $value)->first()
            : parent::resolveChildRouteBinding($childType, $value, $field);
    }

    /**
     * The reasons of the members for the access groups, the ended ones too (#1452, ADR 0088), but for the ones of a cohort. The API binds one
     * of them here
     *
     * @return HasMany<AccessGroupGrant, covariant $this>
     */
    final public function accessGrants(): HasMany
    {
        return $this->hasMany(AccessGroupGrant::class)->whereNull('cohort_id');
    }

    /**
     * The access groups that every new member gets, the setting "New members" (#1398, ADR 0083). A group that an
     * entitlement rule feeds is never one of them: SetAccessGroupRules clears the mark.
     *
     * @return HasMany<AccessGroup, covariant $this>
     */
    final public function newMemberAccessGroups(): HasMany
    {
        return $this->hasMany(AccessGroup::class)->where('for_new_members', true);
    }

    /**
     * The landing space of the setting "New members" (#1398, ADR 0083): where a new member lands after a join that starts
     * with no page. A reader of it checks its type and the access of the member again.
     *
     * @return BelongsTo<Space, covariant $this>
     */
    final public function landingSpace(): BelongsTo
    {
        return $this->belongsTo(Space::class, 'landing_space_id');
    }

    /**
     * The member tags of the community (#1389, ADR 0060). Every answer reads them through MemberTagsOfMembers.
     *
     * @return HasMany<MemberTag, covariant $this>
     */
    final public function memberTags(): HasMany
    {
        return $this->hasMany(MemberTag::class);
    }

    /**
     * The invite links of the community (#1391, ADR 0062). Named after the route parameter, for the scoped binding
     *
     * @return HasMany<InviteLink, covariant $this>
     */
    final public function inviteLinks(): HasMany
    {
        return $this->hasMany(InviteLink::class);
    }

    /**
     * Get all the spaces of the community.
     *
     * @return HasMany<Space, covariant $this>
     */
    final public function spaces(): HasMany
    {
        return $this->hasMany(Space::class);
    }

    /**
     * The communities that the person shares with others: the ones that they own or are a member of. The personal community of an
     * account is its own place, not a community that it shares
     *
     * @param  Builder<Community>  $communities
     * @return Builder<Community>
     */
    final public function scopeSharedWith(Builder $communities, User $user): Builder
    {
        return $communities->where('visibility', '!=', KnowiiCommunityVisibility::Personal)->where(static fn (Builder $mine): Builder => $mine
            ->where('owner_id', $user->id)
            ->orWhereIn('id', CommunityMember::query()->where('user_id', $user->id)->select('community_id')));
    }

    /**
     * The plans that were given by hand (#1910, ADR 0090). Named after the route parameter, for the scoped binding
     *
     * @return HasMany<CommunityPlanGrant, covariant $this>
     */
    final public function planGrants(): HasMany
    {
        return $this->hasMany(CommunityPlanGrant::class);
    }

    /**
     * The programs (#1861, ADR 0085). Named after the route parameter, for the scoped binding
     *
     * @return HasMany<Program, covariant $this>
     */
    final public function programs(): HasMany
    {
        return $this->hasMany(Program::class);
    }

    /**
     * Get the resources of all the resources spaces of the community (ADR 0015).
     *
     * @return HasMany<\App\Models\CommunityResource, covariant $this>
     */
    final public function communityResources(): HasMany
    {
        // The model, not the API resource class imported above
        return $this->hasMany(\App\Models\CommunityResource::class);
    }

    /**
     * The 10 most recent resources of the given spaces (the resources spaces that a member can see).
     *
     * @param  array<int, int>  $spaceIds
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\CommunityResource>
     */
    final public function recentResources(array $spaceIds): \Illuminate\Database\Eloquent\Collection
    {
        return $this->communityResources()
            ->whereIn('space_id', $spaceIds)
            ->with(['resource', 'curator', 'space'])
            ->newestFirst()
            ->limit(10)
            ->get();
    }

    /**
     * Get all of the pending user invitations for the community.
     *
     * @return HasMany<CommunityInvitation, covariant $this>
     */
    final public function communityInvitations(): HasMany
    {
        return $this->hasMany(CommunityInvitation::class);
    }

    /**
     * The imports of invitations from a file (#1390, ADR 0061). Named after the route parameter, for the scoped binding
     *
     * @return HasMany<InvitationImport, covariant $this>
     */
    final public function invitationImports(): HasMany
    {
        return $this->hasMany(InvitationImport::class);
    }

    /**
     * Remove the given user from the community. A member who leaves and a member whom a manager removes both go through
     * here: only the removal writes a join block (RemoveCommunityMember, #1486).
     */
    final public function removeUser(User $user): void
    {
        // One transaction: every step or none (it nests as a savepoint in the transaction of a caller)
        DB::transaction(function () use ($user) {
            // The community before the memberships, as every action that locks groups or memberships
            self::query()->whereKey($this->id)->lock('for key share')->first(['id']);
            $this->users()->detach($user);
            // A former member keeps no access group of the community. Of the reasons, only the ones with a length stay, ended
            // (#1241, #1452)
            AccessGroupMemberships::forget($this, $user);
            // Nor a tag of it (#1389, ADR 0060): a member who comes back starts with none
            DB::table('member_tag_members')
                ->where('user_id', $user->id)
                ->whereIn('member_tag_id', $this->memberTags()->select('id'))
                ->delete();
            // Nor the question to become its owner (#1910): after the membership, whose lock a new question takes
            OwnershipOffers::endFor($user, $this);
            // Nor the record of a join through one of its invite links (#1391, ADR 0062): the count of the link stays
            DB::table('invite_link_uses')
                ->where('user_id', $user->id)
                ->whereIn('invite_link_id', $this->inviteLinks()->select('id'))
                ->delete();
            // Nor a course progress in it (#1304, ADR 0034)
            DB::table('lesson_progress')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            // Nor their quiz results (#1335, ADR 0038)
            DB::table('quiz_results')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            // Nor the programs that they started and what they marked in them (#1864, ADR 0085)
            DB::table('program_enrolments')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            DB::table('program_marks')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            // Nor their place as a host of its cohorts (#2062): the access went with the groups above
            DB::table('cohort_hosts')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            // Nor their place in one, kept or taken (#2063). That a host took them out stays, or a new join would be a way around it
            DB::table('cohort_places')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            DB::table('cohort_members')->where('community_id', $this->id)->where('user_id', $user->id)
                ->where(static fn (QueryBuilder $row) => $row->whereNull('ended_at')->orWhere('end_reason', '!=', KnowiiCohortEnd::TakenOut->value))->delete();
            // Nor their answers to its events (#1515, ADR 0053): a member who comes back starts with none
            DB::table('event_answers')->where('community_id', $this->id)->where('user_id', $user->id)->delete();
            // Nor their notifications (#1474, ADR 0042)
            app(PrunesNotifications::class)->forMember($user, $this);
            // Nor their visits of its spaces (#1476, ADR 0048)
            app(TracksSpaceVisits::class)->forget($user, $this);
            // Nor its group conversations, by the rule of a leave (ADR 0028 point 6): a member who comes back gets none of
            // them back. A one-to-one conversation keeps them, for a return (point 7)
            app(LeavesConversations::class)->forFormerMember($user, $this);
        });
    }

    /**
     * Purge all of the community's resources, with its files.
     */
    final public function purge(): void
    {
        // The community, then its groups in the order of the id, as every action that locks groups or memberships
        DB::transaction(function (): void {
            // A try that a deadlock ended can have come to the delete already: the row says whether the community is there, not the model
            $this->exists = self::query()->whereKey($this->id)->lockForUpdate()->first(['id']) !== null;
            // Under the lock: the list holds every file, a new one waits for the row of the community
            $files = ContentFiles::ofCommunity($this);
            AccessGroup::query()->where('community_id', $this->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $this->users()->detach();
            RoomSessions::endWith(Event::query()->where('community_id', $this->id));
            $this->delete();
            $files->go();
        });
    }

    /**
     * Return the sluggable configuration array for this model.
     * Reference: https://github.com/cviebrock/eloquent-sluggable
     *
     * @return array<string,array<string,string>>
     */
    final public function sluggable(): array
    {
        // The slug is derived from the name (and uniqueness is ensured)
        return [
            'slug' => [
                'source' => 'name',
            ],
        ];
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
