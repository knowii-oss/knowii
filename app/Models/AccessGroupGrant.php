<?php

namespace App\Models;

use App\Enums\KnowiiAccessReasonKind;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reason why a person is in an access group (#1452, ADR 0088). Only AccessGroupMemberships writes it, together with the
 * row of `access_group_members`, which every reader of access reads. A reason that ended stays for
 * `retention.ended_grants_days` and never comes back: a new reason is a new row. AccessReasonFor decides who reads what of it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $access_group_id
 * @property int $user_id
 * @property KnowiiAccessReasonKind $kind
 * @property ?int $granted_by_id Who gave it, for `manual` and `invitation`
 * @property ?int $invite_link_id Only for `invite_link`
 * @property ?int $cohort_id Exactly for `cohort`
 * @property Carbon $starts_at
 * @property ?Carbon $ends_at Null: no end
 * @property ?Carbon $ends_set_at When somebody chose this end. The reminder waits for some minutes after it
 * @property bool $waits_for_start The start did not come yet: AccessGroupMemberships opens it
 * @property ?int $changed_by_id The last person who changed a date or the note
 * @property ?int $access_days The length that it came with, from an invitation or a link (AccessGroupMemberships::give()). It stays when the end moves
 * @property ?string $note
 * @property ?Carbon $ended_at Null while the reason is not ended
 * @property ?int $ended_by_id The manager who took it away
 * @property ?Carbon $reminded_at
 * @property-read AccessGroup $accessGroup
 * @property-read User $user
 * @property-read ?User $grantedBy
 * @property-read ?User $endedBy
 * @property-read ?User $changedBy
 * @property-read ?InviteLink $inviteLink
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupGrant active()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupGrant newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupGrant newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupGrant query()
 *
 * @mixin \Eloquent
 */
class AccessGroupGrant extends Model
{
    use GeneratesCuid;

    /**
     * The note that the migration wrote on the reasons without a giver. It is for the managers
     */
    public const string NOTE_OF_BEFORE = 'Given before the reasons were kept';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'community_id',
        'access_group_id',
        'user_id',
        'kind',
        'granted_by_id',
        'invite_link_id',
        'cohort_id',
        'starts_at',
        'ends_at',
        'ends_set_at',
        'waits_for_start',
        'access_days',
        'changed_by_id',
        'note',
        'ended_at',
        'ended_by_id',
        'reminded_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'access_group_id',
        'user_id',
        'granted_by_id',
        'invite_link_id',
        'cohort_id',
        'changed_by_id',
        'ended_by_id',
        'reminded_at',
        'ends_set_at',
        'waits_for_start',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'kind' => KnowiiAccessReasonKind::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'ends_set_at' => 'datetime',
            'waits_for_start' => 'boolean',
            'access_days' => 'integer',
            'ended_at' => 'datetime',
            'reminded_at' => 'datetime',
        ];
    }

    final public function getRouteKeyName(): string
    {
        return 'cuid';
    }

    /**
     * The reasons that hold now: not ended, the start passed, the end did not
     *
     * @param  Builder<self>  $query
     */
    final public function scopeActive(Builder $query): void
    {
        self::whereActive($query);
    }

    /**
     * The same, for the query of a relation
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function whereActive(Builder $query, ?CarbonInterface $now = null): void
    {
        $now ??= now();
        $query->whereNull('ended_at')
            ->where('starts_at', '<=', $now)
            ->where(static fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    /**
     * The reasons that did not end: the ones that hold now, and the ones that start later
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function whereOpen(Builder $query): void
    {
        $query->whereNull('ended_at')->where(static fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * The end passed and nobody wrote it yet: AccessGroupMemberships does it within a minute. Every reader of a reason says
     * that it ended
     */
    final public function hasPassed(): bool
    {
        return $this->ended_at === null && $this->ends_at !== null && ! $this->ends_at->isFuture();
    }

    /**
     * When the reason ended, also when nobody wrote it yet
     */
    final public function endedAt(): ?Carbon
    {
        return $this->ended_at ?? ($this->hasPassed() ? $this->ends_at : null);
    }

    /**
     * @return BelongsTo<AccessGroup, covariant $this>
     */
    final public function accessGroup(): BelongsTo
    {
        return $this->belongsTo(AccessGroup::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_id');
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_id');
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }

    /**
     * @return BelongsTo<InviteLink, covariant $this>
     */
    final public function inviteLink(): BelongsTo
    {
        return $this->belongsTo(InviteLink::class);
    }
}
