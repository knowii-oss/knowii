<?php

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use App\Support\ByteSizes;
use App\Support\Features;
use App\Support\Plans\JsonMistake;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;
use App\Support\Plans\PlansFile;
use App\Support\Plans\PlansFileRefused;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/*
 * The file of the plans of an instance (#1910, ADR 0090): what it holds, each problem that stops the start, and the example. The
 * plans of these tests have names of their own, because the code knows no plan.
 */

uses(TestCase::class);

/**
 * A right file with two plans, a pack and an exemption, after the change
 *
 * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $change
 */
function plansJson(?Closure $change = null): string
{
    $data = [
        'plans' => [
            ['key' => 'acorn', 'name' => 'Acorn', 'features' => [], 'private' => false, 'limits' => ['members' => 40, 'team' => 2, 'spaces' => 6, 'storage_gb' => 0.5]],
            ['key' => 'oak', 'name' => 'Oak', 'features' => ['rooms', 'programs', 'rooms'], 'private' => true, 'limits' => ['team' => 6, 'spaces' => 25], 'prices' => ['currency' => 'EUR', 'month' => 1300, 'year' => 13000]],
        ],
        'packs' => [['key' => 'glade', 'name' => '4 GB more', 'limit' => 'storage', 'adds' => 4, 'month' => 200, 'year' => 2000]],
        'exempt' => [['community' => 'abcdefghij0123456789', 'reason' => 'Our own community', 'until' => '2027-06-30']],
    ];

    return json_encode($change === null ? $data : $change($data), JSON_THROW_ON_ERROR);
}

/**
 * @return list<string>
 */
function plansProblems(string $json, ?int $ceiling = null): array
{
    try {
        PlansFile::parse($json, $ceiling);
    } catch (PlansFileRefused $e) {
        return $e->problems;
    }

    return [];
}

test('a file gives its plans, its packs and its exemptions, with the storage in bytes and the features in one order', function () {
    $read = PlansFile::parse(plansJson());

    expect($read)->toBe([
        'plans' => [
            ['key' => 'acorn', 'name' => 'Acorn', 'features' => [], 'private' => false, 'limits' => ['members' => 40, 'team' => 2, 'spaces' => 6, 'storage' => ByteSizes::GB / 2], 'prices' => null],
            ['key' => 'oak', 'name' => 'Oak', 'features' => ['programs', 'rooms'], 'private' => true, 'limits' => ['members' => null, 'team' => 6, 'spaces' => 25, 'storage' => null], 'prices' => ['currency' => 'EUR', 'month' => 1300, 'year' => 13000]],
        ],
        'packs' => [['key' => 'glade', 'name' => '4 GB more', 'limit' => 'storage', 'adds' => 4 * ByteSizes::GB, 'month' => 200, 'year' => 2000]],
        'exempt' => [['community' => 'abcdefghij0123456789', 'reason' => 'Our own community', 'until' => '2027-06-30']],
    ]);
    // The start caches the configuration: it holds nothing that a file of PHP cannot hold
    expect(eval('return '.var_export($read, true).';'))->toBe($read);
});

test('a mark at the start of the file, no limits and no list of exemptions are right', function () {
    $json = "\u{FEFF}".'{"plans": [{"key": "acorn", "name": "Acorn", "features": [], "private": true, "limits": {}}]}';

    expect(PlansFile::parse($json))->toBe([
        'plans' => [['key' => 'acorn', 'name' => 'Acorn', 'features' => [], 'private' => true, 'limits' => ['members' => null, 'team' => null, 'spaces' => null, 'storage' => null], 'prices' => null]],
        'packs' => [], 'exempt' => [],
    ]);
});

