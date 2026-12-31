<?php

use App\Support\Films\FilmSettings;
use Tests\TestCase;

/*
 * The settings of the film maker (#1939). RecorderSettingsTest has the cases of an address and of a secret
 */

uses(TestCase::class);

const FILM_SETTINGS = ['FILMS_URL' => 'http://films:8091/', 'FILMS_SECRET' => 'a1B2a1B2a1B2a1B2a1B2a1B2a1B2a1B2', 'RECORDER_URL' => 'http://recorder:8090'];

test('an instance has the film maker with its recorder, or none of the two', function () {
    expect(FilmSettings::read(['FILMS_URL' => null, 'FILMS_SECRET' => '', 'RECORDER_URL' => ' ']))->toBe(['url' => null, 'secret' => null])
        ->and(FilmSettings::read(FILM_SETTINGS))->toBe(['url' => 'http://films:8091', 'secret' => FILM_SETTINGS['FILMS_SECRET']]);
    foreach (array_keys(FILM_SETTINGS) as $name) {
        expect(static fn () => FilmSettings::read([...FILM_SETTINGS, $name => '']))->toThrow(InvalidArgumentException::class, "{$name} is empty. Set all of them, or none.");
    }
});

test('a wrong value stops the start, with a text that names the setting and never the value', function (string $name, string|bool $value) {
    try {
        FilmSettings::read([...FILM_SETTINGS, $name => $value]);
        $this->fail('The value was accepted');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toStartWith($name.' must ')->toEndWith('See SELF_HOSTING.md, section "Recordings of live rooms".')->not->toContain((string) $value === '1' ? 'true' : $value);
    }
})->with(['a path' => ['FILMS_URL', 'http://films.example.org/films'], 'a short secret' => ['FILMS_SECRET', str_repeat('z', 31)], 'a word' => ['FILMS_SECRET', true]]);

test('the example files have both settings, empty', function (string $example) {
    expect((string) file_get_contents(base_path($example)))->toMatch('/^FILMS_URL=$/m')->toMatch('/^FILMS_SECRET=$/m');
})->with(['.env.example', '.env.production.example']);
