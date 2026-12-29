<?php

use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\Event;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\CommunityUse;
use App\Support\Plans\Plans;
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
function plansCheck(?string $file, array $options = []): array
{
    return [$code = Artisan::call('plans:check', [...$file === null ? [] : ['file' => $file], ...$options]), Artisan::output()];
}

/**
 * What the check says about the communities: the lines after the first one, which says that the file is right
 *
 * @return list<string>
 */
function plansList(?string $file = null, array $options = []): array
{
    [$code, $text] = plansCheck($file ?? base_path('tests/Fixtures/plans/plans.json'), $options);
    expect($code)->toBe(0);

    return array_slice(explode("\n", rtrim($text)), 1);
}

/**
 * A public community that anybody can join, with this short name: the first plan gives all that it uses
 */
function listedCommunity(string $slug, array $values = []): Community
{
    return Community::factory()->create(['slug' => $slug, 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open, ...$values]);
}

/**
 * New spaces of this community. The factory alone would make a group, and a community for it
 *
 * @return array<int, Space>
 */
function listedSpaces(Community $community, int $number, KnowiiSpaceType $type = KnowiiSpaceType::Discussion): array
{
    return $number === 0 ? [] : Space::factory()->count($number)->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => $type])->all();
}

/**
 * An event of tomorrow in a live room
 */
function listedRoom(Community $community, array $values = []): Event
{
    return Event::factory()->inSpace(listedSpaces($community, 1, KnowiiSpaceType::Events)[0])->withRoom()->create(['starts_at' => CarbonImmutable::now()->addDay(), 'ends_at' => CarbonImmutable::now()->addDay()->addHour(), ...$values]);
}

/**
 * An image that takes so many bytes
 */
function listedFile(Community $community, int $bytes): void
{
    Upload::query()->create([
        'user_id' => null, 'community_id' => $community->id, 'path' => 'c/plan.webp', 'mime_type' => 'image/webp', 'alt' => '', 'sizes' => [], 'width' => 10, 'height' => 10,
        'size_bytes' => 1, 'stored_bytes' => $bytes, 'disk' => 'public',
    ]);
}

/**
 * What the database holds from the time when the instance had plans
 */
function listedPlan(Community $community, string $plan, ?string $kept = null): void
{
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2027-03-01']);
}

/**
 * Ten communities that show each line of the list, by their short names
 *
 * @return array<string, Community>
 */
function listedCommunities(): array
{
    $private = ['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation];
    $all = [
        'exempt' => listedCommunity('our-place', $private),
        'private' => listedCommunity('night-owls', $private),
        'invitation' => listedCommunity('book-circle', ['join_policy' => KnowiiCommunityJoinPolicy::Invitation]),
        'program' => listedCommunity('spring-course'),
        'room' => listedCommunity('open-hour'),
        'plain' => listedCommunity('quiet-garden'),
        'full' => listedCommunity('writers-club'),
        'before' => listedCommunity('night-readers', $private),
        'by-hand' => listedCommunity('gardeners'),
        'kept' => listedCommunity('old-friends', $private),
    ];
    Program::factory()->count(2)->create(['community_id' => $all['program']->id]);
    listedRoom($all['room']);
    listedSpaces($all['full'], 6);
    listedFile($all['full'], 900 * 1024 ** 2);
    listedPlan($all['before'], 'acorn');
    listedRoom($all['before']);
    // What does not come any more is no use of a room
    listedRoom($all['before'], ['state' => KnowiiEventState::Cancelled]);
    listedRoom($all['before'], ['starts_at' => CarbonImmutable::now()->subHours(2), 'ends_at' => CarbonImmutable::now()->subHour()]);
    listedPlan($all['by-hand'], 'birch');
    CommunityPlanGrant::query()->create(['community_id' => $all['by-hand']->id, 'plan_key' => 'birch', 'reason' => 'A test', 'starts_on' => '2027-01-01', 'ends_on' => null]);
    Program::factory()->create(['community_id' => $all['by-hand']->id]);
    listedSpaces($all['by-hand'], 12);
    listedPlan($all['kept'], 'acorn', 'oak');

    return $all;
}

/**
 * The file of the tests, with this community as an exemption
 */
function plansFileFor(Community $exempt): string
{
    return plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => [['community' => $exempt->cuid, 'reason' => 'A test']]]);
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
    expect($code)->toBe(0)->and(array_slice(explode("\n", trim($text)), 1, 4))->toBe([
        '- exempt[0]: its last day is in less than 30 days. Does the owner know?',
        '- exempt[2]: its last day is over, so it gives nothing',
        '- exempt[3]: this instance has no community abcdefghij0123456789',
        'This instance has no plans now. With this file, of 3 shared communities:',
    ]);
});

