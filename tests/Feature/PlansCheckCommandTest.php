<?php

use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * `plans:check` (#1910, ADR 0090): an operator reads what is wrong in a file of plans, and what it changes, before the start
 */

/**
 * The answer of the command: its exit code and its text
 *
 * @return array{int, string}
 */
function plansCheck(?string $file): array
{
    return [$code = Artisan::call('plans:check', $file === null ? [] : ['file' => $file]), Artisan::output()];
}

/**
 * The path of a file with the plans of plansConfigured(), after the change
 *
 * @param  Closure(array<string, mixed>): array<string, mixed>  $change
 */
function plansFileWith(Closure $change): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'plans');
    file_put_contents($file, json_encode($change(json_decode((string) file_get_contents(base_path('tests/Fixtures/plans/plans.json')), true))));
    register_shutdown_function(static fn () => @unlink($file));

    return $file;
}

test('a right file is right, before the instance has plans', function () {
    $names = implode(', ', array_column(json_decode((string) file_get_contents(base_path('deploy/plans.example.json')), true)['plans'], 'name'));
    expect(plansCheck(base_path('deploy/plans.example.json')))->toBe([0, "The file is right. Plans: {$names}. Packs: 2. Exemptions: 0.\n"])
        ->and(plansCheck(null))->toBe([0, "This instance has no plans.\n"]);
});

test('a file with mistakes says each of them, and a script reads it in the exit code', function () {
    $file = plansFileWith(static function (array $plans): array {
        $plans['plans'][1]['features'] = ['<info>calls</info>'];
        $plans['plans'][2]['limits']['spaces'] = 3;

        return $plans;
    });

    [$code, $text] = plansCheck($file);
    expect($code)->toBe(1)->and($text)->toContain('The file has 2 mistakes. An instance does not start with it.')
        // As it is in the file: the terminal reads no style in it
        ->toContain('- plans[1].features[0]: "<info>calls</info>" is no feature of a plan')->toContain('- plans[2].limits.spaces: it is lower than in the plan "Acorn"');
    expect(plansCheck('/not/there.json')[0])->toBe(1);
});

test('no plan of the file has more storage than COMMUNITY_STORAGE_GB', function () {
    config()->set('communities.storage_bytes', 5 * 1024 ** 3);

    [$code, $text] = plansCheck(base_path('tests/Fixtures/plans/plans.json'));
    expect($code)->toBe(1)->and($text)->toContain('plans[3].limits.storage_gb: it is more than COMMUNITY_STORAGE_GB, which is 5 GB here');
});

test('it warns for an exemption that ends soon or is over, and for a community that is not there', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    [$soon, $late, $over] = Community::factory()->count(3)->create();
    $file = plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => [
        ['community' => $soon->cuid, 'reason' => 'A test', 'until' => '2027-04-08'],
        ['community' => $late->cuid, 'reason' => 'A test', 'until' => '2027-04-09'],
        ['community' => $over->cuid, 'reason' => 'A test', 'until' => '2027-03-09'],
        ['community' => 'abcdefghij0123456789', 'reason' => 'A test'],
    ]]);

    [$code, $text] = plansCheck($file);
    expect($code)->toBe(0)->and(array_slice(explode("\n", trim($text)), 1))->toBe([
        '- exempt[0]: its last day is in less than 30 days. Does the owner know?',
        '- exempt[2]: its last day is over, so it gives nothing',
        '- exempt[3]: this instance has no community abcdefghij0123456789',
    ]);
});

test('it warns for an exemption of a personal community, which has no plan', function () {
    $personal = Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]);
    $file = plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => [['community' => $personal->cuid, 'reason' => 'A test']]]);

    expect(plansCheck($file)[1])->toContain("- exempt[0]: {$personal->cuid} is a personal community, which has no plan of its own, so it gives nothing");
});

test('a database that does not answer does not stop the check', function () {
    $community = Community::factory()->create();
    $file = plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => [['community' => $community->cuid, 'reason' => 'A test']]]);
    DB::beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
        throw new QueryException((string) $connection->getName(), $query, $bindings, new PDOException('No connection'));
    });

    [$code, $text] = plansCheck($file);
    expect($code)->toBe(0)->and($text)->toContain('The file is right.')->toContain('- The communities were not compared with the file, because the database does not answer');
});

test('a plan that gets smaller is no warning while no community has it', function () {
    plansConfigured();
    $file = plansFileWith(static function (array $plans): array {
        $plans['plans'][2]['features'] = ['programs'];
        unset($plans['plans'][1]);

        return [...$plans, 'plans' => array_values($plans['plans'])];
    });

    expect(plansCheck($file))->toBe([0, "The file is right. Plans: Acorn, Oak, Forest. Packs: 1. Exemptions: 0.\n"]);
});

test('the check of now says that the file of the instance is gone', function () {
    plansConfigured();
    config()->set('plans.file', '/etc/not/there.json');

    [$code, $text] = plansCheck(null);
    expect($code)->toBe(1)->and($text)->toContain('The file of this instance is gone: /etc/not/there.json.');
});
