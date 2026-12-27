<?php

namespace App\Models;

use App\CommunityInvitation as KnowiiCommunityInvitation;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiInvitationBounceType;
use App\Http\Resources\CommunityInvitationResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Community invitations (#1242): an email address invited with a role. The link of the email is valid for
 * VALIDITY_DAYS days; inviting the same address again replaces the invitation. An invitation can carry access groups and
 * member tags that the person gets when they accept it (#1390, ADR 0061).
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property string $email
 * @property KnowiiCommunityMemberRole $role
 * @property ?Carbon $bounced_at When the mail provider reported that the invitation email did not arrive (#1478)
 * @property ?KnowiiInvitationBounceType $bounce_type `hard` or `soft` (#1478)
 * @property ?int $invited_by_id Who sent it: the giver of the access groups that it gives (#1452, ADR 0088). Null: the account is gone
 * @property ?int $access_days How many days the access groups of the invitation last after the join (#1452, ADR 0088). Null: no end
 * @property bool $hidden_from_member_list The join hides the person from the member lists (#1396, ADR 0079): only the import of an audience file sets it
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Community $community
 * @property-read ?User $invitedBy
 * @property-read Collection<int, AccessGroup> $accessGroups
 * @property-read Collection<int, MemberTag> $memberTags
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereCommunityId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereCuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereRole($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityInvitation whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
#[UseResource(CommunityInvitationResource::class)]
class CommunityInvitation extends KnowiiCommunityInvitation
{
    public const int VALIDITY_DAYS = 7;

    // Automatically generate cuid2 for the model
    use GeneratesCuid;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'cuid',
        'email',
        'role',
    ];

    /**
     * A new invitation does not hide the person, as the default of the column: the model knows it from its first write
     * (#1396). Only the confirm of an import writes another value, with its own insert
     */
    protected $attributes = [
        'hidden_from_member_list' => false,
    ];

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'role' => KnowiiCommunityMemberRole::class,
            'bounced_at' => 'datetime',
            'bounce_type' => KnowiiInvitationBounceType::class,
            'hidden_from_member_list' => 'boolean',
            'access_days' => 'integer',
        ];
    }

    /**
     * The access groups that the person gets at the join, by hand (#1390). A deleted group leaves the invitation.
     *
     * @return BelongsToMany<AccessGroup, covariant $this>
     */
    final public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class, 'community_invitation_access_groups');
    }

    /**
     * The member tags that the person gets at the join (#1390, the contract of ADR 0060). A deleted tag leaves the
     * invitation.
     *
     * @return BelongsToMany<MemberTag, covariant $this>
     */
    final public function memberTags(): BelongsToMany
    {
        return $this->belongsToMany(MemberTag::class, 'community_invitation_member_tags');
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }

    final public function expiresAt(): Carbon
    {
        return $this->created_at->copy()->addDays(self::VALIDITY_DAYS);
    }

    final public function isExpired(): bool
    {
        return $this->expiresAt()->isPast();
    }
}