test('it warns for an exemption of a personal community, which has no plan', function () {
    $personal = Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]);
    $file = plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => [['community' => $personal->cuid, 'reason' => 'A test']]]);

    expect(plansCheck($file)[1])->toContain("- exempt[0]: {$personal->cuid} is a personal community, which has no plan of its own, so it gives nothing");
});

test('a database that does not answer does not stop the check, and the check says it one time', function (bool $hasExemption, array $settings) {
    $community = Community::factory()->create();
    config()->set($settings);
    $file = $hasExemption ? plansFileFor($community) : base_path('tests/Fixtures/plans/plans.json');
    DB::beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
        throw new QueryException((string) $connection->getName(), $query, $bindings, new PDOException('No connection'));
    });

    [$code, $text] = plansCheck($file);
    expect($code)->toBe(0)->and($text)->toContain('The file is right.')->and(substr_count($text, '- The communities were not compared with the file, because the database does not answer'))->toBe(1);
})->with([
    'a file with an exemption' => [true, []],
    // The check before the first plans asks the database nothing else
    'a file without one' => [false, []],
    'the plans switched off' => [false, ['features.off' => ['plans']]],
]);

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

test('before the first plans, the check says what each community gets and what closes', function (array $settings, array $first) {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    roomsConfigured();
    plansConfigured();
    config()->set($settings);
    $all = listedCommunities();
    [, $personal] = Community::factory()->count(2)->create(['visibility' => KnowiiCommunityVisibility::Personal]);
    listedRoom($personal);
    $before = DB::table('communities')->orderBy('id')->get()->all();

    expect(plansList(plansFileFor($all['exempt'])))->toBe([
        ...$first,
        '   1 is exempt: it has everything.',
        '   4 keep everything, without a limit of a plan, until the end of a plan is built. What they use of a plan: 1 is private, 2 are by invitation, 1 has a program, 1 has a coming live room.',
        '   1 had a plan before, and uses something that "acorn" does not give. It keeps it, and gets nothing new of it.',
        "        night-readers ({$all['before']->cuid}): private, 1 coming live room, which will not open",
        '   2 get the plan "acorn". 1 of these reaches a number with this file: it keeps what it has, and gets nothing new of it.',
        "        writers-club ({$all['full']->cuid}): 6 of 6 spaces, 900 MB of 512 MB",
        '   1 gets the plan "birch". It reaches a number with this file: it keeps what it has, and gets nothing new of it.',
        "        gardeners ({$all['by-hand']->cuid}): 12 of 12 spaces",
        '   1 keeps the plan "oak" from before.',
        '2 personal communities can have no new live room. 1 of them has a coming event in one: this room will not open.',
    ])->and(DB::table('communities')->orderBy('id')->get()->all())->toEqual($before);
})->with([
    'no file' => [['plans' => null], ['This instance has no plans now. With this file, of 10 shared communities:']],
    'the switch' => [['features.off' => ['plans']], [
        '- This instance has no plans, because FEATURES_OFF names them. The start still reads the file, so a mistake in it still stops the start.',
        'With this file and with the plans on, of 10 shared communities:',
    ]],
]);

