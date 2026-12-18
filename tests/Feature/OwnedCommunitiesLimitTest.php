<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Models\Community;
use App\Models\User;
use Illuminate\Http\JsonResponse;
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
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid]), ['member' => $c['admin']->cuid, 'password' => 'password'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'This member owns 10 communities, which is the most that one account can own here.');
    expect($c['community']->refresh()->owner_id)->toBe($c['owner']->id);

    // One of the ten goes to another admin: the place is free
    $other = $c['admin']->ownedCommunities()->firstOrFail();
    $member = User::factory()->withUserProfile()->create();
    $other->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Admin]);
    app('auth')->forgetGuards();
    $this->actingAs(User::query()->findOrFail($c['admin']->id))
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $other->cuid]), ['member' => $member->cuid, 'password' => 'password'])
        ->assertOk();

    app('auth')->forgetGuards();
    $this->actingAs(User::query()->findOrFail($c['owner']->id))
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid]), ['member' => $c['admin']->cuid, 'password' => 'password'])
        ->assertOk();
    expect($c['community']->refresh()->owner_id)->toBe($c['admin']->id);
});

test('the dashboard gives the words of the limit to the create dialog, and nothing below the limit', function () {
    $user = User::factory()->withUserProfile()->create();
    oclOwn($user, 9);

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('sharedCommunityLimit', null));

    oclOwn($user, 1);
    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('sharedCommunityLimit', OCL_MESSAGE));
});
