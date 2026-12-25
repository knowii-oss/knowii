<?php

namespace App\Models;

use App\Enums\KnowiiNotificationEmailRhythm;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Database\Factories\NotificationEmailSettingFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When a member gets notification email (#1393, ADR 0084): one row per account, no row means the defaults. The quiet hours
 * are wall times ("22:00") in the time zone of the account; the same value twice means no quiet hours. Private: only the
 * member reads it.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $user_id
 * @property KnowiiNotificationEmailRhythm $rhythm
 * @property string $quiet_from
 * @property string $quiet_until
 * @property ?Carbon $paused_until
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailSetting newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailSetting newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationEmailSetting query()
 *
 * @mixin \Eloquent
 */
class NotificationEmailSetting extends Model
{
    use GeneratesCuid;

    /** @use HasFactory<NotificationEmailSettingFactory> */
    use HasFactory;

    public const string DEFAULT_QUIET_FROM = '22:00';

    public const string DEFAULT_QUIET_UNTIL = '08:00';

    /**
     * The values of an account without a row, the same as the defaults of the columns
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'rhythm' => KnowiiNotificationEmailRhythm::Soon->value,
        'quiet_from' => self::DEFAULT_QUIET_FROM,
        'quiet_until' => self::DEFAULT_QUIET_UNTIL,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'rhythm',
        'quiet_from',
        'quiet_until',
        'paused_until',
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
            'rhythm' => KnowiiNotificationEmailRhythm::class,
            'paused_until' => 'datetime',
        ];
    }

    /**
     * The settings of an account: its row, or the defaults when it has none (not stored)
     */
    final public static function of(int $userId): self
    {
        return self::query()->where('user_id', $userId)->first() ?? new self(['user_id' => $userId]);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return Attribute<string, string>
     */
    final protected function quietFrom(): Attribute
    {
        return self::wallTime();
    }

    /**
     * @return Attribute<string, string>
     */
    final protected function quietUntil(): Attribute
    {
        return self::wallTime();
    }

    /**
     * The database gives "22:00:00": the hours and the minutes only
     *
     * @return Attribute<string, string>
     */
    private static function wallTime(): Attribute
    {
        return Attribute::make(get: static fn ($value): string => is_string($value) ? substr($value, 0, 5) : '');
    }
}
