<?php

namespace App\Exceptions;

use App\Support\Rooms\RecordingNotice;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The person has to read the notice about the recording first (#1939): they gave no answer, or a yes to other words.
 * `metadata.notice_version` is the one of today, and the room has the words. It goes to no log, as RoomRefusedException
 */
final class RecordingNoticeException extends ConflictException implements ShouldntReport
{
    public const string MESSAGE = 'This session is recorded. Say first whether you want to be in the recording.';

    public static function make(): self
    {
        return new self(self::MESSAGE, metadata: ['notice_version' => RecordingNotice::version()]);
    }
}
