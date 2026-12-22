<?php

use App\Actions\Communities\UpdateOnboarding;
use App\ApiRoutes;
use App\Contracts\Communities\UpdatesOnboarding;
use App\Enums\KnowiiApiResponseType;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The setting "New members" of a community (#1398, ADR 0083): the access groups that every new member gets (the mark
 * `for_new_members`) and the landing space. Nothing here changes at a join yet.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->spaceGroup = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $this->welcome = Space::factory()->inGroup($this->spaceGroup)->create(['name' => 'Welcome', 'type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->free = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Free tier']);
    $this->paid = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
});

function onbAccessGroupsPath(Community $community): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUPS, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);
}

function onbRulesPath(Community $community, AccessGroup $group): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUP_RULES, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_ACCESS_GROUP => $group->cuid]);
}

function onbPath(Community|string $community): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_ONBOARDING, [ApiRoutes::PARAM_COMMUNITY => $community instanceof Community ? $community->cuid : $community]);
}

/**
 * @param  list<string>  $groups
 */
function onbBody(array $groups, ?string $space): array
{
    return ['access_groups' => $groups, 'landing_space' => $space];
}

/**
 * The marked groups of a community by name, and the cuid of its landing space
 *
 * @return array{groups: list<string>, space: string|null}
 */
function onbStored(Community $community): array
{
    $community = $community->fresh();
    /** @var list<string> $groups */
    $groups = AccessGroup::query()->where('community_id', $community->id)->where('for_new_members', true)->orderBy('name')->pluck('name')->all();

    return ['groups' => $groups, 'space' => $community->landingSpace?->cuid];
}

function onbAssertField(TestResponse $response, string $field): void
{
    $response->assertStatus(400)->assertJsonPath('type', KnowiiApiResponseType::ValidationIssue->value);
    expect(array_keys($response->json('errors')))->toBe([$field]);
}

// ---------------------------------------------------------------------------------------------------------------------
// The data
// ---------------------------------------------------------------------------------------------------------------------

test('a group is not for every new member by default, and a community has no landing space (#1398)', function () {
    expect($this->free->fresh()->for_new_members)->toBeFalse()
        ->and($this->c['community']->fresh()->landing_space_id)->toBeNull();
});

test('the access groups carry the mark in the list and in the answer of a create (#1398)', function () {
    $this->free->update(['for_new_members' => true]);

    $list = $this->actingAs($this->c['owner'])->getJson(onbAccessGroupsPath($this->c['community']))->assertOk()->json('data');
    $marks = array_column($list, 'for_new_members', 'name');

    expect($marks)->toBe(['Free tier' => true, 'Paid members' => false]);

    $this->actingAs($this->c['owner'])
        ->postJson(onbAccessGroupsPath($this->c['community']), ['name' => 'Course buyers'])
        ->assertCreated()
        ->assertJsonPath('data.for_new_members', false);
});

test('the update of an access group does not take the mark: the setting of new members is its one writer (#1398, design 7.8)', function () {
    $this->actingAs($this->c['owner'])
        ->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUP, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_ACCESS_GROUP => $this->free->cuid]), ['name' => 'Free plan', 'for_new_members' => true])
        ->assertOk()
        ->assertJsonPath('data.name', 'Free plan')
        ->assertJsonPath('data.for_new_members', false);

    expect($this->free->fresh()->for_new_members)->toBeFalse();
});

test('a partial index holds the communities that chose a landing space (#1398)', function () {
    $definition = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'communities' AND indexname = 'communities_landing_space_id_index'");

    expect($definition)->not->toBeNull()
        ->and($definition->indexdef)->toContain('(landing_space_id)')
        ->and($definition->indexdef)->toContain('WHERE (landing_space_id IS NOT NULL)');
});

test('the delete of the landing space empties the setting (#1398)', function () {
    $this->c['community']->update(['landing_space_id' => $this->welcome->id]);

    $this->actingAs($this->c['owner'])
        ->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->welcome->cuid]))
        ->assertNoContent();

    expect($this->c['community']->fresh()->landing_space_id)->toBeNull();
});

