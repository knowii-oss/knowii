<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\User;
use App\Support\OwnedCommunities;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
 * ADR 0077: one account owns at most COMMUNITY_MAX_OWNED shared communities (10 by default, 0 for no limit). Personal
 * communities do not count, and the administrators of the instance (COMMUNITY_RESERVED_NAMES_OWNERS) have no limit.
 */

const OCL_MESSAGE = 'You own 10 communities, which is the most that one account can own here.';

beforeEach(function () {
    Event::fake([CommunityMembersChanged::class]);
    Mail::fake();
    config(['communities.max_owned' => 10]);
});

function oclOwn(User $user, int $count, KnowiiCommunityVisibility $visibility = KnowiiCommunityVisibility::Private): void
{
    Community::factory()->count($count)->create(['owner_id' => $user->id, 'visibility' => $visibility]);
}

/**
 * @return TestResponse<JsonResponse>
 */
function oclCreate(User $user, string $name, string $visibility = 'private'): TestResponse
{
    $response = test()->actingAs($user)->postJson(ApiRoutes::path(ApiRoutes::COMMUNITIES), ['name' => $name, 'visibility' => $visibility]);
    app('auth')->forgetGuards();

    return $response;
}

test('the 11th shared community is refused with the words of the limit; a personal one is still created', function () {
    $user = User::factory()->withUserProfile()->create();
    oclOwn($user, 9);
    oclOwn($user, 3, KnowiiCommunityVisibility::Personal);

    oclCreate($user, 'The tenth one')->assertCreated();
    oclCreate($user, 'The eleventh one')->assertStatus(400)->assertJsonPath('errors.visibility.0', OCL_MESSAGE);
    oclCreate($user, 'A public one', 'public')->assertStatus(400);
    oclCreate($user, 'My notes', 'personal')->assertCreated();

    expect($user->ownedCommunities()->where('visibility', '!=', 'personal')->count())->toBe(10);
});

test('an administrator of the instance has no limit', function () {
    $admin = User::factory()->withUserProfile()->create(['email' => 'root@example.com']);
    config(['communities.reserved_names_owners' => ['root@example.com']]);
    oclOwn($admin, 10);

    oclCreate($admin, 'The eleventh one')->assertCreated();
});

test('the setting 0 means no limit, and another number is the limit', function () {
    $user = User::factory()->withUserProfile()->create();
    oclOwn($user, 12);

    config(['communities.max_owned' => 0]);
    oclCreate($user, 'The thirteenth one')->assertCreated();

    config(['communities.max_owned' => 1]);
    oclCreate($user, 'One too many')->assertStatus(400)->assertJsonPath('errors.visibility.0', 'You own 1 community, which is the most that one account can own here.');
});

test('a community transferred out frees a place; one transferred in to an account at the limit is refused', function () {
    $c = communityWithMembers();
    oclOwn($c['admin'], 10);

    $this->actingAs($c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid]), ['member' => $c['admin']->cuid, 'password' => 'password'])
        ->assertStatus(422)
        // How many communities a person owns is a fact about their account
        ->assertJsonPath('message', 'This member cannot own a community at the moment. Choose another new owner');
    expect($c['community']->refresh()->owner_id)->toBe($c['owner']->id);

    // One of the ten goes to another admin: the place is free
    $other = $c['admin']->ownedCommunities()->firstOrFail();
    $member = User::factory()->withUserProfile()->create();
    $other->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Admin]);
    givesCommunity($c['admin'], $other, $member);

    $yes = transferAsked($c['owner'], $c['community'], $c['admin']);
    // They fill the place again before the answer: the yes counts too, and says why to the person whose account it is
    $last = Community::factory()->create(['owner_id' => $c['admin']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    expect($yes)->toThrow(BusinessException::class, 'You own 10 communities, which is the most that one account can own here. You can say yes when you own fewer.')
        ->and($c['community']->refresh()->owner_id)->toBe($c['owner']->id);

    // The question is still open
    $last->delete();
    $yes();
    expect($c['community']->refresh()->owner_id)->toBe($c['admin']->id);
});

test('the dashboard gives the words of the limit to the create dialog, and nothing below the limit', function () {
    $user = User::factory()->withUserProfile()->create();
    oclOwn($user, 9);

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('sharedCommunityLimit', null));

    oclOwn($user, 1);
    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('sharedCommunityLimit', OCL_MESSAGE));
});

/**
 * The limit that the configuration file gives for a value of COMMUNITY_MAX_OWNED; null: the variable is not set
 */
function oclLimitFor(?string $value): int
{
    $name = 'COMMUNITY_MAX_OWNED';
    $before = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
    try {
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }
        /** @var array{max_owned: mixed} $file */
        $file = require base_path('config/communities.php');
        config(['communities.max_owned' => $file['max_owned']]);

        return OwnedCommunities::max();
    } finally {
        [$server, $env, $put] = $before;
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

test('only an explicit 0 means no limit: an unset, empty or wrong value gives the default 10', function () {
    expect(oclLimitFor(null))->toBe(10)
        ->and(oclLimitFor(''))->toBe(10)
        ->and(oclLimitFor('abc'))->toBe(10)
        ->and(oclLimitFor('-3'))->toBe(10)
        ->and(oclLimitFor('0'))->toBe(0)
        ->and(oclLimitFor('3'))->toBe(3);
});

/**
 * The queries that lock the row of this account in `users` while the callback runs
 *
 * @return list<string>
 */
function oclUserLocks(User $user, Closure $callback): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks, $user): void {
        // A lock of several rows has their numbers in the statement and not in the bindings
        $ids = preg_match('/"id" in \(([\d, ]+)\)/', $query->sql, $found) === 1 ? array_map(intval(...), explode(',', $found[1])) : $query->bindings;
        if (str_contains($query->sql, 'from "users"') && preg_match('/ for (no key )?update$/', $query->sql) === 1 && in_array($user->id, $ids, true)) {
            $locks[] = $query->sql;
        }
    });
    $callback();

    return $locks;
}

test('a create of a shared community and a transfer lock the row of the account that they count', function () {
    $user = User::factory()->withUserProfile()->create();
    expect(oclUserLocks($user, fn () => oclCreate($user, 'A shared one')->assertCreated()))->not->toBeEmpty();

    $c = communityWithMembers();
    expect(oclUserLocks($c['admin'], transferAsked($c['owner'], $c['community'], $c['admin'])))->not->toBeEmpty();
});