test('the list says what the run gives', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    $all = listedCommunities();
    // An exemption by hand, a plan whose last day is over, and one that starts tomorrow
    foreach ([['all', '2027-01-01', null], ['oak', '2027-01-01', '2027-03-09'], ['forest', '2027-03-11', null]] as $index => [$plan, $from, $until]) {
        $all[] = $community = listedCommunity("by-hand-{$index}");
        CommunityPlanGrant::query()->create(['community_id' => $community->id, 'plan_key' => $plan, 'reason' => 'A test', 'starts_on' => $from, 'ends_on' => $until]);
        listedPlan($community, $index === 0 ? 'acorn' : 'oak');
    }
    $file = plansFileFor($all['exempt']);
    $read = Plans::readFile($file);
    $said = Plans::during($read, static fn (): array => CommunityPlan::afterTheNextRun(Community::query()->get()->all(), CommunityPlan::usesOfEach()));

    // Nothing of the question stays
    expect(Plans::exist())->toBeFalse();
    config()->set('plans', $read);
    $this->artisan('plans:settle')->assertSuccessful();
    foreach ($all as $name => $community) {
        $now = $community->refresh();
        expect([$said[$now->id]['plan']->key, $said[$now->id]['isKept']])->toBe([CommunityPlan::current($now)->key, $now->kept_plan_key !== null], (string) $name);
    }
    expect(array_unique(array_map(static fn (array $one): string => $one['plan']->key, $said)))->toContain('acorn')->toContain('birch')->toContain('oak')->toContain('all');
});

test('one community reads as one', function () {
    listedCommunity('night-owls', ['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation]);

    expect(plansList())->toBe([
        'This instance has no plans now. With this file, of 1 shared community:',
        '  1 keeps everything, without a limit of a plan, until the end of a plan is built. What it uses of a plan: 1 is private, 1 is by invitation.',
    ]);
});

test('a community that was exempt keeps everything, also when it uses nothing of a plan', function () {
    listedPlan(listedCommunity('quiet-garden'), 'all');

    expect(array_slice(plansList(), 1))->toBe(['  1 keeps everything, without a limit of a plan, until the end of a plan is built.']);
});

test('several communities and several rooms read as several', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    roomsConfigured();
    foreach (['night-owls', 'night-readers'] as $slug) {
        listedPlan($community = listedCommunity($slug), 'acorn');
        listedRoom($community);
        listedRoom($community);
        listedRoom(Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]));
    }

    $lines = plansList();
    expect($lines[1])->toBe('  2 had a plan before, and use something that "acorn" does not give. They keep it, and get nothing new of it.')
        ->and($lines[2])->toEndWith(': 2 coming live rooms, which will not open')
        ->and($lines[4])->toBe('2 personal communities can have no new live room. 2 of them have a coming event in one: these rooms will not open.');

    plansConfigured();
    config()->set('plans.plans.0.features', ['rooms']);
    $lines = array_values(array_filter(plansList(), static fn (string $line): bool => ! str_starts_with($line, '- ')));
    expect($lines[0])->toBe('This file closes something for 2 shared communities. They keep what they have, and get nothing new of it:')
        ->and($lines[3])->toBe('2 personal communities have a coming event in a live room. These rooms will not open.');
    listedPlan($community, 'forest');
    expect(array_values(array_filter(plansList(), static fn (string $line): bool => ! str_starts_with($line, '- ')))[0])->toBe('This file closes something for 1 shared community. It keeps what it has, and gets nothing new of it:');
});

test('the names that an operator helps by hand come first, and a line without a name says so', function () {
    $file = plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['limits' => ['spaces' => 1]]]]));
    listedSpaces(listedCommunity('writers-club'), 1);
    foreach (range(1, 50) as $number) {
        listedPlan(listedCommunity(sprintf('club-%02d', $number), ['visibility' => KnowiiCommunityVisibility::Private]), 'acorn');
    }

    $lines = plansList($file);
    expect($lines[1])->toStartWith('  50 had a plan before')->and($lines[51])->toStartWith('        club-50 (')
        ->and($lines[52])->toStartWith('   1 gets the plan "acorn".')->and($lines[53])->toBe('        1 name is not shown. With --all, the check prints every name.');
    listedSpaces(listedCommunity('writers-hall'), 1);
    expect(plansList($file)[53])->toBe('        2 names are not shown. With --all, the check prints every name.');
});

