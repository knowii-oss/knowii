<?php

use App\ApiRoutes;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;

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

test('the delete of the landing space empties the setting (#1398)', function () {
    $this->c['community']->update(['landing_space_id' => $this->welcome->id]);

    $this->actingAs($this->c['owner'])
        ->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->welcome->cuid]))
        ->assertNoContent();

    expect($this->c['community']->fresh()->landing_space_id)->toBeNull();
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
