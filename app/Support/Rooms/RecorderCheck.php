<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiFeature;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderUnavailableException;
use App\Support\ByteSizes;
use App\Support\Features;
use App\Support\Films\MediaDisk;
use Illuminate\Support\Facades\Storage;

/**
 * The part of the check `media` of `app:health` that is about the recorder (#1938): it answers, knows the secret, writes a list that this version reads, shares its
 * volume with the application, and the disk of the server has room for a recording. Each text names what to look at, and never a
 * value.
 */
final readonly class RecorderCheck
{
    /**
     * The recorder makes this file in the volume (media/internal/disk/disk.go)
     */
    public const string MARK = '.mark';

    /**
     * The first recorder with every call of the contract. An older one has the same version of the list and does not know who may be
     * stored
     */
    public const string LEAST_VERSION = '0.2.0';

    public function __construct(private Recorder $recorder) {}

    /**
     * Whether the operator set the recorder, and neither the recordings nor the live rooms that they need are switched off
     */
    public static function applies(): bool
    {
        return RecorderSettings::areSet() && ! Features::isSwitchedOff(KnowiiFeature::Recordings) && ! Features::isSwitchedOff(KnowiiFeature::Rooms);
    }

    /**
     * The first problem, or none: the next one can come from it
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problem = $this->problem();

        return $problem === null ? [] : [$problem];
    }

    private function problem(): ?string
    {
        try {
            $health = $this->recorder->health();
        } catch (RecorderUnavailableException $exception) {
            return $exception->getMessage().' Is RECORDER_URL right, and does the media project run with the profile recordings?';
        } catch (RecorderException $exception) {
            return $exception->getMessage();
        }

        $mark = trim((string) Storage::disk(RecordingList::DISK)->get(self::MARK));

        return match (true) {
            $health->listVersion !== RecordingList::VERSION => "The recorder {$health->version} writes a list of the version {$health->listVersion}, and this application reads the version ".RecordingList::VERSION.'. Use the compose.media.yaml of the commit that you run.',
            version_compare($health->version, self::LEAST_VERSION, '<') => "The recorder {$health->version} is too old: this application needs ".self::LEAST_VERSION.' or newer. Use the compose.media.yaml of the commit that you run.',
            $mark === '' || ! hash_equals($health->diskMark, $mark) => 'The application and the recorder do not share the volume media-work. Both need the one that compose.production.yaml makes.',
            // The number of the films: the operator reads it before a recording has to end (RecorderSettings)
            $health->freeBytes < MediaDisk::MIN_FREE_BYTES => 'The disk of the recordings has '.ByteSizes::inWords($health->freeBytes).' free, and '.ByteSizes::limitInWords(MediaDisk::MIN_FREE_BYTES).' is the least for a new recording and its film. Make room on the server.',
            default => null,
        };
    }
}
