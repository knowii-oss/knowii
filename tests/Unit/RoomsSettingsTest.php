<?php

use App\Enums\KnowiiFeature;
use App\Support\Features;
use App\Support\Rooms\RoomsSettings;
use Tests\TestCase;

/*
 * The four settings of the media server (#1930, ADR 0092)
 */

uses(TestCase::class);

/**
 * @param  array<string, string|bool|null>  $changes
 * @return array<string, string|bool|null>
 */
function roomsSettings(array $changes = []): array
{
    return [
        'ROOMS_URL' => 'wss://rooms.example.com',
        'ROOMS_API_URL' => 'http://livekit:7880',
        'ROOMS_API_KEY' => 'knowii',
        'ROOMS_API_SECRET' => str_repeat('a1B2', 16),
        ...$changes,
    ];
}

test('an instance without the settings has no media server', function (?string $value) {
    expect(RoomsSettings::read(array_fill_keys(array_keys(roomsSettings()), $value)))
        ->toBe(['url' => null, 'api_url' => null, 'api_key' => null, 'api_secret' => null]);
})->with([null, '', '  ']);

test('the four settings give the media server, without a slash at the end of an address', function () {
    expect(RoomsSettings::read(roomsSettings(['ROOMS_URL' => ' wss://rooms.example.com/ '])))->toBe([
        'url' => 'wss://rooms.example.com',
        'api_url' => 'http://livekit:7880',
        'api_key' => 'knowii',
        'api_secret' => str_repeat('a1B2', 16),
    ]);
});

test('a part of the settings stops the start, with a text that names the empty ones', function (array $changes, string $text) {
    expect(static fn () => RoomsSettings::read(roomsSettings($changes)))->toThrow(InvalidArgumentException::class, $text);
})->with([
    'one is empty' => [['ROOMS_API_SECRET' => ''], 'and ROOMS_API_SECRET is empty. Set the four of them, or none.'],
    'two are empty' => [['ROOMS_URL' => null, 'ROOMS_API_KEY' => ' '], 'and ROOMS_URL and ROOMS_API_KEY are empty.'],
    'only one is set' => [['ROOMS_API_URL' => '', 'ROOMS_API_KEY' => '', 'ROOMS_API_SECRET' => ''], 'and ROOMS_API_URL and ROOMS_API_KEY and ROOMS_API_SECRET are empty.'],
]);

test('the limits of a session have a default, and a wrong one stops the start (#1931)', function () {
    $limits = static fn (string|bool|null $people, string|bool|null $minutes, string|bool|null $sessions = null, string|bool|null $booked = null, string|bool|null $cameras = null): array => RoomsSettings::limits(['ROOMS_MAX_PEOPLE' => $people, 'ROOMS_MAX_CAMERAS' => $cameras, 'ROOMS_MAX_MINUTES' => $minutes, 'ROOMS_MAX_SESSIONS' => $sessions, 'ROOMS_MAX_BOOKED' => $booked]);

    expect($limits(null, ''))->toBe(['max_people' => 12, 'max_cameras' => 12, 'max_minutes' => 240, 'max_sessions' => 1, 'max_booked' => 30])
        ->and($limits(' 30 ', '90', '2', '1000', '16'))->toBe(['max_people' => 30, 'max_cameras' => 16, 'max_minutes' => 90, 'max_sessions' => 2, 'max_booked' => 1000])
        ->and($limits('100', '30', '20', '1', '1'))->toBe(['max_people' => 100, 'max_cameras' => 1, 'max_minutes' => 30, 'max_sessions' => 20, 'max_booked' => 1]);
    foreach (['people', 'cameras', 'minutes', 'sessions', 'booked'] as $name) {
        expect(config('rooms.max_'.$name))->toBeInt();
    }
    foreach (['0', '1', '101', '12.5', '-3', '1e1', 'twelve', true] as $wrong) {
        expect(static fn () => $limits($wrong, null))->toThrow(InvalidArgumentException::class, 'ROOMS_MAX_PEOPLE must be a whole number from 2 to 100, or empty: 12.');
    }
    foreach (['0', '101', 'all', true] as $wrong) {
        expect(static fn () => $limits(null, null, cameras: $wrong))->toThrow(InvalidArgumentException::class, 'ROOMS_MAX_CAMERAS must be a whole number from 1 to 100, or empty: 12.');
    }
    // A smaller room needs no other number of cameras
    expect($limits('4', null)['max_cameras'])->toBe(12);
    foreach (['29', '1441', '999999999999999999999'] as $wrong) {
        expect(static fn () => $limits(null, $wrong))->toThrow(InvalidArgumentException::class, 'ROOMS_MAX_MINUTES must be a whole number from 30 to 1440, or empty: 240.');
    }
    foreach (['0', '21', 'two'] as $wrong) {
        expect(static fn () => $limits(null, null, $wrong))->toThrow(InvalidArgumentException::class, 'ROOMS_MAX_SESSIONS must be a whole number from 1 to 20, or empty: 1.');
    }
    foreach (['0', '1001', false] as $wrong) {
        expect(static fn () => $limits(null, null, null, $wrong))->toThrow(InvalidArgumentException::class, 'ROOMS_MAX_BOOKED must be a whole number from 1 to 1000, or empty: 30.');
    }
});

