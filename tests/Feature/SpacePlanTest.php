<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\DeletesSpaces;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPlanGate;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\PlanRefusalException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\PlanGate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

/*
 * The number of spaces of a plan (#1910, ADR 0090): a new space needs a free place, and every space that is there stays with all of its
 * content. The plans are the ones of plansConfigured(), with numbers that a test can fill: Acorn has 2 spaces, Birch 3, Oak 5 and
 * Forest no number.
 */

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    plansConfigured();
    spacesOfThePlans(2, 3, 5, null);
    spacesPlan('acorn');
    $this->url = route('communities.plan', ['communitySlug' => $this->community->slug]);
});

function spacesOfThePlans(?int ...$numbers): void
{
    foreach ($numbers as $plan => $number) {
        config()->set("plans.plans.{$plan}.limits.spaces", $number);
    }
}

function spacesPlan(?string $plan, ?string $kept = null): void
{
    DB::table('communities')->where('id', test()->community->id)->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);
}

/**
 * The community has this many spaces now
 */
function spacesThere(int $number): void
{
    Space::query()->where('community_id', test()->community->id)->delete();
    if ($number === 0) {
        return;
    }
    $row = Space::factory()->inGroup(test()->group)->create()->getAttributes();
    unset($row['id']);
    foreach (array_chunk($number === 1 ? [] : range(2, $number), 100) as $numbers) {
        Space::query()->insert(array_map(static fn (int $one): array => [...$row, 'cuid' => 'space'.$one, 'slug' => 'space-'.$one], $numbers));
    }
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function oneMoreSpace(array $overrides = []): array
{
    return ['name' => 'One more', 'type' => 'discussion', 'visibility' => 'members', 'posting_policy' => 'members', 'space_group_cuid' => test()->group->cuid, ...$overrides];
}

/**
 * This person asks for a new space, with a session, or with a token that has these abilities
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<string>|null  $abilities
 */
function spaceCall(string $role = 'owner', array $overrides = [], ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail(test()->c[$role]->id);
    $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);

    return test()->postJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]), oneMoreSpace($overrides));
}

const NO_MORE_SPACES = 'This community cannot have more spaces at the moment. Ask the owner or an admin.';

test('each reader gets the refusal in their words, and only the owner and the admins read the numbers', function (string $role, ?array $abilities, bool $readsThePlan) {
    spacesThere(2);

    spaceCall($role, abilities: $abilities)->assertForbidden()
        ->assertJsonPath('category', 'business')->assertJsonPath('type', 'authorizationIssue')
        ->assertJsonPath('message', $readsThePlan ? 'All 2 spaces are in use. They stay as they are. For one more, you need a larger plan.' : NO_MORE_SPACES)
        ->assertJsonPath('metadata', $readsThePlan ? ['reason' => 'limit_reached', 'limit' => 'spaces', 'used' => 2, 'most' => 2, 'plan' => 'birch', 'plan_url' => $this->url] : ['reason' => 'limit_reached']);
    expect($this->community->spaces()->count())->toBe(2);
})->with([
    'the owner' => ['owner', null, true],
    'an admin' => ['admin', null, true],
    'a moderator who manages the spaces' => ['moderator', null, false],
    'the owner, with a token that reads the community' => ['owner', ['communities:write', 'communities:read'], true],
    'the owner, with a token that does not' => ['owner', ['communities:write'], false],
    'a moderator, with a token that reads the community' => ['moderator', ['communities:write', 'communities:read'], false],
]);

