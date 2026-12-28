<?php

namespace App\Support\Films;

use App\Enums\KnowiiFeature;
use App\Support\FeatureParts;
use App\Support\Features;

/**
 * The part of the check `media` of `app:health` that is about the films (#1937): the disk of the films is nearly full, at the number
 * where no new film is made. In production, it also asks for the web server that sends the films, once one is stored.
 */
final readonly class FilmsCheck
{
    public function __construct(private MediaDisk $disk) {}

    /**
     * Whether this instance stores a film or has recordings, which become films. Without a database there is no answer, and the check
     * of the database says why
     */
    public static function applies(): bool
    {
        return Features::exists(KnowiiFeature::Recordings) || rescue(static fn (): bool => FeatureParts::of(KnowiiFeature::Recordings)->holdsPersonalData(), false, false);
    }

    /**
     * @return list<string>
     */
    public function problems(): array
    {
        return array_values(array_filter([$this->disk->problem(), FilmResponse::problem()], is_string(...)));
    }
}
