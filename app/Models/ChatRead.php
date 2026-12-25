<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * The last first-level message that a member read in a chat space (#1185): the unread markers.
 *
 * @property-read int $id
 * @property int $user_id
 * @property int $space_id
 * @property int $last_read_message_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Space $space
 */
class ChatRead extends Model
{
    private const string MOVE = <<<'SQL'
        insert into chat_reads (user_id, space_id, last_read_message_id, created_at, updated_at)
        values (?, ?, ?, ?, ?)
        on conflict (user_id, space_id) do update set last_read_message_id = excluded.last_read_message_id, updated_at = excluded.updated_at
        where chat_reads.last_read_message_id < excluded.last_read_message_id
        SQL;

    /**
     * @var list<string>
     */
    protected $fillable = ['user_id', 'space_id', 'last_read_message_id'];

    /**
     * The member read the space up to this message. The marker never goes back: the comparison is in the statement, because two
     * devices can mark at the same moment, in any order
     */
    public static function moveTo(int $userId, int $spaceId, int $messageId): void
    {
        $now = now();
        DB::statement(self::MOVE, [$userId, $spaceId, $messageId, $now, $now]);
    }

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['last_read_message_id' => 'integer'];
    }

    /**
     * @return BelongsTo<Space, covariant $this>
     */
    final public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }
}