test('the names that need help come first for every plan, before the numbers of the first one', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    roomsConfigured();
    $file = plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['limits' => ['spaces' => 1]]]]));
    listedSpaces(listedCommunity('writers-club'), 1);
    $gardeners = listedCommunity('gardeners');
    CommunityPlanGrant::query()->create(['community_id' => $gardeners->id, 'plan_key' => 'birch', 'reason' => 'A test', 'starts_on' => '2027-01-01', 'ends_on' => null]);
    listedPlan($gardeners, 'birch');
    listedRoom($gardeners);

    $lines = plansList($file);
    expect($lines[1])->toBe('  1 had a plan before, and uses something that "birch" does not give. It keeps it, and gets nothing new of it.')
        ->and($lines[2])->toStartWith('       gardeners (')->and($lines[3])->toStartWith('  1 gets the plan "acorn".')->and($lines[4])->toStartWith('       writers-club (');
});

test('the numbers of the list are the ones of the plan, as the gates count', function () {
    config()->set('communities.storage_bytes', 8 * 1024 ** 3);
    $community = listedCommunity('writers-club');
    foreach ([KnowiiCommunityMemberRole::Admin, KnowiiCommunityMemberRole::Moderator, KnowiiCommunityMemberRole::Member] as $role) {
        $community->users()->attach(User::factory()->count($role === KnowiiCommunityMemberRole::Member ? 36 : 1)->create()->modelKeys(), ['role' => $role]);
    }
    listedSpaces($community, 5);
    listedFile($community, 512 * 1024 ** 2 - 1);
    // 39 people with the owner, a team of 2 without the owner, 5 spaces
    expect(plansList()[2])->toBe("       writers-club ({$community->cuid}): 2 of 2 admins and moderators");

    $community->users()->attach(User::factory()->create()->id, ['role' => KnowiiCommunityMemberRole::Member]);
    listedSpaces($community, 1);
    listedFile($community, 1);
    expect(plansList()[2])->toBe("       writers-club ({$community->cuid}): 40 of 40 members, 2 of 2 admins and moderators, 6 of 6 spaces, 512 MB of 512 MB");

    $community->users()->attach(User::factory()->create()->id, ['role' => KnowiiCommunityMemberRole::Moderator]);
    expect(plansList()[2])->toContain(': 41 of 40 members, 3 of 2 admins and moderators, ');
});

test('a plan with no place for something names only who has it', function () {
    $file = plansFileWith(static fn (array $plans): array => ['plans' => [[...$plans['plans'][0], 'limits' => ['team' => 0, 'spaces' => 0]]]]);
    listedCommunity('quiet-garden');
    $community = listedCommunity('writers-club');
    listedSpaces($community, 1);

    expect(array_slice(plansList($file), 1))->toBe([
        '  2 get the plan "acorn". 1 of these reaches a number with this file: it keeps what it has, and gets nothing new of it.',
        "       writers-club ({$community->cuid}): 1 of 0 spaces",
    ]);
});

test('a community that is over the setting of the instance is not in the list: this counts today already', function () {
    config()->set('communities.storage_bytes', 1024 ** 3);
    $community = listedCommunity('writers-club');
    listedFile($community, 2 * 1024 ** 3);
    $file = static fn (?float $most): string => plansFileWith(static fn (array $plans): array => ['plans' => [[...$plans['plans'][0], 'limits' => $most === null ? [] : ['storage_gb' => $most]]]]);

    foreach ([null, 1, 0.5] as $most) {
        expect(plansList($file($most)))->toBe(['This instance has no plans now. With this file, of 1 shared community:', '  1 gets the plan "acorn".']);
    }
    // Another one has a place today, and none with the file
    $other = listedCommunity('quiet-garden');
    listedFile($other, 600 * 1024 ** 2);
    expect(array_slice(plansList($file(0.5)), 1))->toBe(['  2 get the plan "acorn". 1 of these reaches a number with this file: it keeps what it has, and gets nothing new of it.', "       quiet-garden ({$other->cuid}): 600 MB of 512 MB"]);
});

