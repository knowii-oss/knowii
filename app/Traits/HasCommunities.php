<?php

namespace App\Traits;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\MemberTag;
use App\Models\Space;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * @property-read Collection<int, Community> $allCommunities
 * @property-read Collection<int, Community> $ownedCommunities
 * @property-read Collection<int, Community> $communities
 * @property-read \Illuminate\Database\Eloquent\Collection<int, AccessGroup> $accessGroups
 * @property-read \Illuminate\Database\Eloquent\Collection<int, MemberTag> $memberTags
 * @property Community $personalCommunity
 */
trait HasCommunities
{
    /**
     * Get all of the communities the user owns or belongs to.
     *
     * @return Collection<int, Community>
     */
    final public function allCommunities(): Collection
    {
        return $this->ownedCommunities->merge($this->communities)->sortBy('name');
    }

    /**
     * Get all of the communities the user owns.
     *
     * @return HasMany<Community, covariant $this>
     */
    final public function ownedCommunities(): HasMany
    {
        return $this->hasMany(Community::class, 'owner_id');
    }

    /**
     * Get all of the communities the user belongs to.
     *
     * @return BelongsToMany<Community, covariant $this, CommunityMember>
     */
    final public function communities(): BelongsToMany
    {
        return $this->belongsToMany(Community::class, CommunityMember::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Determine if the user owns the given community.
     */
    final public function ownsCommunity(Community $community): bool
    {
        return $this->id == $community->owner_id;
    }

    /**
     * The access groups of the user, in all communities (#1241, ADR 0025).
     *
     * @return BelongsToMany<AccessGroup, covariant $this>
     */
    final public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class, 'access_group_members')->withPivot('created_at');
    }

    /**
     * The reasons of the user for their access groups, in all communities, the ended ones too (#1452, ADR 0088). An answer
     * goes through AccessReasonFor, which decides who reads what
     *
     * @return HasMany<AccessGroupGrant, covariant $this>
     */
    final public function accessGroupGrants(): HasMany
    {
        return $this->hasMany(AccessGroupGrant::class);
    }

    /**
     * The reasons of the user that ended, also the ones whose end passed and that nobody wrote yet
     *
     * @return HasMany<AccessGroupGrant, covariant $this>
     */
    final public function endedAccessGroupGrants(): HasMany
    {
        return $this->accessGroupGrants()->where(static fn (Builder $over) => $over->whereNotNull('ended_at')->orWhere('ends_at', '<=', now()));
    }

    /**
     * The member tags of the user, in all communities, of both visibilities (#1389, ADR 0060): for the export of the
     * member. An answer to another reader goes through MemberTagsOfMembers.
     *
     * @return BelongsToMany<MemberTag, covariant $this>
     */
    final public function memberTags(): BelongsToMany
    {
        return $this->belongsToMany(MemberTag::class, 'member_tag_members')->withPivot('created_at');
    }

    /**
     * Whether the user is in one of the access groups that open the space, the ones of the space itself or the ones of
     * its space group (#1241, #1422, ADR 0041). The groups of the user load once per request (the relation is cached on
     * the model), the groups of the space and of its space group too.
     */
    final public function isInAccessGroupOf(Space $space): bool
    {
        $openingIds = $space->openingAccessGroupIds();
        if ($openingIds === []) {
            return false;
        }

        return $this->accessGroups->contains(fn (AccessGroup $group) => in_array($group->id, $openingIds, true));
    }

    /**
     * Determine if the user belongs to the given community.
     */
    final public function belongsToCommunity(Community $community): bool
    {
        return $this->ownsCommunity($community) || $this->communities->contains(function ($t) use ($community) {
            return $t->id === $community->id;
        });
    }

    /**
     * Determine if the user has the given role in the given community.
     */
    final public function hasCommunityRole(Community $community, KnowiiCommunityMemberRole $role): bool
    {
        if (! $this->belongsToCommunity($community)) {
            return false;
        }

        if ($this->ownsCommunity($community)) {
            return true;
        }

        $communityMember = $community->getMemberById($this->id);

        if (! $communityMember) {
            return false;
        }

        return $communityMember->role === $role;
    }
}
