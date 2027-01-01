<?php

namespace App\Models;

use App\Enums\KnowiiReplayAnswer;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "I am in this replay and did not agree" (#1941, ADR 0104, point 11): what one person asked the people who run an event, and the answer.
 * ReplayRequests has its rules. The people who run the event read it while it is open, and its person always. Nobody else.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $event_id
 * @property int $user_id
 * @property string $replay What it is about (ReplayRequests::about), and with an answer what the answer is about
 * @property ?int $at_ms Where in the film. Null: they did not say it, or it is answered
 * @property ?string $sentence Null: they wrote nothing, or it is answered
 * @property Carbon $due_at The replay goes offline then, without an answer
 * @property int $told How many of the messages about it the people who run the event have
 * @property ?Carbon $answered_at Null: it is open
 * @property ?KnowiiReplayAnswer $answer
 * @property ?string $reason What the person reads. Only for "not in it"
 * @property Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Event $event
 * @property-read User $user
 *
 * @mixin \Eloquent
 */
class ReplayRequest extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid', 'community_id', 'event_id', 'user_id', 'replay', 'at_ms', 'sentence', 'due_at', 'told', 'answered_at', 'answer', 'reason',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['id', 'community_id', 'event_id', 'user_id', 'replay', 'told'];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['at_ms' => 'integer', 'told' => 'integer', 'due_at' => 'datetime', 'answered_at' => 'datetime', 'answer' => KnowiiReplayAnswer::class];
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, covariant $this>
     */
    final public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