test('the check prints 50 names, and every name on request', function () {
    foreach (range(1, 60) as $number) {
        listedSpaces(listedCommunity(sprintf('club-%02d', $number)), 1);
    }
    $file = plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['limits' => ['spaces' => 1]]]]));

    $lines = plansList($file);
    expect($lines)->toHaveCount(53)
        ->and($lines[1])->toBe('  60 get the plan "acorn". 60 of these reach a number with this file: they keep what they have, and get nothing new of it.')
        ->and($lines[2])->toStartWith('        club-01 (')->and($lines[51])->toStartWith('        club-50 (')
        ->and($lines[52])->toBe('        10 more names are not shown. With --all, the check prints every name.');

    $lines = plansList($file, ['--all' => true]);
    expect($lines)->toHaveCount(62)->and($lines[61])->toStartWith('        club-60 (');
});

test('the check reads each table a fixed number of times, and writes nothing', function () {
    $queries = static function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        plansList();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    listedCommunities();
    $few = $queries();
    foreach (range(1, 12) as $number) {
        $community = listedCommunity("more-{$number}", ['visibility' => KnowiiCommunityVisibility::Private]);
        Program::factory()->create(['community_id' => $community->id]);
        listedPlan($community, 'acorn');
    }

    expect($queries())->toBe($few);
    foreach ($few as $query) {
        expect(strtolower($query))->toStartWith('select')->not->toContain('for no key update');
    }
});

test('with plans, the check writes nothing either, also when the next run has something to do', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    plansConfigured();
    // Most of them wait for the run that gives them their plan
    listedCommunities();
    $rows = static fn (): array => array_map(static fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), ['communities', 'community_plan_grants']);
    $before = $rows();
    DB::enableQueryLog();
    plansList(plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['limits' => ['spaces' => 1]]]])));
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($rows())->toEqual($before)->and($queries)->not->toBe([]);
    foreach ($queries as $query) {
        expect(strtolower($query))->toStartWith('select')->not->toContain(' for ');
    }
});

test('two of each kind read as two', function () {
    roomsConfigured();
    $exempt = [];
    foreach (['one', 'two'] as $name) {
        $exempt[] = ['community' => listedCommunity("exempt-{$name}")->cuid, 'reason' => 'A test'];
        listedPlan(listedCommunity("kept-{$name}"), 'acorn', 'oak');
        $all = listedCommunity("all-{$name}", ['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
        Program::factory()->create(['community_id' => $all->id]);
        listedRoom($all);
    }

    expect(array_slice(plansList(plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => $exempt])), 1))->toBe([
        '  2 are exempt: they have everything.',
        '  2 keep everything, without a limit of a plan, until the end of a plan is built. What they use of a plan: 2 are private, 2 are by invitation, 2 have a program, 2 have a coming live room.',
        '  2 keep the plan "oak" from before.',
    ]);
});

test('the check never names a personal community, and no person', function () {
    roomsConfigured();
    $owner = User::factory()->create(['name' => 'Quentin Ashdown', 'email' => 'quentin@example.com']);
    $community = listedCommunity('writers-club', ['owner_id' => $owner->id]);
    listedSpaces($community, 6);
    $personal = Community::factory()->create(['owner_id' => $owner->id, 'slug' => 'quentin-notes', 'name' => 'The notes of Quentin', 'visibility' => KnowiiCommunityVisibility::Personal]);
    listedRoom($personal);

    $text = implode("\n", plansList(options: ['--all' => true]));
    expect($text)->toContain('writers-club')->toContain('1 personal community can have no new live room. It has a coming event in one: this room will not open.');
    foreach (['uentin', 'Ashdown', $personal->cuid, $owner->cuid] as $private) {
        expect(str_contains($text, (string) $private))->toBeFalse($private);
    }
});

