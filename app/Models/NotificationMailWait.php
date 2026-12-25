<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account with something that waits for a notification email (#1393, ADR 0084), and the moment when the planner looks at
 * it again. App\Support\NotificationMailWaits writes the rows, and the planner deletes the ones where nothing waits any more.
 * Private: no resource.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $user_id
 * @property Carbon $due_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationMailWait newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationMailWait newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationMailWait query()
 *
 * @mixin \Eloquent
 */
class NotificationMailWait extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'due_at',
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
            'due_at' => 'datetime',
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
