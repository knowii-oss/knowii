<?php

namespace App\Models;

use App\Enums\KnowiiMediaSource;
use App\Traits\GeneratesCuid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One file of a recording (#1939): what one microphone, camera or screen of a person sent, from one moment to another. Each one has a
 * proof of its yes. RecordingParts writes the rows, from the list of the recorder.
 *
 * @property-read int $id
 * @property-read string $cuid
 * @property int $community_id
 * @property int $recording_id
 * @property ?int $user_id Null for a moment, until the file of a deleted account is gone
 * @property string $kind `microphone`, `camera`, `screen` or `screen_sound`, as in the list of the recorder
 * @property int $start_ms In milliseconds since the recording began
 * @property int $end_ms
 * @property string $file
 * @property int $size_bytes
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 *
 * @method static Builder<static>|RecordingTrack newModelQuery()
 * @method static Builder<static>|RecordingTrack newQuery()
 * @method static Builder<static>|RecordingTrack query()
 *
 * @mixin \Eloquent
 */
class RecordingTrack extends Model
{
    use GeneratesCuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'cuid',
        'community_id',
        'recording_id',
        'user_id',
        'kind',
        'start_ms',
        'end_ms',
        'file',
        'size_bytes',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'community_id',
        'recording_id',
        'user_id',
    ];

    /**
     * The word of the recorder for this source (media/internal/track)
     *
     * @return 'microphone'|'camera'|'screen'|'screen_sound'
     */
    public static function kindOf(KnowiiMediaSource $source): string
    {
        return match ($source) {
            KnowiiMediaSource::Microphone => 'microphone',
            KnowiiMediaSource::Camera => 'camera',
            KnowiiMediaSource::Screen => 'screen',
            KnowiiMediaSource::ScreenSound => 'screen_sound',
        };
    }
}