test('each thing that a file closes has its words', function () {
    $community = listedCommunity('book-circle', ['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    listedPlan($community, 'acorn');
    Program::factory()->count(2)->create(['community_id' => $community->id]);

    expect(plansList()[2])->toBe("       book-circle ({$community->cuid}): by invitation, 2 programs");
});

test('a later file does not name what the plan of today does not give either', function () {
    roomsConfigured();
    plansConfigured();
    $community = listedCommunity('night-owls', ['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    listedPlan($community, 'acorn');
    Program::factory()->create(['community_id' => $community->id]);
    listedRoom($community);

    expect(plansList())->toBe(['This file closes nothing that a shared community uses today.']);
});

test('a file with another key for its first plan is compared with the plan of today', function () {
    plansConfigured();
    [$full, $other] = [listedCommunity('already-full'), listedCommunity('writers-club')];
    foreach ([[$full, 6], [$other, 5]] as [$community, $spaces]) {
        listedPlan($community, 'acorn');
        listedSpaces($community, $spaces);
    }
    $file = plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['key' => 'seed', 'limits' => ['spaces' => 5]]]]));

    expect(array_values(array_filter(plansList($file), static fn (string $line): bool => ! str_starts_with($line, '- '))))->toBe([
        'This file closes something for 1 shared community. It keeps what it has, and gets nothing new of it:',
        "    writers-club ({$other->cuid}), plan \"seed\": 5 of 5 spaces",
    ]);
});

test('the line about the personal communities is there only when they lose something', function () {
    roomsConfigured();
    $personal = Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]);
    $withRooms = plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['features' => ['rooms']], ['features' => ['programs', 'rooms']]]]));
    $list = static fn (?string $file = null): array => array_values(array_filter(plansList($file), static fn (string $line): bool => ! str_starts_with($line, '- ')));
    // Before the first plans, also without a coming event. A first plan with live rooms takes nothing away
    expect($list())->toBe(['1 personal community can have no new live room.'])->and($list($withRooms))->toBe([]);

    // Later only with a coming event, and only when the first plan of now has live rooms
    plansConfigured();
    config()->set('plans.plans.0.features', ['rooms']);
    expect($list())->toBe([]);
    listedRoom($personal);
    expect($list())->toHaveCount(1);
    config()->set('plans.plans.0.features', []);
    expect($list())->toBe([]);
});

test('the instance has its own plans again after a question that fails', function () {
    plansConfigured();
    $read = Plans::readFile(plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [['key' => 'seed']]])));

    expect(static fn () => Plans::during($read, static fn () => throw new RuntimeException(Plans::first()->key)))->toThrow(RuntimeException::class, 'seed')
        ->and(Plans::first()->key)->toBe('acorn');
});

test('with the plans switched off, the check names an exemption for nobody', function () {
    config()->set('features.off', ['plans']);
    $file = plansFileWith(static fn (array $plans): array => [...$plans, 'exempt' => [['community' => 'abcdefghij0123456789', 'reason' => 'A test']]]);

    expect(plansCheck($file)[1])->toContain('- exempt[0]: this instance has no community abcdefghij0123456789');
});

test('without live rooms on the instance, the check says nothing about them', function () {
    $community = listedCommunity('open-hour');
    listedPlan($community, 'acorn');
    listedRoom($community);
    listedRoom(Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]));

    expect(plansList())->toBe(['This instance has no plans now. With this file, of 1 shared community:', '  1 gets the plan "acorn".']);
});