test('the words follow the numbers, and a larger plan is there only when it helps', function (int $used, array $numbers, string $owner, string $admin, ?string $plan) {
    spacesOfThePlans(...$numbers);
    spacesThere($used);
    $metadata = ['reason' => 'limit_reached', 'limit' => 'spaces', 'used' => $used, 'most' => $numbers[0], 'plan' => $plan, ...$plan === null ? [] : ['plan_url' => $this->url]];

    spaceCall()->assertForbidden()->assertJsonPath('message', $owner)->assertJsonPath('metadata', $metadata);
    spaceCall('admin')->assertForbidden()->assertJsonPath('message', $admin)->assertJsonPath('metadata', $metadata);
    spaceCall('moderator')->assertForbidden()->assertJsonPath('message', NO_MORE_SPACES)->assertJsonPath('metadata', ['reason' => 'limit_reached']);
})->with([
    'one place' => [1, [1, 3, 5, null], ...array_fill(0, 2, 'The one space is in use. It stays as it is. For one more, you need a larger plan.'), 'birch'],
    'over the number' => [4, [2, 5, 5, null], ...array_fill(0, 2, 'You have 4 spaces. The most is 2 now. They stay as they are. For a new one, you need a larger plan.'), 'birch'],
    // Birch has more, and not enough for one more
    'over the number of the next plan too' => [4, [2, 4, 6, null], ...array_fill(0, 2, 'You have 4 spaces. The most is 2 now. They stay as they are. For a new one, you need a larger plan.'), 'oak'],
    'only the last plan helps, because it has no number' => [5, [5, 5, 5, null], ...array_fill(0, 2, 'All 5 spaces are in use. They stay as they are. For one more, you need a larger plan.'), 'forest'],
    'no plan helps' => [3, [3, 3, 3, 3], 'All 3 spaces are in use. They stay as they are. For one more, write to the team of this site.', 'All 3 spaces are in use. They stay as they are. For one more, the owner can write to the team of this site.', null],
    'over the number, and no plan helps' => [4, [3, 3, 3, 3], 'You have 4 spaces. The most is 3 now. They stay as they are. For a new one, write to the team of this site.', 'You have 4 spaces. The most is 3 now. They stay as they are. For a new one, the owner can write to the team of this site.', null],
    'a plan without a space' => [0, [0, 3, 5, null], ...array_fill(0, 2, "New spaces are in the plan \u{2068}Birch\u{2069}."), 'birch'],
    'a plan without a space, and spaces of before' => [2, [0, 3, 5, null], ...array_fill(0, 2, "New spaces are in the plan \u{2068}Birch\u{2069}. Every space that you have stays as it is."), 'birch'],
    'no plan with a space' => [0, [0, 0, 0, 0], 'No plan of this site has a place for one more space. Write to the team of this site.', 'No plan of this site has a place for one more space. The owner can write to the team of this site.', null],
    // Three plans have spaces, and not enough of them
    'a plan without a space, and no plan with enough of them' => [4, [0, 3, 3, 3], ...array_map(static fn (string $who): string => "No plan of this site has a place for one more space. {$who}rite to the team of this site. Every space that you have stays as it is.", ['W', 'The owner can w']), null],
]);

test('a community with a free place gets its space, and the number of a plan of before counts too', function (?string $plan, ?string $kept, int $used) {
    spacesPlan($plan, $kept);
    spacesThere($used);

    spaceCall()->assertCreated();
})->with([
    'the last free place' => ['acorn', null, 1],
    'the plan of before has more' => ['acorn', 'oak', 4],
    'a plan without a number' => ['forest', null, 6],
    'an exemption' => ['all', null, 6],
    'nobody settled it yet' => [null, null, 6],
]);

test('every space of this community counts, whatever its type is, and no space of another one', function () {
    spacesThere(1);
    Space::factory()->count(3)->create();

    spaceCall(overrides: ['type' => 'link', 'url' => 'https://example.com/shop'])->assertCreated();
    spaceCall()->assertForbidden()->assertJsonPath('metadata.used', 2);
});

test('the number of a plan of before is the one that counts at its end', function () {
    spacesPlan('acorn', 'oak');
    spacesThere(5);

    spaceCall()->assertForbidden()->assertJsonPath('metadata.most', 5)->assertJsonPath('metadata.plan', 'forest');
});

test('a personal community has no number', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    spacesThere(6);

    spaceCall()->assertCreated();
});

test('the right of the person and the fields come first, as before', function () {
    spacesThere(2);
    $this->community->update(['moderator_permissions' => ['manage_spaces' => false]]);
    $calls = fn (): array => array_map(static fn (array $call): array => [($answer = spaceCall(...$call))->status(), $answer->getContent()], [
        ['member'], ['moderator'], ['outsider'], ['member', ['name' => '']], ['owner', ['name' => '']], ['owner', ['space_group_cuid' => 'nogroup']], ['owner', ['type' => 'forum']],
    ]);

    $refused = $calls();
    config()->set('plans', null);
    expect($refused)->toBe($calls())->and(array_column($refused, 0))->toBe([403, 403, 403, 403, 400, 400, 400]);
});