test('a mistake in the file is refused, with its place', function (Closure $change, string $problem) {
    expect(plansProblems(plansJson($change)))->toBe([$problem]);
})->with([
    'no plans' => [static fn (array $file): array => [...$file, 'plans' => []], 'plans: name one plan at least. Without a file, the instance has no plans'],
    'an unknown key of the file' => [static fn (array $file): array => [...$file, 'plan' => 1], 'The file: "plan" is no key here. The keys are: plans, packs, exempt'],
    'plans is no list' => [static fn (array $file): array => [...$file, 'plans' => 'acorn'], 'plans: write a list'],
    'a plan is no object' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => 'oak']]), 'plans[1]: write an object, { "key": ... }'],
    'a typing mistake in a key' => [static function (array $file): array {
        $file['plans'][0]['featurs'] = [];

        return $file;
    }, 'plans[0]: "featurs" is no key here. The keys are: key, name, private, limits, features, prices'],
    'a key is missing' => [static function (array $file): array {
        unset($file['plans'][1]['name']);

        return $file;
    }, 'plans[1]: "name" is missing'],
    'the key of an exemption' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['key' => 'all']]]), 'plans[1].key: "all" is the word for an exemption. Take another key'],
    'the same key again' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['key' => 'acorn']]]), 'plans[1].key: "acorn" is in the list already'],
    'a key with a space' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['key' => 'Big Oak']]]), 'plans[1].key: write small letters, digits, "-" and "_", at most 64'],
    'a key that is too long' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['key' => str_repeat('a', 65)]]]), 'plans[1].key: write small letters, digits, "-" and "_", at most 64'],
    'a name of two lines' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['name' => "Oak\nTree"]]]), 'plans[1].name: write one line of text, at most 60 characters'],
    'a name that is too long' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['name' => str_repeat('a', 61)]]]), 'plans[1].name: write one line of text, at most 60 characters'],
    'an unknown feature' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['features' => [2 => 'calls']]]]), 'plans[1].features[2]: "calls" is no feature of a plan. The features are: programs, cohorts, payments, rooms, recordings, custom_domain, branding'],
    'the plans are no feature of a plan' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['features' => [2 => 'plans']]]]), 'plans[1].features[2]: "plans" is no feature of a plan. The features are: programs, cohorts, payments, rooms, recordings, custom_domain, branding'],
    'a feature without the one that it needs' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['features' => [0 => 'cohorts', 1 => 'rooms', 2 => 'rooms']]]]), 'plans[1].features: cohorts needs programs'],
    'private is no yes or no' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['private' => 'no']]]), 'plans[0].private: write true or false'],
    'an unknown limit' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['storage' => 2]]]]), 'plans[0].limits: "storage" is no key here. The keys are: members, team, spaces, storage_gb'],
    'a limit in words' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['members' => '40']]]]), 'plans[0].limits.members: write a number from 1 to 1000000000 or leave the line out for no limit'],
    'no place for the owner' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['members' => 0]]]]), 'plans[0].limits.members: write a number from 1 to 1000000000 or leave the line out for no limit'],
    'half a person' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['team' => 1.5]]]]), 'plans[0].limits.team: write a number from 0 to 1000000 or leave the line out for no limit'],
    'less than nothing' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['storage_gb' => -1]]]]), 'plans[0].limits.storage_gb: write a number above 0, at most 1000000, also with a decimal point, or leave the line out for no limit'],
    'no storage at all' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['storage_gb' => 0]]]]), 'plans[0].limits.storage_gb: write a number above 0, at most 1000000, also with a decimal point, or leave the line out for no limit'],
    'less than one byte' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['storage_gb' => 0.0000000001]]]]), 'plans[0].limits.storage_gb: write a number above 0, at most 1000000, also with a decimal point, or leave the line out for no limit'],
    'more spaces than the platform holds' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['limits' => ['spaces' => 100_000]]]]), 'plans[1].limits.spaces: write a number from 0 to '.Constants::MAX_SPACES_PER_COMMUNITY.' or leave the line out for no limit'],
    'a price of the first plan' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['prices' => ['currency' => 'EUR', 'month' => 1, 'year' => 1]]]]), 'plans[0].prices: the first plan has no price. Every community that has nothing else is on it'],
    'a price with a comma' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['prices' => ['month' => 13.5]]]]), 'plans[1].prices.month: write the price in cents, without tax: 5900 for 59.00'],
    'a price of nothing' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['prices' => ['month' => 0]]]]), 'plans[1].prices.month: write the price in cents, without tax: 5900 for 59.00'],
    'a currency in words' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['prices' => ['currency' => 'euro']]]]), 'plans[1].prices.currency: write its three capital letters, for example "EUR"'],
    'a later plan has a lower number' => [static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['limits' => ['spaces' => 5]]]]), 'plans[1].limits.spaces: it is lower than in the plan "Acorn". The plans go from small to large, and each one has at least what the one before it has'],
    'a pack of members' => [static fn (array $file): array => array_replace_recursive($file, ['packs' => [0 => ['limit' => 'members']]]), 'packs[0].limit: a pack gives more "spaces" or more "storage"'],
    'a pack of nothing' => [static fn (array $file): array => array_replace_recursive($file, ['packs' => [0 => ['adds' => 0]]]), 'packs[0].adds: write a whole number of 1 or more: spaces, or gigabytes'],
    'an exemption by the short name' => [static fn (array $file): array => array_replace_recursive($file, ['exempt' => [0 => ['community' => 'our-club']]]), 'exempt[0].community: write the cuid of the community. `php artisan plans:show <slug>` prints it'],
    'an exemption without a reason' => [static fn (array $file): array => array_replace_recursive($file, ['exempt' => [0 => ['reason' => ' ']]]), 'exempt[0].reason: write one line of text, at most 500 characters'],
    'a day that is not there' => [static fn (array $file): array => array_replace_recursive($file, ['exempt' => [0 => ['until' => '2027-02-30']]]), 'exempt[0].until: write the last day as 2027-06-30, or null for no last day'],
    'a community two times' => [static fn (array $file): array => [...$file, 'exempt' => [$file['exempt'][0], $file['exempt'][0]]], 'exempt[1].community: this community is in the list already'],
]);