test('the delete of a marked group takes it out of the setting, and the stored setting sent back answers 200 (#1398)', function () {
    $community = $this->c['community'];
    $this->free->update(['for_new_members' => true]);
    $this->paid->update(['for_new_members' => true]);

    $this->actingAs($this->c['owner'])
        ->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUP, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_ACCESS_GROUP => $this->free->cuid]))
        ->assertNoContent();

    $stored = $this->actingAs($this->c['owner'])->getJson(onbPath($community))->assertOk()->json('data');
    expect(array_column($stored['access_groups'], 'cuid'))->toBe([$this->paid->cuid]);

    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson(onbPath($community), onbBody(array_column($stored['access_groups'], 'cuid'), null))->assertOk();
    expect(onbStored($community)['groups'])->toBe(['Paid members']);
});

test('a community with a landing space and a marked group can be deleted (#1398)', function () {
    $community = $this->c['community'];
    $community->update(['landing_space_id' => $this->welcome->id]);
    $this->free->update(['for_new_members' => true]);

    $this->actingAs($this->c['owner'])
        ->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]), ['name' => $community->name])
        ->assertNoContent();

    expect(Community::query()->whereKey($community->id)->exists())->toBeFalse()
        ->and(AccessGroup::query()->whereKey($this->free->id)->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// Read and replace the setting
// ---------------------------------------------------------------------------------------------------------------------

test('the owner and the admins read the empty setting of a community (#1398)', function (string $role) {
    $this->actingAs($this->c[$role])
        ->getJson(onbPath($this->c['community']))
        ->assertOk()
        ->assertJsonPath('data.access_groups', [])
        ->assertJsonPath('data.landing_space', null);
})->with(['owner', 'admin']);

test('nobody else reads or changes the setting, not even a moderator with every right (#1398)', function (string $role) {
    $community = $this->c['community'];
    $community->update(['moderator_permissions' => array_map(fn () => true, KnowiiModeratorPermission::defaults())]);

    $this->actingAs($this->c[$role])->getJson(onbPath($community))->assertForbidden();
    $this->actingAs($this->c[$role])->putJson(onbPath($community), onbBody([$this->free->cuid], $this->welcome->cuid))->assertForbidden();

    expect(onbStored($community))->toBe(['groups' => [], 'space' => null]);
})->with(['moderator', 'member', 'outsider']);

test('a visitor gets 401 and an unknown community 404 (#1398)', function () {
    $this->getJson(onbPath($this->c['community']))->assertUnauthorized();
    $this->putJson(onbPath($this->c['community']), onbBody([], null))->assertUnauthorized();

    $this->actingAs($this->c['owner'])->getJson(onbPath('nocommunityhasthiscuid000'))->assertNotFound();
    $this->actingAs($this->c['owner'])->putJson(onbPath('nocommunityhasthiscuid000'), onbBody([], null))->assertNotFound();
});

test('the settings page tells the owner and the admins that they may change the setting, and not a moderator (#1398)', function (string $role, bool $allowed) {
    $this->c['community']->update(['moderator_permissions' => array_map(static fn (): bool => true, KnowiiModeratorPermission::defaults())]);

    $this->actingAs($this->c[$role])
        ->get(route('communities.settings', ['communitySlug' => $this->c['community']->slug]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Communities/Settings')
            ->where('permissions.canManageOnboarding', $allowed));
})->with([['owner', true], ['admin', true], ['moderator', false]]);

test('the settings page of a personal community offers no setting of new members (#1398)', function () {
    $this->c['community']->update(['visibility' => KnowiiCommunityVisibility::Personal]);

    $this->actingAs($this->c['owner'])
        ->get(route('communities.settings', ['communitySlug' => $this->c['community']->slug]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('permissions.canManageOnboarding', false));
});

test('the PUT replaces the marked groups and the landing space, and answers the setting (#1398)', function (string $role) {
    $community = $this->c['community'];
    $groupsSpace = Space::factory()->inGroup($this->spaceGroup)->create(['name' => 'Paid lounge', 'type' => KnowiiSpaceType::Chat, 'visibility' => KnowiiSpaceVisibility::Groups]);

    $this->actingAs($this->c[$role])
        ->putJson(onbPath($community), onbBody([$this->paid->cuid, $this->free->cuid, $this->free->cuid], $groupsSpace->cuid))
        ->assertOk()
        ->assertJsonPath('data.access_groups', [
            ['cuid' => $this->free->cuid, 'name' => 'Free tier', 'fed_by_rule' => false],
            ['cuid' => $this->paid->cuid, 'name' => 'Paid members', 'fed_by_rule' => false],
        ])
        ->assertJsonPath('data.landing_space', ['cuid' => $groupsSpace->cuid, 'name' => 'Paid lounge', 'slug' => $groupsSpace->slug, 'type' => 'chat', 'visibility' => 'groups']);
    expect(onbStored($community))->toBe(['groups' => ['Free tier', 'Paid members'], 'space' => $groupsSpace->cuid]);

    $this->actingAs($this->c[$role])
        ->putJson(onbPath($community), onbBody([$this->free->cuid], null))
        ->assertOk()
        ->assertJsonPath('data.access_groups.0.cuid', $this->free->cuid)
        ->assertJsonCount(1, 'data.access_groups')
        ->assertJsonPath('data.landing_space', null);
    expect(onbStored($community))->toBe(['groups' => ['Free tier'], 'space' => null]);

    $this->actingAs($this->c[$role])->getJson(onbPath($community))->assertOk()->assertJsonCount(1, 'data.access_groups');
})->with(['owner', 'admin']);

test('the PUT changes no group of another community (#1398)', function () {
    $other = communityWithMembers();
    $otherGroup = AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Free tier', 'for_new_members' => true]);

    $this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), onbBody([], null))->assertOk();

    expect($otherGroup->fresh()->for_new_members)->toBeTrue();
});

test('the PUT refuses a body of the wrong shape, and writes nothing (#1398)', function (Closure $body) {
    $response = $this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), $body($this));

    $response->assertStatus(400)->assertJsonPath('type', KnowiiApiResponseType::ValidationIssue->value);
    expect(onbStored($this->c['community']))->toBe(['groups' => [], 'space' => null]);
})->with([
    'no field' => [fn () => []],
    'no landing space' => [fn ($t) => ['access_groups' => [$t->free->cuid]]],
    'no access groups' => [fn ($t) => ['landing_space' => $t->welcome->cuid]],
    'groups not a list' => [fn ($t) => ['access_groups' => $t->free->cuid, 'landing_space' => null]],
    'a group not a string' => [fn ($t) => ['access_groups' => [42], 'landing_space' => null]],
    'a space not a string' => [fn ($t) => ['access_groups' => [], 'landing_space' => 42]],
    'more than 100 items' => [fn ($t) => ['access_groups' => array_fill(0, 101, $t->free->cuid), 'landing_space' => null]],
]);

