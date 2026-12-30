<?php

namespace App\Models;

use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The proof of one yes to a recording (#1939, ADR 0095): who, when, and the version of the notice that they read. A no has no row. It
 * stays as long as the recording, also without its account. A yes of a person who never sent anything goes at the end.
 *
 * App\Support\Rooms\RecorderList writes it, before the recorder gets the list. The column `lists` has the numbers of the lists that
 * held the person by this yes: only the database reads it (RecordingParts).
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $recording_id
 * @property ?int $user_id Null: the account was deleted
 * @property Carbon $agreed_at
 * @property string $notice_version
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Recording $recording
 *
 * @method static Builder<static>|RecordingPerson newModelQuery()
 * @method static Builder<static>|RecordingPerson newQuery()
 * @method static Builder<static>|RecordingPerson query()
 *
 * @mixin \Eloquent
 */
class RecordingPerson extends Model
{
    use GeneratesCuid;

    protected $table = 'recording_people';

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'recording_id',
        'user_id',
        'agreed_at',
        'notice_version',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'recording_id',
        'user_id',
        'lists',
    ];

    /**
     * @return array<string, string>
     */
    final public function casts(): array
    {
        return ['agreed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Recording, covariant $this>
     */
    final public function recording(): BelongsTo
    {
        return $this->belongsTo(Recording::class);
    }
}