test('a later plan never has less than the one before it: a feature, the private communities or a limit', function () {
    $file = json_decode(plansJson(), true);
    $file['plans'][] = ['key' => 'elm', 'name' => 'Elm', 'features' => ['programs'], 'private' => false, 'limits' => ['team' => 6, 'spaces' => 25, 'members' => 900]];
    $order = '. The plans go from small to large, and each one has at least what the one before it has';

    expect(plansProblems((string) json_encode($file)))->toBe([
        "plans[2].features: rooms of the plan \"Oak\" is not here{$order}",
        "plans[2].private: it is true in the plan \"Oak\"{$order}",
        // No limit is the largest number
        "plans[2].limits.members: it is lower than in the plan \"Oak\"{$order}",
    ]);
});

test('every mistake comes in one text, so an operator repairs the file one time', function () {
    $json = plansJson(static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['name' => '', 'limits' => ['team' => 'two']], 1 => ['prices' => ['currency' => 'EURO']]], 'exempt' => [0 => ['until' => 'soon']]]));
    $refused = null;
    try {
        PlansFile::parse($json, null, '/etc/plans.json');
    } catch (PlansFileRefused $e) {
        $refused = $e;
    }

    expect($refused?->problems)->toHaveCount(4)
        ->and($refused?->getMessage())->toContain('/etc/plans.json')->toContain('plans[0].name')->toContain('plans[0].limits.team')
        ->toContain('plans[1].prices.currency')->toContain('exempt[0].until')->toContain('SELF_HOSTING.md');
});

test('two currencies are refused', function () {
    $file = json_decode(plansJson(), true);
    $file['plans'][] = [...$file['plans'][1], 'key' => 'elm', 'prices' => ['currency' => 'CHF', 'month' => 1, 'year' => 1]];

    expect(plansProblems((string) json_encode($file)))->toBe(['plans: all the prices are in one currency']);
});

test('no plan has more storage than the setting that holds for every community (#1909)', function () {
    $file = plansJson(static fn (array $file): array => array_replace_recursive($file, ['plans' => [1 => ['limits' => ['storage_gb' => 20]]]]));

    expect(plansProblems($file, 20 * ByteSizes::GB))->toBe([])
        ->and(plansProblems($file, 10 * ByteSizes::GB))->toBe(['plans[1].limits.storage_gb: it is more than COMMUNITY_STORAGE_GB, which is 10 GB here. That setting holds for every community of the instance']);
});

test('a text that is no JSON is refused with its line and its column', function (string $json, string $place) {
    expect(plansProblems($json))->toHaveCount(1)->and(plansProblems($json)[0])->toEndWith(', '.$place)
        ->and(JsonMistake::place($json))->toBe($place);
})->with([
    'nothing' => ['', 'line 1, column 1'],
    'a comma too much' => ["{\n  \"plans\": [\n    1,\n  ]\n}", 'line 4, column 3'],
    'a comma is missing' => ["{\n  \"plans\": []\n  \"packs\": []\n}", 'line 3, column 3'],
    'single quotes' => ["{ 'plans': [] }", 'line 1, column 3'],
    'a comment' => ["{\n  // our plans\n  \"plans\": []\n}", 'line 2, column 3'],
    'an end is missing' => ['{"plans": [', 'line 1, column 12'],
    'a text after the end' => ['{"plans": []} }', 'line 1, column 15'],
    'a line break in a text' => ["{\"plans\": \"a\nb\"}", 'line 1, column 11'],
    'letters with accents before it' => ['{"é": "ü" x', 'line 1, column 11'],
    'no word of JSON' => ['{"plans": True}', 'line 1, column 11'],
]);

