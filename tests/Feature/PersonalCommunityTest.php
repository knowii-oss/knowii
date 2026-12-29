<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityVisibility;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\MemberTag;
use App\Models\User;
use Illuminate\Testing\TestResponse;

// A personal community is for one person, always (ADR 0033, ADR 0035): the pages offer nothing about members, and the
// server refuses the settings that need a second person (#1575)

beforeEach(function () {
    $this->owner = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $this->personal = $this->owner->ownedCommunities()->firstOrFail();
    $this->shared = communityWithMembers();
});

// The rights that are about other people
const RIGHTS_ABOUT_OTHERS = [
    'canManageModeratorPermissions', 'canManageInviteLinks', 'canManageOnboarding', 'canTransferOwnership',
    'canAddCommunityMembers', 'canUpdateCommunityMembers', 'canRemoveCommunityMembers',
    'canManageAccessGroups', 'canManageAccessGroupMembers', 'canViewAccessGroups',
    'canManageMemberTags', 'canAssignMemberTags', 'canViewMemberTags', 'canManageEntitlementRules',
];

function writeToCommunity(User $user, Community $community, string $method, string $route, array $body): TestResponse
{
    return test()->actingAs($user)->json($method, ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]), $body);
}

test('the pages of a personal community offer its owner nothing about other people, and everything about the place', function (string $route) {
    // The instance has the rules: the answer is "no" because of the community
    entConfigure([$this->personal->slug]);
    $this->actingAs($this->owner)->get(route($route, ['communitySlug' => $this->personal->slug]))->assertOk()
        ->assertInertia(function ($page) {
            foreach (RIGHTS_ABOUT_OTHERS as $right) {
                $page->where('permissions.'.$right, false);
            }
            $page->where('permissions.canManageCommunity', true)
                ->where('permissions.canManageSpaces', true)
                ->where('permissions.canUpdateCommunity', true)
                ->where('permissions.canDeleteCommunity', true)
                ->where('permissions.canViewStorage', true);
        });
})->with(['the home' => 'communities.show', 'the details' => 'communities.about', 'the settings' => 'communities.settings']);

test('the owner of a shared community keeps these rights', function () {
    $this->actingAs($this->shared['owner'])->get(route('communities.settings', ['communitySlug' => $this->shared['community']->slug]))->assertOk()
        ->assertInertia(function ($page) {
            foreach (array_diff(RIGHTS_ABOUT_OTHERS, ['canManageEntitlementRules']) as $right) {
                $page->where('permissions.'.$right, true);
            }
        });
});

// The writes that need a second person, with a good body
dataset('writes about other people', [
    'the moderator rights' => ['PATCH', ApiRoutes::COMMUNITY_MODERATOR_PERMISSIONS, ['pin_posts' => false], 'A personal community has no moderators'],
    'the direct messages' => ['PATCH', ApiRoutes::COMMUNITY, ['name' => 'My notes', 'direct_messages_enabled' => false], 'A personal community has no direct messages'],
    'a new access group' => ['POST', ApiRoutes::COMMUNITY_ACCESS_GROUPS, ['name' => 'Paid members'], 'A personal community has no access groups'],
    'a new member tag' => ['POST', ApiRoutes::COMMUNITY_MEMBER_TAGS, ['name' => 'Founder'], 'A personal community has no member tags'],
]);

test('the server refuses a setting about other people in a personal community, and writes nothing', function (string $method, string $route, array $body, string $message) {
    $before = $this->personal->fresh()?->getAttributes();

    writeToCommunity($this->owner, $this->personal, $method, $route, $body)->assertStatus(400)->assertJsonPath('errors.community.0', $message);

    expect($this->personal->fresh()?->getAttributes())->toBe($before)
        ->and(AccessGroup::query()->count())->toBe(0)
        ->and(MemberTag::query()->count())->toBe(0);
})->with('writes about other people');

test('a person without the right gets the refusal of the right, and learns nothing about the community', function (string $method, string $route, array $body) {
    writeToCommunity($this->shared['owner'], $this->personal, $method, $route, $body)->assertForbidden();
})->with('writes about other people');

test('a shared community takes the same writes', function (string $method, string $route, array $body) {
    expect(writeToCommunity($this->shared['owner'], $this->shared['community'], $method, $route, $body)->isSuccessful())->toBeTrue();
})->with('writes about other people');

test('the name and the description of a personal community change without the direct messages', function () {
    writeToCommunity($this->owner, $this->personal, 'PATCH', ApiRoutes::COMMUNITY, ['name' => 'My notes', 'description' => 'What I learn'])->assertOk();

    expect($this->personal->fresh()?->only(['name', 'description']))->toBe(['name' => 'My notes', 'description' => 'What I learn']);
});

test('a personal community has no page to invite people from a file', function () {
    $page = route('invitation-imports.index', ['communitySlug' => $this->personal->slug]);
    $this->actingAs($this->owner)->get($page)->assertNotFound();
    $this->actingAs($this->shared['owner'])->get($page)->assertForbidden();
    $this->actingAs($this->shared['owner'])->get(route('invitation-imports.index', ['communitySlug' => $this->shared['community']->slug]))->assertOk();
});

test('the messages page of a personal community offers no new conversation', function () {
    $this->actingAs($this->owner)->get(route('messages.index', ['communitySlug' => $this->personal->slug]))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Messages/Index')->where('permissions.canStart', false));
    $this->actingAs($this->shared['owner'])->get(route('messages.index', ['communitySlug' => $this->shared['community']->slug]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.canStart', true)->has('community.member_count'));

    $this->shared['community']->update(['direct_messages_enabled' => false]);
    $this->actingAs($this->shared['owner'])->get(route('messages.index', ['communitySlug' => $this->shared['community']->slug]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.canStart', false));
});

test('the member list of a personal community has no way to manage members: its settings have no such part', function () {
    $this->actingAs($this->owner)->get(route('members.index', ['communitySlug' => $this->personal->slug]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('canManageMembers', false));
});

test('a new account gets one personal community with its name, and no description that repeats it', function (string $name, string $expected) {
    signUpThroughLink(['name' => $name, 'email' => 'new.person@example.com', 'password' => 'a-Long-Password-9!'])->assertSessionHasNoErrors();

    $communities = User::query()->where('email', 'new.person@example.com')->firstOrFail()->ownedCommunities()->get();
    expect($communities)->toHaveCount(1)
        ->and($communities->first()?->name)->toBe($expected)
        ->and($communities->first()?->description)->toBeNull()
        ->and($communities->first()?->visibility)->toBe(KnowiiCommunityVisibility::Personal);
})->with([
    'a name' => ['Nina Newcomer', "Nina Newcomer's place"],
    'a name that ends with s' => ['Jonas Peters', "Jonas Peters' place"],
]);
