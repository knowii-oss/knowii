<?php

namespace App\Models;

use App\Http\Resources\OwnershipOfferResource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The owner of a community asks a member to become its owner (#1910, ADR 0035). Nothing changes before the yes. The row goes when
 * the owner takes the question back. After an answer, and without one, it stays for some days;
 * App\Support\OwnershipOffers says whether it is still open. Never serialized: OwnershipOfferResource and the exports read it.
 *
 * @property-read int $id
 * @property-read string $cuid An answer names it: a new question of the same owner to the same person has another one
 * @property int $community_id
 * @property int $owner_id
 * @property ?int $user_id Null when the member deleted the account: the question is over
 * @property bool $accept_member_role The owner agrees to become a member when the team has no free place at the yes
 * @property Carbon $created_at
 * @property Carbon $ends_at A no, a leave and a new password of the owner end the question at once
 * @property bool $said_no
 * @property ?Carbon $told_at When the owner was told that no answer came, or the member said yes
 * @property-read Community $community
 * @property-read User $owner
 * @property-read ?User $member
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OwnershipOffer newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OwnershipOffer newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OwnershipOffer query()
 *
 * @mixin \Eloquent
 */
#[UseResource(OwnershipOfferResource::class)]
class OwnershipOffer extends Model
{
    use GeneratesCuid;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'owner_id',
        'user_id',
        'accept_member_role',
        'created_at',
        'ends_at',
        'said_no',
        'told_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'owner_id',
        'user_id',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'accept_member_role' => 'boolean',
            'created_at' => 'datetime',
            'ends_at' => 'datetime',
            'said_no' => 'boolean',
            'told_at' => 'datetime',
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
     * @return BelongsTo<User, covariant $this>
     */
    final public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