test('no file means no plans, but a file that the operator named must be there', function () {
    $folder = sys_get_temp_dir().'/plans-'.bin2hex(random_bytes(6));
    mkdir($folder);
    try {
        $default = $folder.'/plans.json';
        expect(PlansFile::settings('', $default, null))->toBe(['file' => $default, ...PlansFile::NONE])
            ->and(PlansFile::settings('  ', $default, null)['plans'])->toBe([])
            ->and(static fn () => PlansFile::settings($default, '/not/used', null))->toThrow(PlansFileRefused::class, $default);

        file_put_contents($default, plansJson());
        expect(PlansFile::settings('', $default, null)['plans'])->toHaveCount(2)
            ->and(PlansFile::settings($default, '/not/used', null)['file'])->toBe($default)
            // A path without a root starts at the root of the application
            ->and(PlansFile::settings('tests/Fixtures/plans/plans.json', $default, null))->toMatchArray(['file' => base_path('tests/Fixtures/plans/plans.json')]);

        file_put_contents($default, '{');
        expect(static fn () => PlansFile::settings('', $default, null))->toThrow(PlansFileRefused::class, 'line 1, column 2');
    } finally {
        @unlink($default);
        rmdir($folder);
    }
});

test('the configuration of the platform has no plans by default', function () {
    $folder = sys_get_temp_dir().'/plans-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $before = storage_path();
    try {
        app()->useStoragePath($folder);
        expect(require config_path('plans.php'))->toBe(['file' => $folder.'/app/instance/plans.json', ...PlansFile::NONE]);
    } finally {
        app()->useStoragePath($before);
        rmdir($folder);
    }
});

test('an instance has plans only when its file has them and the switch is not off', function () {
    expect(Plans::exist())->toBeFalse()->and(Features::exists(KnowiiFeature::Plans))->toBeFalse()->and(Plans::file())->toBeNull();

    plansConfigured();
    expect(Plans::exist())->toBeTrue()->and(Features::exists(KnowiiFeature::Plans))->toBeTrue()
        // Everybody reads this list, a visitor too
        ->and(Features::names())->not->toContain('plans');

    config()->set('features.off', ['plans']);
    expect(Features::exists(KnowiiFeature::Plans))->toBeFalse();
});

test('the plans go from small to large, and an exemption is larger than each of them', function () {
    plansConfigured();
    $keys = array_map(static fn (Plan $plan): string => $plan->key, Plans::all());
    expect($keys)->toBe(['acorn', 'birch', 'oak', 'forest'])->and(Plans::first()->key)->toBe('acorn')
        ->and(Plans::find('elm'))->toBeNull()->and(Plans::find(null))->toBeNull()
        ->and(Plans::smallestWith(KnowiiFeature::Programs)?->key)->toBe('birch')->and(Plans::smallestWith(KnowiiFeature::Rooms)?->key)->toBe('oak')
        ->and(Plans::smallestWith(KnowiiFeature::CommunityList))->toBeNull();

    [$acorn, $birch, $oak, $forest] = Plans::all();
    $all = Plans::find(PlansFile::EVERYTHING);
    expect($all?->isEverything())->toBeTrue()->and($forest->isEverything())->toBeFalse()
        ->and($birch->orLarger($oak))->toBe($oak)->and($oak->orLarger($birch))->toBe($oak)->and($oak->orLarger(null))->toBe($oak)->and($all->orLarger($forest))->toBe($all)
        ->and($birch->hasAllOf($acorn))->toBeTrue()->and($birch->hasAllOf($oak))->toBeFalse()->and($forest->hasAllOf($oak))->toBeTrue()
        ->and($all->hasAllOf($forest))->toBeTrue()->and($forest->hasAllOf($all))->toBeTrue();
    foreach (KnowiiFeature::cases() as $feature) {
        expect($all->has($feature))->toBe(! in_array($feature, [KnowiiFeature::Plans, KnowiiFeature::CommunityList], true), $feature->value)
            ->and($acorn->has($feature))->toBeFalse($feature->value);
    }
    foreach (KnowiiLimit::cases() as $limit) {
        expect($all->limit($limit))->toBeNull()->and($acorn->limit($limit))->toBeInt();
    }
});

test('an exemption of the file holds until the end of its last day, in UTC', function () {
    $community = new Community;
    $community->cuid = 'abcdefghij0123456789';
    $other = new Community;
    $other->cuid = 'zzcdefghij0123456789';
    plansConfigured([['community' => $community->cuid, 'reason' => 'Our own community', 'until' => '2027-06-30']]);

    $this->travelTo(CarbonImmutable::parse('2027-06-30T23:59:59Z'));
    expect(Plans::exemptionOf($community)['reason'] ?? null)->toBe('Our own community')->and(Plans::exemptionOf($other))->toBeNull();
    $this->travelTo(CarbonImmutable::parse('2027-07-01T00:00:00Z'));
    expect(Plans::exemptionOf($community))->toBeNull();
});

