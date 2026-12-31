<?php

use App\Support\ByteSizes;
use App\Support\Rooms\RecorderSettings;
use Tests\TestCase;

/*
 * The settings of the recorder (#1938, ADR 0094)
 */

uses(TestCase::class);

/**
 * @param  array<string, string|bool|null>  $changes
 * @return array<string, string|bool|null>
 */
function recorderSettings(array $changes = []): array
{
    return [
        'RECORDER_URL' => 'http://recorder:8090',
        'MEDIA_SECRET' => str_repeat('a1B2', 8),
        'MEDIA_MIN_FREE_GB' => null,
        'ROOMS_URL' => 'wss://rooms.example.com',
        ...$changes,
    ];
}

test('an instance without the two settings has no recorder', function (?string $value) {
    expect(RecorderSettings::read(recorderSettings(['RECORDER_URL' => $value, 'MEDIA_SECRET' => $value])))
        ->toBe(['url' => null, 'secret' => null, 'min_free_gb' => 5]);
})->with([null, '', '  ']);

test('the two settings give the recorder, without a slash at the end of the address', function () {
    expect(RecorderSettings::read(recorderSettings(['RECORDER_URL' => ' http://recorder:8090/ ', 'MEDIA_MIN_FREE_GB' => ' 14 '])))
        ->toBe(['url' => 'http://recorder:8090', 'secret' => str_repeat('a1B2', 8), 'min_free_gb' => 14]);
});

test('a setting that is missing stops the start, with a text that names it', function (array $changes, string $text) {
    expect(static fn () => RecorderSettings::read(recorderSettings($changes)))->toThrow(InvalidArgumentException::class, $text);
})->with([
    'no secret' => [['MEDIA_SECRET' => ''], 'and MEDIA_SECRET is empty. Set both, or none.'],
    'no address' => [['RECORDER_URL' => null], 'and RECORDER_URL is empty. Set both, or none.'],
    'no live rooms' => [['ROOMS_URL' => ' '], 'Recordings need the live rooms, and ROOMS_URL is empty.'],
]);

test('a wrong value stops the start, with a text that names the setting and never the value', function (string $name, string|bool $value) {
    // The whole error, with the arguments of each call
    ini_set('zend.exception_ignore_args', '0');
    try {
        RecorderSettings::read(recorderSettings([$name => $value]));
        $this->fail('The value was accepted');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toStartWith($name.' must ')->toEndWith('See SELF_HOSTING.md, section "Recordings of live rooms".');
        if (is_string($value) && strlen($value) > 5) {
            expect($exception->getMessage())->not->toContain($value);
        }
        // The name can be there, and never the list of the settings
        expect(json_encode(array_slice($exception->getTrace(), 0, 1)))->not->toContain('"MEDIA_SECRET":')->not->toContain(is_string($value) && strlen($value) > 5 ? $value : 'a1B2a1B2');
    } finally {
        ini_restore('zend.exception_ignore_args');
    }
})->with([
    'another scheme' => ['RECORDER_URL', 'ws://recorder.example.org'],
    'a path' => ['RECORDER_URL', 'http://recorder.example.org/recordings'],
    'an account' => ['RECORDER_URL', 'http://me:word@recorder.example.org'],
    'a word as the address' => ['RECORDER_URL', true],
    'a short secret' => ['MEDIA_SECRET', str_repeat('z', 31)],
    'a secret with a sign that YAML reads' => ['MEDIA_SECRET', str_repeat('z', 40).'#'],
    'a word as the secret' => ['MEDIA_SECRET', false],
    'nothing free' => ['MEDIA_MIN_FREE_GB', '0'],
    'below nothing' => ['MEDIA_MIN_FREE_GB', '-5'],
    'a part of a GB' => ['MEDIA_MIN_FREE_GB', '2.5'],
    'the number where the health check warns: the recording would end before the warning' => ['MEDIA_MIN_FREE_GB', '15'],
    'three digits' => ['MEDIA_MIN_FREE_GB', '100'],
    'a word as the number' => ['MEDIA_MIN_FREE_GB', true],
]);

test('the rest of the application asks here whether there is a recorder, and how much must stay free', function () {
    config()->set('recorder', RecorderSettings::read(recorderSettings(['RECORDER_URL' => '', 'MEDIA_SECRET' => ''])));
    expect(RecorderSettings::areSet())->toBeFalse()->and(RecorderSettings::minFreeBytes())->toBe(5 * ByteSizes::GB);

    config()->set('recorder', RecorderSettings::read(recorderSettings(['MEDIA_MIN_FREE_GB' => '7'])));
    expect(RecorderSettings::areSet())->toBeTrue()->and(RecorderSettings::minFreeBytes())->toBe(7 * ByteSizes::GB);
});

test('the configuration file reads the settings', function () {
    $names = array_keys(recorderSettings());
    $before = array_map(static fn (string $name): array => [$_SERVER[$name] ?? null, $_ENV[$name] ?? null], array_combine($names, $names));
    try {
        foreach (recorderSettings(['MEDIA_MIN_FREE_GB' => '9']) as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        expect(require config_path('recorder.php'))->toBe(['url' => 'http://recorder:8090', 'secret' => str_repeat('a1B2', 8), 'min_free_gb' => 9]);

        $_SERVER['ROOMS_URL'] = $_ENV['ROOMS_URL'] = '';
        expect(static fn () => require config_path('recorder.php'))->toThrow(InvalidArgumentException::class, 'ROOMS_URL is empty');
    } finally {
        foreach ($before as $name => [$server, $env]) {
            [$_SERVER[$name], $_ENV[$name]] = [$server, $env];
        }
    }
});

test('the example files have the settings, empty', function (string $example) {
    $text = (string) file_get_contents(base_path($example));

    foreach (['RECORDER_URL', 'MEDIA_SECRET', 'MEDIA_MIN_FREE_GB'] as $name) {
        expect($text)->toMatch('/^'.$name.'=$/m');
    }
})->with(['.env.example', '.env.production.example']);