test('a later file names the communities for which it closes something', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    roomsConfigured();
    plansConfigured();
    [$full, $under, $kept, $over, $hall] = [listedCommunity('writers-club'), listedCommunity('quiet-garden'), listedCommunity('old-friends'), listedCommunity('already-full'), listedCommunity('open-hour')];
    foreach ([[$full, 'birch', null, 8], [$under, 'birch', null, 7], [$kept, 'acorn', 'oak', 9], [$over, 'acorn', null, 6], [$hall, 'oak', null, 0]] as [$community, $plan, $keeps, $spaces]) {
        listedPlan($community, $plan, $keeps);
        listedSpaces($community, $spaces);
    }
    CommunityPlanGrant::query()->create(['community_id' => $full->id, 'plan_key' => 'birch', 'reason' => 'A test', 'starts_on' => '2027-01-01']);
    CommunityPlanGrant::query()->create(['community_id' => $under->id, 'plan_key' => 'birch', 'reason' => 'A test', 'starts_on' => '2027-01-01']);
    CommunityPlanGrant::query()->create(['community_id' => $hall->id, 'plan_key' => 'oak', 'reason' => 'A test', 'starts_on' => '2027-01-01']);
    listedRoom($hall);
    expect(plansList())->toBe(['This file closes nothing that a shared community uses today.']);

    // The number of birch is 8 now, and the one of oak 9. Oak has no live rooms any more
    // One that is full today already is not named for a lower number: nothing closes for it
    $file = plansFileWith(static fn (array $plans): array => array_replace_recursive($plans, ['plans' => [0 => ['limits' => ['spaces' => 5]], 1 => ['limits' => ['spaces' => 8]], 2 => ['features' => [1 => 'cohorts'], 'limits' => ['spaces' => 9]]]]));
    $lines = array_values(array_filter(plansList($file), static fn (string $line): bool => ! str_starts_with($line, '- ')));
    expect($lines)->toBe([
        'This file closes something for 3 shared communities. They keep what they have, and get nothing new of it:',
        "    old-friends ({$kept->cuid}), plan \"oak\": 9 of 9 spaces",
        "    open-hour ({$hall->cuid}), plan \"oak\": 1 coming live room, which will not open",
        "    writers-club ({$full->cuid}), plan \"birch\": 8 of 8 spaces",
    ]);
});

test('a later file says that a coming live room of a personal community will not open', function () {
    roomsConfigured();
    plansConfigured();
    config()->set('plans.plans.0.features', ['rooms']);
    listedRoom(Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]));

    expect(array_slice(plansList(), -1))->toBe(['1 personal community has a coming event in a live room. This room will not open.']);
});

test('the list of a file without a plan that is in use is not there: the instance does not start with it', function (bool $isOff) {
    config()->set('features.off', $isOff ? ['plans'] : []);
    $community = listedCommunity('writers-club');
    CommunityPlanGrant::query()->create(['community_id' => $community->id, 'plan_key' => 'oak', 'reason' => 'A test', 'starts_on' => '2027-01-01']);
    $file = plansFileWith(static fn (array $plans): array => ['plans' => [$plans['plans'][0]]]);

    [$code, $text] = plansCheck($file);
    // While the plans are off, the start does not need the plan
    expect($code)->toBe($isOff ? 0 : 1)->and($text)->toContain('The plan "oak" is not there, and 1 community has it.')->toContain('`plans:settle` refuses the file without it')->not->toContain('With this file');
})->with(['with plans' => false, 'with the plans switched off' => true]);

test('the use of every community in one question is the use of each one', function () {
    listedCommunities();
    $community = listedCommunity('all-kinds');
    $community->users()->attach(User::factory()->count(2)->create()->modelKeys(), ['role' => KnowiiCommunityMemberRole::Moderator]);
    $community->users()->attach(User::factory()->count(3)->create()->modelKeys(), ['role' => KnowiiCommunityMemberRole::Member]);

    $each = CommunityUse::ofEach();
    foreach (Community::query()->get() as $one) {
        expect($each[$one->id])->toBe(CommunityUse::of($one), $one->slug);
    }
    expect($each[$community->id])->toBe(['members' => 6, 'team' => 2, 'spaces' => 0, 'storage' => 0]);
});