test('the most of the platform answers first, with its own words and before a press with none', function () {
    spacesOfThePlans(2, 3, 5, Constants::MAX_SPACES_PER_COMMUNITY);
    spacesThere(Constants::MAX_SPACES_PER_COMMUNITY);

    foreach (['acorn', 'forest'] as $plan) {
        spacesPlan($plan);
        spaceCall()->assertUnprocessable()->assertJsonPath('category', 'business')
            ->assertJsonPath('message', 'A community can have at most '.Constants::MAX_SPACES_PER_COMMUNITY.' spaces')->assertJsonPath('metadata', null);
        expect(value(PlanGate::closed($this->community->fresh(), $this->c['owner'], KnowiiPlanGate::Spaces)['closed_gates']))->toBeNull($plan);
    }
});

test('a refused space leaves no group and tells nobody, and a deleted space gives its place back', function () {
    Event::fake([SpaceTreeChanged::class]);
    spacesOfThePlans(0);
    $this->group->delete();
    spaceCall('owner', ['space_group_cuid' => null])->assertStatus(400);
    try {
        app(CreatesSpaces::class)->create($this->c['owner'], $this->community, array_diff_key(oneMoreSpace(), ['space_group_cuid' => 0]));
        $this->fail('The space was created');
    } catch (PlanRefusalException) {
        expect($this->community->spaceGroups()->count())->toBe(0);
    }
    Event::assertNotDispatched(SpaceTreeChanged::class);

    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    spacesOfThePlans(2);
    spacesThere(2);
    spaceCall()->assertForbidden();
    app(DeletesSpaces::class)->delete($this->c['owner'], $this->community->spaces()->firstOrFail());
    spaceCall()->assertCreated();
    spaceCall()->assertForbidden();
});

test('a community at its number changes, moves, orders and deletes its spaces, and adds a space group', function () {
    spacesThere(4);
    $owner = $this->actingAs($this->c['owner'], 'web');
    $path = fn (string $route, array $more = []): string => '/'.ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ...$more]);
    [$first, $second] = $this->community->spaces()->orderBy('id')->take(2)->get()->all();

    $group = $owner->postJson($path(ApiRoutes::COMMUNITY_SPACE_GROUPS), ['name' => 'More'])->assertCreated()->json('data.cuid');
    $owner->patchJson($path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_SPACE => $first->cuid]), ['name' => 'Another name'])->assertOk();
    $owner->patchJson($path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_SPACE => $first->cuid]), ['space_group_cuid' => $group])->assertOk();
    $order = $this->group->spaces()->pluck('cuid')->reverse()->values()->all();
    $owner->postJson($path(ApiRoutes::COMMUNITY_SPACE_GROUP_SPACES_REORDER, [ApiRoutes::PARAM_SPACE_GROUP => $this->group->cuid]), ['space_cuids' => $order])->assertOk();
    $owner->deleteJson($path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_SPACE => $second->cuid]))->assertNoContent();
    expect($this->community->spaces()->count())->toBe(3);
});

/**
 * What a new space locks, counts and writes, in its order
 *
 * @return list<string>
 */
function spaceSteps(Closure $act): array
{
    $outside = DB::transactionLevel();
    $steps = [];
    $isOn = true;
    DB::listen(function (QueryExecuted $query) use (&$steps, &$isOn, $outside): void {
        $sql = strtolower($query->sql);
        $where = DB::transactionLevel() > $outside ? '' : ' outside';
        if (! $isOn) {
            return;
        }
        if (preg_match('/ from "communities" where .* for (update|no key update|share|key share)$/', $sql, $match) === 1) {
            $steps[] = 'lock '.$match[1].$where;
        } elseif (preg_match('/^select count\(\*\) .*from "spaces"/', $sql) === 1) {
            $steps[] = 'count'.$where;
        } elseif (preg_match('/^insert into "(space_groups|spaces)"/', $sql, $match) === 1) {
            $steps[] = 'write '.$match[1].$where;
        }
    });
    $act();
    $isOn = false;

    return $steps;
}