test('the PUT refuses a personal community, on the field community (#1398)', function () {
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);

    $this->actingAs($this->c['owner'])->getJson(onbPath($personal))->assertOk()->assertJsonPath('data.access_groups', []);
    onbAssertField($this->actingAs($this->c['owner'])->putJson(onbPath($personal), onbBody([], null)), 'community');
});

test('the PUT refuses a group that is not of the community, at its place in the list (#1398)', function () {
    $other = communityWithMembers();
    $otherGroup = AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Other']);

    onbAssertField($this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), onbBody([$this->free->cuid, 'nogrouphasthiscuid000000'], null)), 'access_groups.1');
    onbAssertField($this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), onbBody([$otherGroup->cuid], null)), 'access_groups.0');

    expect(onbStored($this->c['community']))->toBe(['groups' => [], 'space' => null]);
});

test('the PUT refuses a group that an entitlement rule feeds, with the feature on or off (#1398)', function (bool $feature) {
    if ($feature) {
        entConfigure([$this->c['community']->slug]);
    }
    $this->paid->rules()->create(['entitlement_key' => 'example.paid']);

    $response = $this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), onbBody([$this->free->cuid, $this->paid->cuid], null));

    onbAssertField($response, 'access_groups.1');
    expect($response->json('errors')['access_groups.1'][0])->toBe('A group that an entitlement rule feeds cannot go to every new member')
        ->and(onbStored($this->c['community']))->toBe(['groups' => [], 'space' => null]);
})->with(['the feature on' => true, 'the feature off' => false]);

