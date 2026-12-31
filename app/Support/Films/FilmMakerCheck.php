<?php

namespace App\Support\Films;

use App\Contracts\Films\FilmMaker;
use App\Exceptions\FilmMakerException;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecordingList;
use Illuminate\Support\Facades\Storage;

/**
 * The part of the check `media` of `app:health` that is about the film maker (#1939): it answers, knows the secret, takes the orders of this
 * version, and shares both volumes with the application. The space on the disk is the word of the recorder and of the films (FilmsCheck).
 * It runs when the one of the recorder runs. Each text names what to look at, and never a value.
 */
final readonly class FilmMakerCheck
{
    /**
     * The first film maker that says which order an answer is about, and whose image has fonts that it can read with each Docker
     */
    public const string LEAST_VERSION = '0.3.2';

    private const string USE_THE_FILE = ' Use the compose.media.yaml of the commit that you run.';

    public function __construct(private FilmMaker $maker) {}

    /**
     * The first problem, or none: the next one can come from it
     *
     * @return list<string>
     */
    public function problems(): array
    {
        try {
            $health = $this->maker->health();
        } catch (FilmMakerException $exception) {
            return [$exception->getMessage().' Is FILMS_URL right, and does the media project run with the profile films?'];
        }

        $problem = match (true) {
            $health->orderVersion !== FilmOrder::VERSION => "The film maker {$health->version} takes orders of the version {$health->orderVersion}, and this application writes the version ".FilmOrder::VERSION.'.'.self::USE_THE_FILE,
            version_compare($health->version, self::LEAST_VERSION, '<') => "The film maker {$health->version} is too old: this application needs ".self::LEAST_VERSION.' or newer.'.self::USE_THE_FILE,
            ! self::isShared(FilmWork::DISK, $health->filmsMark) => 'The application and the film maker do not share the volume media-films. Both need the one that compose.production.yaml makes.',
            ! self::isShared(RecordingList::DISK, $health->recordingsMark) => 'The application and the film maker do not share the volume media-work. Both need the one that compose.production.yaml makes.',
            default => null,
        };

        return $problem === null ? [] : [$problem];
    }

    private static function isShared(string $disk, string $mark): bool
    {
        $own = trim((string) Storage::disk($disk)->get(RecorderCheck::MARK));

        return $own !== '' && hash_equals($mark, $own);
    }
}