test('a wrong value stops the start, with a text that names the setting and never the value', function (string $name, string|bool $value) {
    // The whole error, with the arguments of each call
    ini_set('zend.exception_ignore_args', '0');
    try {
        RoomsSettings::read(roomsSettings([$name => $value]));
        $this->fail('The value was accepted');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toStartWith($name.' must ')->toEndWith('See SELF_HOSTING.md, section "Live rooms".');
        if (is_string($value)) {
            expect($exception->getMessage())->not->toContain($value);
        }
        expect(json_encode(array_slice($exception->getTrace(), 0, 1)))->not->toContain('ROOMS_API_SECRET');
    } finally {
        ini_restore('zend.exception_ignore_args');
    }
})->with([
    'a page address' => ['ROOMS_URL', 'https://rooms.example.org'],
    'not encrypted' => ['ROOMS_URL', 'ws://rooms.example.org'],
    'a path' => ['ROOMS_URL', 'wss://rooms.example.org/rtc'],
    'an account' => ['ROOMS_URL', 'wss://me:word@rooms.example.org'],
    'no scheme' => ['ROOMS_URL', 'rooms.example.org'],
    'a word' => ['ROOMS_URL', true],
    'the public scheme' => ['ROOMS_API_URL', 'wss://livekit.example.org'],
    'a path for the calls' => ['ROOMS_API_URL', 'http://livekit:7880/twirp'],
    'a key with a colon' => ['ROOMS_API_KEY', 'one:two'],
    'a short key' => ['ROOMS_API_KEY', 'zq'],
    'a short secret' => ['ROOMS_API_SECRET', str_repeat('z', 31)],
    'a secret with a sign that YAML reads' => ['ROOMS_API_SECRET', str_repeat('z', 40).'#'],
    'a word as the secret' => ['ROOMS_API_SECRET', false],
]);

test('an address on the machine of a developer needs no certificate', function (string $url) {
    expect(RoomsSettings::read(roomsSettings(['ROOMS_URL' => $url]))['url'])->toBe($url);
})->with(['ws://localhost:3402', 'ws://127.0.0.1:3402']);

test('the configuration file reads the four settings', function () {
    $before = array_map(static fn (string $name): array => [$_SERVER[$name] ?? null, $_ENV[$name] ?? null], array_combine(array_keys(roomsSettings()), array_keys(roomsSettings())));
    try {
        foreach (roomsSettings() as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        expect(require config_path('rooms.php'))->toBe([...RoomsSettings::read(roomsSettings()), 'max_people' => 12, 'max_cameras' => 12, 'max_minutes' => 240, 'max_sessions' => 1, 'max_booked' => 30]);

        $_SERVER['ROOMS_API_KEY'] = $_ENV['ROOMS_API_KEY'] = '';
        expect(static fn () => require config_path('rooms.php'))->toThrow(InvalidArgumentException::class, 'ROOMS_API_KEY is empty');
    } finally {
        foreach ($before as $name => [$server, $env]) {
            [$_SERVER[$name], $_ENV[$name]] = [$server, $env];
        }
    }
});

test('the live rooms need the media server, the recordings need the recorder and the film maker too, the plans need their file, and no other feature needs a setting', function () {
    foreach (KnowiiFeature::cases() as $feature) {
        expect(Features::isConfigured($feature))->toBe(! in_array($feature, [KnowiiFeature::Rooms, KnowiiFeature::Recordings, KnowiiFeature::Plans], true));
    }

    config()->set('rooms', RoomsSettings::read(roomsSettings()));
    expect(Features::isConfigured(KnowiiFeature::Rooms))->toBeTrue()
        ->and(RoomsSettings::publicHttpUrl())->toBe('https://rooms.example.com')
        // The first pages of the live rooms come in a later version: until then the settings add no feature
        ->and(Features::exists(KnowiiFeature::Rooms))->toBe(KnowiiFeature::Rooms->isBuilt())
        ->and(Features::isConfigured(KnowiiFeature::Recordings))->toBeFalse();
    config()->set('recorder', ['url' => 'http://recorder:8090', 'secret' => str_repeat('c3D4', 16), 'min_free_gb' => 5]);
    expect(Features::isConfigured(KnowiiFeature::Recordings))->toBeFalse();
    config()->set('films', ['url' => 'http://films:8091', 'secret' => str_repeat('e5F6', 16)]);
    expect(Features::isConfigured(KnowiiFeature::Recordings))->toBeTrue();
});

test('the example files have the four settings, empty', function (string $example) {
    $text = (string) file_get_contents(base_path($example));

    foreach (array_keys(roomsSettings()) as $name) {
        expect($text)->toMatch('/^'.$name.'=$/m');
    }
})->with(['.env.example', '.env.production.example']);