test('the PUT refuses a space that is not of the community, or a link space (#1398)', function (string $which) {
    $other = communityWithMembers();
    $space = match ($which) {
        'unknown' => 'nospacehasthiscuid000000',
        'another community' => Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create()->cuid,
        'a link space' => Space::factory()->inGroup($this->spaceGroup)->create(['type' => KnowiiSpaceType::Link, 'url' => 'https://example.com/'])->cuid,
    };

    onbAssertField($this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), onbBody([$this->free->cuid], $space)), 'landing_space');
    expect(onbStored($this->c['community']))->toBe(['groups' => [], 'space' => null]);
})->with(['unknown', 'another community', 'a link space']);

test('the refusals come in their order (#1398)', function () {
    $community = $this->c['community'];
    $link = Space::factory()->inGroup($this->spaceGroup)->create(['type' => KnowiiSpaceType::Link, 'url' => 'https://example.com/']);
    $this->paid->rules()->create(['entitlement_key' => 'example.paid']);
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);

    // The right before the shape
    $this->actingAs($this->c['moderator'])->putJson(onbPath($community), [])->assertForbidden();
    // The shape before the token
    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson(onbPath($community), ['access_groups' => 'not a list', 'landing_space' => null])->assertStatus(400);
    // The token before the groups
    $this->putJson(onbPath($community), onbBody(['nogrouphasthiscuid000000'], null))->assertForbidden();
    // The personal community before the groups and the space
    Sanctum::actingAs($this->c['owner'], ['communities:write', 'groups:write']);
    onbAssertField($this->putJson(onbPath($personal), onbBody(['nogrouphasthiscuid000000'], 'nospacehasthiscuid000000')), 'community');
    // The groups before the space
    onbAssertField($this->putJson(onbPath($community), onbBody([$this->paid->cuid], $link->cuid)), 'access_groups.0');
});

test('a token needs groups:write only when the marked groups change (#1398, ADR 0022)', function () {
    $community = $this->c['community'];
    $this->free->update(['for_new_members' => true]);
    $this->paid->update(['for_new_members' => true]);

    Sanctum::actingAs($this->c['owner'], ['communities:read']);
    $this->getJson(onbPath($community))->assertOk()->assertJsonCount(2, 'data.access_groups');
    $this->putJson(onbPath($community), onbBody([$this->free->cuid, $this->paid->cuid], null))->assertForbidden();

    // The same groups, in another order and with a duplicate, and another space: no groups:write needed
    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson(onbPath($community), onbBody([$this->paid->cuid, $this->free->cuid, $this->paid->cuid], $this->welcome->cuid))->assertOk();
    expect(onbStored($community))->toBe(['groups' => ['Free tier', 'Paid members'], 'space' => $this->welcome->cuid]);

    $this->putJson(onbPath($community), onbBody([$this->free->cuid], $this->welcome->cuid))
        ->assertForbidden()
        ->assertJsonPath('message', 'You cannot give access groups');
    expect(onbStored($community)['groups'])->toBe(['Free tier', 'Paid members']);

    Sanctum::actingAs($this->c['owner'], ['communities:write', 'groups:write']);
    $this->putJson(onbPath($community), onbBody([$this->free->cuid], $this->welcome->cuid))->assertOk();
    expect(onbStored($community)['groups'])->toBe(['Free tier']);
});

test('the setting compares access groups by their cuid, and takes only well-formed cuids (#1398)', function () {
    $community = $this->c['community'];
    $this->free->update(['for_new_members' => true]);
    $this->paid->update(['for_new_members' => true]);
    Sanctum::actingAs($this->c['owner'], ['communities:write']);

    // Anything but a cuid is refused by the shape of the body, before the right of the token
    foreach ([(string) $this->paid->id, strtoupper($this->paid->cuid), $this->paid->cuid.'-x', '9'.$this->paid->cuid] as $item) {
        $response = $this->putJson(onbPath($community), onbBody([$this->free->cuid, $this->paid->cuid, $item], null));
        onbAssertField($response, 'access_groups.2');
        expect($response->json('errors')['access_groups.2'][0])->toBe(UpdateOnboarding::NOT_A_CUID);
    }
    onbAssertField($this->putJson(onbPath($community), onbBody([], 'A-SPACE')), 'landing_space');

    // A well-formed cuid that is not a marked group changes the list: the token needs groups:write
    $this->putJson(onbPath($community), onbBody([$this->free->cuid, $this->paid->cuid, 'nogrouphasthiscuid000000'], null))->assertForbidden();
    // The same cuids, in another order and twice: the list does not change
    $this->putJson(onbPath($community), onbBody([$this->paid->cuid, $this->free->cuid, $this->free->cuid], null))->assertOk();
    expect(onbStored($community)['groups'])->toBe(['Free tier', 'Paid members']);
});

