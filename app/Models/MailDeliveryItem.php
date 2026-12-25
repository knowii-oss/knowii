<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a notification email carried (#1393, ADR 0084): a line of the notifications or a conversation, exactly one (ADR 0014),
 * up to an item. It holds no text, and it goes with the row of the delivery log. Private: no resource.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $mail_delivery_id
 * @property ?int $notification_id
 * @property ?int $conversation_id
 * @property int $through_item_id The highest comment, chat message or post of the line or of the conversation that the email held
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read MailDelivery $mailDelivery
 * @property-read ?Notification $notification
 * @property-read ?Conversation $conversation
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MailDeliveryItem newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MailDeliveryItem newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MailDeliveryItem query()
 *
 * @mixin \Eloquent
 */
class MailDeliveryItem extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'mail_delivery_id',
        'notification_id',
        'conversation_id',
        'through_item_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'mail_delivery_id',
        'notification_id',
        'conversation_id',
        'through_item_id',
    ];

    /**
     * @return BelongsTo<MailDelivery, covariant $this>
     */
    final public function mailDelivery(): BelongsTo
    {
        return $this->belongsTo(MailDelivery::class);
    }

    /**
     * @return BelongsTo<Notification, covariant $this>
     */
    final public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }

    /**
     * @return BelongsTo<Conversation, covariant $this>
     */
    final public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