test('one lock for both ways, before the count, so that a post does not wait for a new space', function (?array $setting, int $counts) {
    if ($setting !== null) {
        config()->set($setting);
    }
    $new = fn (array $input): Space => app(CreatesSpaces::class)->create($this->c['owner'], $this->community, $input);

    expect(spaceSteps(fn () => $new(oneMoreSpace())))->toBe(['lock no key update', ...array_fill(0, $counts, 'count'), 'write spaces']);
    $this->community->spaces()->delete();
    $this->group->delete();
    expect(spaceSteps(fn () => $new(array_diff_key(oneMoreSpace(), ['space_group_cuid' => 0]))))->toBe(['lock no key update', ...array_fill(0, $counts, 'count'), 'write space_groups', 'write spaces']);
})->with([
    'with plans' => [null, 2],
    // The gate counts nothing without a number
    'a plan without a number' => [['plans.plans.0.limits.spaces' => null], 1],
    'without plans' => [['plans' => null], 1],
    'with the plans switched off' => [['features.off' => ['plans']], 1],
]);

test('two people at the last place: the second one waits, and reads that it is taken', function (?string $setting, string $reason) {
    withoutTestTransaction(function () use ($setting, $reason): void {
        plansConfigured();
        spacesOfThePlans(2);
        $owner = User::factory()->withUserProfile()->create();
        $this->community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Private]);
        $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
        DB::table('communities')->update(['plan_key' => 'acorn']);
        spacesThere(1);
        if ($setting !== null) {
            // Without plans, the number of every community holds in the same way
            config()->set('plans', null);
            spacesThere(Constants::MAX_SPACES_PER_COMMUNITY - 1);
        }
        $before = $this->community->spaces()->count();
        // The second one names no group: both ways wait for each other
        $new = static fn (array $input): string => (string) app(CreatesSpaces::class)->create($owner->fresh(), Community::query()->findOrFail(test()->community->id), $input)->cuid;

        $answer = changesAtTheSameMoment(fn () => $new(oneMoreSpace()), function () use ($new): string {
            try {
                return $new(array_diff_key(oneMoreSpace(), ['space_group_cuid' => 0]));
            } catch (PlanRefusalException $e) {
                return (string) $e->getMetadata()['reason'];
            } catch (BusinessException $e) {
                return $e->getMessage();
            }
        }, '/from "communities" .* for no key update$/');

        expect($answer)->toBe($reason)->and($this->community->spaces()->count())->toBe($before + 1);
    });
})->with([
    'the number of the plan' => [null, 'limit_reached'],
    'the most of the platform, without plans' => ['without plans', 'A community can have at most '.Constants::MAX_SPACES_PER_COMMUNITY.' spaces'],
]);

test('a new space that waits for the end of a plan reads the plan of after it', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        spacesOfThePlans(1, 3);
        $owner = User::factory()->withUserProfile()->create();
        $this->community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Private]);
        $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
        DB::table('communities')->update(['plan_key' => 'birch']);
        spacesThere(1);

        $most = changesAtTheSameMoment(
            fn () => DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'acorn']),
            function () use ($owner): ?int {
                try {
                    app(CreatesSpaces::class)->create($owner->fresh(), Community::query()->findOrFail($this->community->id), oneMoreSpace());
                } catch (PlanRefusalException $e) {
                    return $e->getMetadata()['most'];
                }

                return null;
            },
            '/from "communities" .* for no key update$/',
        );

        expect($most)->toBe(1)->and($this->community->spaces()->count())->toBe(1);
    });
});

test('a space group that goes while the space waits is an error of the field, and no space comes', function () {
    withoutTestTransaction(function (): void {
        $owner = User::factory()->withUserProfile()->create();
        $this->community = Community::factory()->create(['owner_id' => $owner->id]);
        $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);

        $answer = changesAtTheSameMoment(function (): string {
            Community::query()->whereKey($this->community->id)->lock('for no key update')->first();
            $this->group->delete();

            return 'gone';
        }, function () use ($owner): string {
            try {
                return (string) app(CreatesSpaces::class)->create($owner->fresh(), Community::query()->findOrFail(test()->community->id), oneMoreSpace())->cuid;
            } catch (ValidationException $e) {
                return (string) json_encode($e->errors());
            }
        }, '/from "communities" .* for no key update$/');

        expect($answer)->toBe('{"space_group_cuid":["The space group does not exist in this community"]}')->and($this->community->spaces()->count())->toBe(0);
    });
});

test('the group of a new space stays until the space is there, named or not: it is read under a lock', function () {
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/ from "(communities|space_groups)" .* for (no key update|share|key share|update)$/', $query->sql, $match) === 1) {
            $locks[] = "{$match[1]} for {$match[2]}";
        }
    });
    foreach ([oneMoreSpace(), array_diff_key(oneMoreSpace(), ['space_group_cuid' => 0])] as $input) {
        $locks = [];
        app(CreatesSpaces::class)->create($this->c['owner'], $this->community, $input);

        expect($locks)->toBe(['communities for no key update', 'space_groups for key share']);
    }
});