test('a PUT that names the setting it read is refused when another person changed it since: 409 with the stored setting (#1824)', function (Closure $change) {
    $community = $this->c['community'];
    $this->free->update(['for_new_members' => true]);
    $community->update(['landing_space_id' => $this->welcome->id]);
    $expected = onbBody([$this->free->cuid], $this->welcome->cuid);
    $change($this);
    $stored = onbStored($community);
    $setting = $this->actingAs($this->c['admin'])->getJson(onbPath($community))->json('data');
    Event::fake([AccessGroupsChanged::class]);

    $this->actingAs($this->c['owner'])
        ->putJson(onbPath($community), [...onbBody([$this->free->cuid, $this->paid->cuid], $this->welcome->cuid), 'expected' => $expected])
        ->assertConflict()
        ->assertJsonPath('message', UpdateOnboarding::CHANGED_MEANWHILE)
        ->assertJsonPath('data', $setting);

    // Nothing was saved, and no page loads again
    expect(onbStored($community))->toBe($stored);
    Event::assertNotDispatched(AccessGroupsChanged::class);
})->with([
    'another group' => [fn ($t) => $t->paid->update(['for_new_members' => true])],
    'a group less' => [fn ($t) => $t->free->update(['for_new_members' => false])],
    'a deleted group' => [fn ($t) => $t->free->delete()],
    'no landing space' => [fn ($t) => $t->c['community']->update(['landing_space_id' => null])],
    'another landing space' => [fn ($t) => $t->c['community']->update(['landing_space_id' => Space::factory()->inGroup($t->spaceGroup)->create(['type' => KnowiiSpaceType::Chat])->id])],
]);

test('a PUT that names the stored setting is saved, whatever the order of its groups (#1824)', function () {
    $community = $this->c['community'];
    // The empty setting
    $this->actingAs($this->c['owner'])
        ->putJson(onbPath($community), [...onbBody([$this->free->cuid, $this->paid->cuid], $this->welcome->cuid), 'expected' => onbBody([], null)])
        ->assertOk();

    $this->actingAs($this->c['owner'])
        ->putJson(onbPath($community), [...onbBody([$this->free->cuid], null), 'expected' => onbBody([$this->paid->cuid, $this->free->cuid, $this->paid->cuid], $this->welcome->cuid)])
        ->assertOk()
        ->assertJsonPath('data.landing_space', null);
    expect(onbStored($community))->toBe(['groups' => ['Free tier'], 'space' => null]);

    // Without it, the request replaces what is stored
    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->paid->cuid], null))->assertOk();
    expect(onbStored($community)['groups'])->toBe(['Paid members']);
});

test('the setting that a PUT read has the shape of the setting (#1824)', function (Closure $expected, string $field) {
    $response = $this->actingAs($this->c['owner'])->putJson(onbPath($this->c['community']), [...onbBody([$this->free->cuid], null), 'expected' => $expected($this)]);

    // A value that is no setting also misses its two fields
    $response->assertStatus(400)->assertJsonPath('type', KnowiiApiResponseType::ValidationIssue->value);
    expect(array_keys($response->json('errors'))[0])->toBe($field)
        ->and(onbStored($this->c['community'])['groups'])->toBe([]);
})->with([
    'null' => [fn () => null, 'expected'],
    'a string' => [fn () => 'the setting', 'expected'],
    'another field' => [fn () => [...onbBody([], null), 'name' => 'x'], 'expected'],
    'no access groups' => [fn () => ['landing_space' => null], 'expected.access_groups'],
    'no landing space' => [fn () => ['access_groups' => []], 'expected.landing_space'],
    'an id as a group' => [fn ($t) => onbBody([(string) $t->free->id], null), 'expected.access_groups.0'],
    'more than 100 groups' => [fn ($t) => onbBody(array_fill(0, 101, $t->free->cuid), null), 'expected.access_groups'],
    'a space that is not a cuid' => [fn () => onbBody([], 'A-SPACE'), 'expected.landing_space'],
]);

