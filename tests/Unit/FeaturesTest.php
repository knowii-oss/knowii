<?php

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use App\Support\Features;
use App\Support\Plans\PlansFile;
use Tests\TestCase;

/*
 * The one answer about the features of an instance (#1908, ADR 0087), and the setting behind it
 */

uses(TestCase::class);

test('without a setting, an instance has every feature that this version has', function () {
    $built = array_values(array_filter(KnowiiFeature::cases(), static fn (KnowiiFeature $feature): bool => $feature->isBuilt() && Features::isConfigured($feature)));

    expect(Features::namesOff(''))->toBe([])
        ->and(config('features.off'))->toBe([])
        ->and(Features::names())->toBe(array_column($built, 'value'))
        ->and(Features::names())->toContain('programs');
});

test('a feature that this version does not have is not there, and its name can be in the setting', function () {
    foreach (KnowiiFeature::cases() as $feature) {
        expect(Features::exists($feature))->toBe($feature->isBuilt() && Features::isConfigured($feature))
            ->and(Features::namesOff($feature->value))->toBe([$feature->value]);
    }
});

test('the live rooms are there with the settings of the media server only, and the switch takes them away (#1931)', function () {
    expect(KnowiiFeature::Rooms->isBuilt())->toBeTrue()
        ->and(config('rooms.url'))->toBeNull()
        ->and(Features::exists(KnowiiFeature::Rooms))->toBeFalse()
        ->and(Features::names())->not->toContain('rooms');

    config()->set('rooms.url', 'wss://rooms.example.com');
    expect(Features::exists(KnowiiFeature::Rooms))->toBeTrue()
        ->and(Features::names())->toContain('rooms');

    config()->set('features.off', ['rooms']);
    expect(Features::exists(KnowiiFeature::Rooms))->toBeFalse()
        ->and(Features::isConfigured(KnowiiFeature::Rooms))->toBeTrue();
});

test('the setting switches a feature off, and nothing else', function () {
    config()->set('features.off', ['programs']);

    expect(Features::exists(KnowiiFeature::Programs))->toBeFalse()
        ->and(Features::names())->not->toContain('programs')
        ->and(Features::isSwitchedOff(KnowiiFeature::Payments))->toBeFalse();
});

test('a feature is off with the one that it needs, and not the other way round', function (KnowiiFeature $feature, KnowiiFeature $needed) {
    config()->set('features.off', [$needed->value]);
    expect($feature->needs())->toBe($needed)
        ->and(Features::isSwitchedOff($feature))->toBeTrue()
        ->and(Features::exists($feature))->toBeFalse();

    config()->set('features.off', [$feature->value]);
    expect(Features::isSwitchedOff($feature))->toBeTrue()
        ->and(Features::isSwitchedOff($needed))->toBeFalse();
})->with([
    'cohorts are a part of the programs' => [KnowiiFeature::Cohorts, KnowiiFeature::Programs],
]);

test('recordings need no rooms: a film of another tool plays without them', function () {
    config()->set('features.off', ['rooms']);

    expect(KnowiiFeature::Recordings->needs())->toBeNull()
        ->and(Features::isSwitchedOff(KnowiiFeature::Recordings))->toBeFalse();
});

test('this version records live rooms only, so the recordings are there with the recorder and the rooms (#1939)', function (array $settings, bool $exists) {
    config()->set([
        'rooms' => ['url' => 'wss://rooms.example.com', 'api_url' => 'http://livekit:7880', 'api_key' => 'knowii-key', 'api_secret' => str_repeat('s', 32)],
        'recorder' => ['url' => 'http://recorder:8090', 'secret' => str_repeat('r', 32), 'min_free_gb' => 5],
        'films' => ['url' => 'http://films:8091', 'secret' => str_repeat('f', 32)],
        ...$settings,
    ]);
    expect(Features::exists(KnowiiFeature::Recordings))->toBe($exists);
})->with([
    'all of them' => [[], true],
    'no recorder' => [['recorder.url' => null], false],
    'no film maker' => [['films.url' => null], false],
    'no rooms' => [['rooms.url' => null], false],
    'the rooms are off' => [['features.off' => ['rooms']], false],
    'the recordings are off' => [['features.off' => ['recordings']], false],
]);