test('the example file is right, and holds the decided numbers', function () {
    $read = PlansFile::read(base_path('deploy/plans.example.json'), null);
    [$first, $second, $third] = $read['plans'];
    $paid = ['programs', 'cohorts', 'payments', 'rooms', 'recordings', 'custom_domain', 'branding'];

    expect($read['plans'])->toHaveCount(3)->and($read['exempt'])->toBe([])
        ->and([$first['prices'], $first['features'], $first['private'], $first['limits']['storage']])->toBe([null, [], false, 2 * ByteSizes::GB])
        ->and($second['prices'])->toBe(['currency' => 'EUR', 'month' => 5900, 'year' => 59000])->and($second['limits']['storage'])->toBe(200 * ByteSizes::GB)
        ->and($third['prices'])->toBe(['currency' => 'EUR', 'month' => 14900, 'year' => 149000])
        ->and($second['features'])->toBe($paid)->and($third['features'])->toBe($paid);
});

test('the code names no plan of the example: a plan is only configuration', function () {
    $names = [];
    foreach (PlansFile::read(base_path('deploy/plans.example.json'), null)['plans'] as $plan) {
        $names = [...$names, $plan['key'], $plan['name']];
    }
    $named = [];
    $read = 0;
    foreach (['app', 'config', 'database', 'lang', 'routes', 'resources', 'apps/knowii/src', 'libs/common/src', 'tests'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            // The names of the emojis are of the Unicode list
            if (preg_match('/\.(php|tsx?|json|md)$/', $file->getFilename()) !== 1 || $file->getFilename() === 'emoji-data.json') {
                continue;
            }
            $read++;
            $path = substr($file->getPathname(), strlen(base_path()) + 1);
            preg_match_all('/([\'"`>])('.implode('|', $names).')(?:[\'"`<])/', (string) file_get_contents($file->getPathname()), $found);
            // The key of the first one is also the word for a free preview. It is honest there, and never in a file of the plans
            $found = array_filter($found[2], static fn (string $name): bool => $name !== $names[0] || preg_match('/plan/i', $path) === 1);
            if ($found !== []) {
                $named[$path] = array_values(array_unique($found));
            }
        }
    }

    expect($read)->toBeGreaterThan(500)->and($named)->toBe([]);
});

test('a text that is no UTF-8, or too deep, is refused with what helps', function () {
    $json = "{\n  \"plans\": [{ \"name\": \"Acad\xE9mie\" }]\n}";
    expect(plansProblems($json)[0])->toContain('UTF-8')->toEndWith('line 2, column 28')
        ->and(plansProblems(plansJson(static fn (array $file): array => array_replace_recursive($file, ['plans' => [0 => ['limits' => ['members' => [500]]]]])))[0])->toEndWith('there is a list or an object in the place of a number or a text');
});

test('the start reads the file that PLANS_FILE names, and COMMUNITY_STORAGE_GB is above every plan', function () {
    $read = static function (array $values): array {
        $before = array_map(static fn (string $name): array => [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)], array_combine(array_keys($values), array_keys($values)));
        try {
            foreach ($values as $name => $value) {
                $_SERVER[$name] = $_ENV[$name] = $value;
                putenv("{$name}={$value}");
            }

            return require config_path('plans.php');
        } finally {
            foreach ($before as $name => [$server, $env, $put]) {
                unset($_SERVER[$name], $_ENV[$name]);
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
                if ($env !== null) {
                    $_ENV[$name] = $env;
                }
                putenv($put === false ? $name : "{$name}={$put}");
            }
        }
    };

    $file = $read(['PLANS_FILE' => 'tests/Fixtures/plans/plans.json', 'COMMUNITY_STORAGE_GB' => '8']);
    expect(array_column($file['plans'], 'key'))->toBe(['acorn', 'birch', 'oak', 'forest'])->and($file['file'])->toBe(base_path('tests/Fixtures/plans/plans.json'))
        ->and(static fn () => $read(['PLANS_FILE' => 'tests/Fixtures/plans/plans.json', 'COMMUNITY_STORAGE_GB' => '7']))->toThrow(PlansFileRefused::class, 'plans[3].limits.storage_gb: it is more than COMMUNITY_STORAGE_GB, which is 7 GB here')
        ->and(static fn () => $read(['PLANS_FILE' => 'not/there.json', 'COMMUNITY_STORAGE_GB' => '']))->toThrow(PlansFileRefused::class);
});