test('the order of the refusals with the setting that the request read: the right, the shape, the token, the 409, then the rest (#1824)', function () {
    $community = $this->c['community'];
    $this->free->update(['for_new_members' => true]);
    $old = ['expected' => onbBody([], null)];

    $this->actingAs($this->c['moderator'])->putJson(onbPath($community), [...onbBody([], null), ...$old])->assertForbidden();
    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson(onbPath($community), ['access_groups' => 'not a list', 'landing_space' => null, ...$old])->assertStatus(400);
    // This token cannot change the groups: the rights come first, whatever setting the request read
    foreach ([$old, []] as $read) {
        $this->putJson(onbPath($community), [...onbBody([], $this->welcome->cuid), ...$read])->assertForbidden()->assertJsonMissingPath('data.access_groups');
    }
    // The stored groups, and an old setting
    $this->putJson(onbPath($community), [...onbBody([$this->free->cuid], $this->welcome->cuid), ...$old])->assertConflict();
    // The 409 before a group that is not of the community
    Sanctum::actingAs($this->c['owner'], ['communities:write', 'groups:write']);
    $this->putJson(onbPath($community), [...onbBody(['nogrouphasthiscuid000000'], null), ...$old])->assertConflict();
});

test('the setting is compared as it is under the lock, and the 409 holds it as it is now (#1824)', function () {
    $community = $this->c['community'];
    $lounge = Space::factory()->inGroup($this->spaceGroup)->create(['name' => 'Lounge', 'type' => KnowiiSpaceType::Chat]);
    $changed = false;
    // Another person saves after the request read the community and before its transaction
    DB::listen(function (QueryExecuted $query) use (&$changed, $community, $lounge): void {
        if (! $changed && str_contains($query->sql, 'from "communities" where "cuid" = ?')) {
            $changed = true;
            DB::table('communities')->where('id', $community->id)->update(['landing_space_id' => $lounge->id]);
        }
    });

    $this->actingAs($this->c['owner'])
        ->putJson(onbPath($community), [...onbBody([], $this->welcome->cuid), 'expected' => onbBody([], null)])
        ->assertConflict()
        ->assertJsonPath('data.landing_space.cuid', $lounge->cuid);
    expect($changed)->toBeTrue()
        ->and(onbStored($community)['space'])->toBe($lounge->cuid);
});

test('the stored setting sent back answers 200 (#1398)', function () {
    $community = $this->c['community'];
    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->free->cuid], $this->welcome->cuid))->assertOk();
    $stored = $this->actingAs($this->c['owner'])->getJson(onbPath($community))->assertOk()->json('data');

    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->putJson(onbPath($community), onbBody(array_column($stored['access_groups'], 'cuid'), $stored['landing_space']['cuid']))->assertOk();
});

test('a PUT that changes a mark or the landing space tells the open pages, one that changes nothing does not (#1398)', function () {
    $community = $this->c['community'];
    Event::fake([AccessGroupsChanged::class]);

    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->free->cuid], null))->assertOk();
    Event::assertDispatchedTimes(AccessGroupsChanged::class, 1);

    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->free->cuid], $this->welcome->cuid))->assertOk();
    Event::assertDispatchedTimes(AccessGroupsChanged::class, 2);

    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->free->cuid], $this->welcome->cuid))->assertOk();
    Event::assertDispatchedTimes(AccessGroupsChanged::class, 2);

    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->free->cuid], null))->assertOk();
    Event::assertDispatchedTimes(AccessGroupsChanged::class, 3);
});

test('the action of the setting is behind its contract (#1398)', function () {
    expect(app(UpdatesOnboarding::class))->toBeInstanceOf(UpdateOnboarding::class);

    $community = app(UpdatesOnboarding::class)->update($this->c['admin'], $this->c['community'], onbBody([$this->free->cuid], $this->welcome->cuid));

    expect($community->landing_space_id)->toBe($this->welcome->id)
        ->and(onbStored($this->c['community']))->toBe(['groups' => ['Free tier'], 'space' => $this->welcome->cuid]);
});

