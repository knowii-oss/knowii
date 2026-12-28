<?php

namespace App\Support\Rooms;

use App\Constants;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What the recorder needs for a recording (#1938): its name, its place in the room (MediaServer::signRecorder), and its two limits
 */
final readonly class RecorderStart
{
    /**
     * The longest recording that the recorder accepts
     */
    public const int MAX_SECONDS = 86_400;

    /**
     * The shortest name that the recorder accepts (media/internal/api/api.go)
     */
    private const int NAME_MIN_LENGTH = 10;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $recording,
        #[SensitiveParameter] public string $place,
        public int $minFreeBytes,
        public int $maxSeconds,
    ) {
        self::checkRecording($recording);
        if ($place === '' || $minFreeBytes < 0 || $maxSeconds < 1 || $maxSeconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException('A recording needs a place in the room, and lasts from 1 to '.self::MAX_SECONDS.' seconds.');
        }
    }

    /**
     * The name of a recording is also the name of its folder: a cuid
     *
     * @throws InvalidArgumentException
     */
    public static function checkRecording(string $recording): void
    {
        if (strlen($recording) < self::NAME_MIN_LENGTH || preg_match(Constants::CUID_PATTERN, $recording) !== 1) {
            throw new InvalidArgumentException('The name of a recording is a cuid of '.self::NAME_MIN_LENGTH.' characters or more.');
        }
    }
}
