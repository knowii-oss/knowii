<?php

namespace App\Models;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a member chose for a notification email group (#1478, ADR 0054). No row means the default of the group. `off`
 * (STATE_OFF) comes from the settings, or from the stop link of a mail: `stopped_by_link_at` then holds the moment, and
 * `state_before` the state that the undo gives back, null for the default (#1393, ADR 0084). Private: the email status and
 * the email settings of the API show it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $user_id
 * @property KnowiiNotificationEmailGroup $group
 * @property string $state
 * @property ?Carbon $stopped_by_link_at
 * @property ?string $state_before
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailChoice newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailChoice newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailChoice query()
 *
 * @mixin \Eloquent
 */
class NotificationEmailChoice extends Model
{
    use GeneratesCuid;

    // The group sends no email
    public const string STATE_OFF = 'off';

    // No row: the default of the group (the API shows this state)
    public const string STATE_DEFAULT = 'default';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'group',
        'state',
        'stopped_by_link_at',
        'state_before',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'user_id',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return [
            'group' => KnowiiNotificationEmailGroup::class,
            'stopped_by_link_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