// ---------------------------------------------------------------------------------------------------------------------
// A group that an entitlement rule feeds
// ---------------------------------------------------------------------------------------------------------------------

test('a first entitlement rule on a marked group clears its mark, and the stored setting sent back answers 200 (#1398)', function () {
    $community = $this->c['community'];
    entConfigure([$community->slug]);
    Queue::fake();
    $this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->free->cuid, $this->paid->cuid], $this->welcome->cuid))->assertOk();

    $this->actingAs($this->c['owner'])->putJson(onbRulesPath($community, $this->paid), ['entitlement_keys' => ['example.paid']])->assertOk();

    expect(onbStored($community))->toBe(['groups' => ['Free tier'], 'space' => $this->welcome->cuid]);
    $stored = $this->actingAs($this->c['owner'])->getJson(onbPath($community))->assertOk()->json('data');
    $this->actingAs($this->c['owner'])
        ->putJson(onbPath($community), onbBody(array_column($stored['access_groups'], 'cuid'), $stored['landing_space']['cuid']))
        ->assertOk();

    // The group cannot be marked again while it has a rule
    onbAssertField($this->actingAs($this->c['owner'])->putJson(onbPath($community), onbBody([$this->paid->cuid], null)), 'access_groups.0');

    // When the last rule goes, the mark does not come back
    $this->actingAs($this->c['owner'])->putJson(onbRulesPath($community, $this->paid), ['entitlement_keys' => []])->assertOk();
    expect($this->paid->fresh()->for_new_members)->toBeFalse();
});

test('a rule on another group, or a change of the rules of a group that has one, leaves the marks (#1398)', function () {
    $community = $this->c['community'];
    entConfigure([$community->slug]);
    Queue::fake();
    $this->free->update(['for_new_members' => true]);

    $this->actingAs($this->c['owner'])->putJson(onbRulesPath($community, $this->paid), ['entitlement_keys' => ['example.paid']])->assertOk();
    $this->actingAs($this->c['owner'])->putJson(onbRulesPath($community, $this->paid), ['entitlement_keys' => ['example.paid', 'example.gold']])->assertOk();

    expect(onbStored($community)['groups'])->toBe(['Free tier']);
});

test('the mark and the rules of a group change under one lock: the row of the group, first in the transaction, before the read of the rules, marked or not (#1398, design 4.7)', function (bool $marked) {
    $community = $this->c['community'];
    entConfigure([$community->slug]);
    Queue::fake();
    $this->paid->update(['for_new_members' => $marked]);
    $outside = DB::transactionLevel();

    // Each statement on the group or its rules, in its order: "lock" (the row of the group) and "read" (a read of its
    // rules), each with the level of its transaction, "mark" (a write of the mark), "rule" (a write of a rule)
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps) {
        $sql = strtolower($query->sql);
        if (preg_match('/from "access_groups" where .* for update$/', $sql) === 1 && in_array($this->paid->id, $query->bindings, true)) {
            $steps[] = 'lock at level '.DB::transactionLevel();
        } elseif (str_starts_with($sql, 'select') && str_contains($sql, 'from "access_group_rules"') && in_array($this->paid->id, $query->bindings, true)) {
            $steps[] = 'read at level '.DB::transactionLevel();
        } elseif (str_starts_with($sql, 'update "access_groups"') && str_contains($sql, '"for_new_members"')) {
            $steps[] = 'mark';
        } elseif (str_starts_with($sql, 'insert into "access_group_rules"') || str_starts_with($sql, 'delete from "access_group_rules"')) {
            $steps[] = 'rule';
        }
    });

    $this->actingAs($this->c['owner'])->putJson(onbRulesPath($community, $this->paid), ['entitlement_keys' => ['example.paid']])->assertOk();

    // The last read is the answer of the route, after the commit
    expect($steps)->toBe(['lock at level '.($outside + 1), 'read at level '.($outside + 1), 'mark', 'rule', 'read at level '.$outside])
        ->and($this->paid->fresh()->for_new_members)->toBeFalse()
        ->and($this->paid->rules()->count())->toBe(1);
})->with(['a marked group' => true, 'a group that is not marked' => false]);
