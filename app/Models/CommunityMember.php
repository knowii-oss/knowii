<?php

namespace App\Models;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiGettingStartedState;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * App\Models\CommunityMember
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $user_id
 * @property KnowiiCommunityMemberRole $role
 * @property ?KnowiiGettingStartedState $getting_started The "Getting started" card, for the member only (#1398). Null: no card
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Community $community
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereCommunityId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereCuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereGettingStarted($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereRole($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CommunityMember whereUserId($value)
 *
 * @mixin \Eloquent
 */
class CommunityMember extends Pivot
{
    // Automatically generate cuid2 for the model
    use GeneratesCuid;

    /**
     * The table associated with the pivot model.
     *
     * @var string
     */
    protected $table = 'community_members';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = true;

    /**
     * The attributes that are mass assignable. The community and the user are set by
     * attach() on the relation (which bypasses this list), never by fill().
     *
     * @var list<string>
     */
    protected $fillable = [
        'cuid',
        'role',
        'getting_started',
        // The owner before keeps the date of their first join (ADR 0035)
        'created_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'user_id',
        // The member alone reads it, through GettingStartedResource
        'getting_started',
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
            'getting_started' => KnowiiGettingStartedState::class,
        ];
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Community, covariant $this>
     */
    final public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }
}