/**
 * The page of the settings for this person, or a part of it that the page asks for again
 *
 * @return array<string, mixed>
 */
function spacesSettings(string $role, ?string $only = null): array
{
    app('auth')->forgetGuards();

    return test()->actingAs(User::query()->findOrFail(test()->c[$role]->id), 'web')
        ->get(route('communities.settings', ['communitySlug' => test()->community->slug]), [
            'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            ...$only === null ? [] : ['X-Inertia-Partial-Component' => 'Communities/Settings', 'X-Inertia-Partial-Data' => $only],
        ])->assertOk()->json('props');
}

test('the settings say it before a press, to the people who add spaces', function () {
    spacesThere(2);

    foreach (['owner', 'admin'] as $role) {
        expect(spacesSettings($role)['closed_gates']['spaces'])->toBe(['message' => 'All 2 spaces are in use. They stay as they are. For one more, you need a larger plan.', 'plan_url' => $this->url], $role);
    }
    expect(spacesSettings('moderator')['closed_gates'])->toBe(['spaces' => ['message' => NO_MORE_SPACES]]);
    // The reload after a deleted space asks for it by its name
    $this->community->spaces()->firstOrFail()->delete();
    expect(spacesSettings('moderator', 'spaceGroups,closed_gates'))->toHaveKey('closed_gates', null)
        ->and(spacesSettings('owner', 'spaceGroups,closed_gates')['closed_gates'])->not->toHaveKey('spaces')
        ->and(spacesSettings('owner', 'spaceGroups'))->not->toHaveKey('closed_gates');

    // A moderator who opens the settings for the members and adds no space
    spacesThere(2);
    $this->community->update(['moderator_permissions' => ['manage_spaces' => false, 'manage_members' => true]]);
    expect(spacesSettings('moderator')['closed_gates'] ?? [])->not->toHaveKey('spaces');
    // No plan limits a personal community
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    expect(spacesSettings('owner'))->not->toHaveKey('closed_gates');
});

test('the home says that the plan has no space before a press, to the people who could make the first one', function () {
    spacesOfThePlans(0, 3, 5, null);
    $home = function (string $role): array {
        app('auth')->forgetGuards();

        return $this->actingAs(User::query()->findOrFail($this->c[$role]->id), 'web')
            ->get(route('communities.show', ['communitySlug' => $this->community->slug]), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertOk()->json('props');
    };

    expect($home('owner')['nextStep'])->toBe('first_space')
        ->and($home('owner')['closed_gates'])->toBe(['spaces' => ['message' => "New spaces are in the plan \u{2068}Birch\u{2069}.", 'plan_url' => $this->url]])
        ->and($home('moderator')['closed_gates'])->toBe(['spaces' => ['message' => NO_MORE_SPACES]])
        ->and($home('member'))->not->toHaveKey('closed_gates');
    spacesOfThePlans(1, 3, 5, null);
    expect($home('owner')['closed_gates'])->toBeNull();

    // A community that has a space reads the words where it adds one: its home says nothing, and does not count its spaces
    $space = Space::factory()->create(['community_id' => $this->community->id]);
    $counts = [];
    DB::listen(static function (QueryExecuted $query) use (&$counts): void {
        if (preg_match('/^select count\(\*\) as "aggregate" from "spaces"/', $query->sql) === 1) {
            $counts[] = $query->sql;
        }
    });
    foreach (['owner', 'moderator'] as $role) {
        expect($home($role)['nextStep'])->not->toBe('first_space')->and($home($role)['closed_gates'])->toBeNull();
    }
    expect($counts)->toBe([]);
    expect(value(PlanGate::closed($this->community->fresh(), $this->c['owner'], KnowiiPlanGate::Spaces)['closed_gates']))->toHaveKey('spaces')->and($counts)->toHaveCount(1);
    $space->delete();

    // A member opens this page all the time, and a plan asks the database nothing more for them
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });
    $home('member');
    [$withPlans, $queries] = [$queries, 0];
    config()->set('plans', null);
    $home('member');
    expect($withPlans)->toBe($queries);
});
