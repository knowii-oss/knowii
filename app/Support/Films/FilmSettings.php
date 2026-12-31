<?php

namespace App\Support\Films;

use App\Support\Rooms\RecorderSettings;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The settings of the film maker (#1939), read by config/films.php: its address and its secret. A recording becomes a film, so an instance
 * has the film maker and the recorder, or none of the two. A wrong setting stops the start with a text that names it, and never its value.
 */
final class FilmSettings
{
    /**
     * @param  array{FILMS_URL: string|bool|null, FILMS_SECRET: string|bool|null, RECORDER_URL: string|bool|null}  $settings
     * @return array{url: string|null, secret: string|null}
     *
     * @throws InvalidArgumentException
     */
    public static function read(#[SensitiveParameter] array $settings): array
    {
        $values = array_map(static fn (string|bool|null $value): string => is_bool($value) ? 'a word' : trim((string) $value), $settings);
        if (implode('', $values) === '') {
            return ['url' => null, 'secret' => null];
        }
        foreach ($values as $name => $value) {
            if ($value === '') {
                throw new InvalidArgumentException("Recordings need RECORDER_URL, FILMS_URL and FILMS_SECRET, and {$name} is empty. Set all of them, or none.".RecorderSettings::HELP);
            }
        }

        return [
            'url' => RecorderSettings::address('FILMS_URL', $values['FILMS_URL'], 'the film maker', 'http://films:8091'),
            'secret' => RecorderSettings::secret('FILMS_SECRET', $values['FILMS_SECRET']),
        ];
    }

    /**
     * Whether the operator set the film maker
     */
    public static function areSet(): bool
    {
        return config('films.url') !== null;
    }
}