test('a community has the features that the instance has', function () {
    $community = new Community;
    foreach (KnowiiFeature::cases() as $feature) {
        expect(Features::allows($community, $feature))->toBe(Features::exists($feature));
    }

    config()->set('features.off', ['programs']);
    expect(Features::allows($community, KnowiiFeature::Programs))->toBeFalse();
});

test('the setting is a list of names with commas', function (string $setting, array $names) {
    expect(Features::namesOff($setting))->toBe($names);
})->with([
    'spaces and an empty entry' => [' programs , payments,, ', ['programs', 'payments']],
    'a name twice' => ['programs,programs', ['programs']],
    'only a comma' => [',', []],
]);

test('an unknown name stops the start, with a text that names it and the known ones', function (string $setting, string $named) {
    expect(static fn () => Features::namesOff($setting))->toThrow(InvalidArgumentException::class, 'FEATURES_OFF holds an unknown feature: '.$named.'. The features are: programs, cohorts, payments,');
})->with([
    'a typing mistake' => ['programs,paymets', '"paymets"'],
    'another letter case' => ['Programs', '"Programs"'],
    'two of them' => ['a,b', '"a", "b"'],
]);

test('the configuration file reads the setting, and refuses a wrong one', function () {
    $file = config_path('features.php');
    try {
        $_SERVER['FEATURES_OFF'] = $_ENV['FEATURES_OFF'] = 'rooms, programs';
        expect(require $file)->toBe(['off' => ['rooms', 'programs']]);
        $_SERVER['FEATURES_OFF'] = $_ENV['FEATURES_OFF'] = 'rooms;programs';
        expect(static fn () => require $file)->toThrow(InvalidArgumentException::class, '"rooms;programs"');
    } finally {
        $_SERVER['FEATURES_OFF'] = $_ENV['FEATURES_OFF'] = '';
    }
});

test('the front-end, the operator guide and the example files know the same names', function () {
    $root = dirname(__DIR__, 2);
    $names = array_column(KnowiiFeature::cases(), 'value');
    preg_match('/INSTANCE_FEATURES = \[(.*?)\]/s', (string) file_get_contents($root.'/libs/common/src/lib/types/instance-feature.schema.ts'), $list);
    preg_match_all("/'([a-z_]+)'/", $list[1] ?? '', $inTheFrontEnd);
    $guide = (string) file_get_contents($root.'/SELF_HOSTING.md');
    $section = explode("\n### ", explode("\n### Features\n", $guide)[1] ?? '')[0];
    preg_match_all('/^\| `([a-z_]+)`/m', $section, $inTheGuide);

    expect($inTheFrontEnd[1])->toBe($names)
        ->and($inTheGuide[1])->toBe($names);
    foreach (['.env.example', '.env.production.example'] as $example) {
        expect((string) file_get_contents($root.'/'.$example))->toMatch('/^FEATURES_OFF=$/m');
    }
});

test('the front-end knows the features and the limits that a plan can have (#1910)', function () {
    $schema = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/types/community-plan.schema.ts');
    foreach (['PLAN_FEATURES' => PlansFile::features(), 'PLAN_LIMITS' => array_column(KnowiiLimit::cases(), 'value')] as $list => $names) {
        preg_match("/{$list} = \\[(.*?)\\]/s", $schema, $found);
        preg_match_all("/'([a-z_]+)'/", $found[1] ?? '', $inTheFrontEnd);
        expect($inTheFrontEnd[1])->toBe(array_values($names), $list);
    }
    expect($schema)->toContain("EVERYTHING_PLAN_KEY = '".PlansFile::EVERYTHING."'");
});
