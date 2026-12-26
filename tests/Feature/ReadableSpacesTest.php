<?php

use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\NotificationAccess;
use App\Support\ReadableSpaces;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * Which spaces of a set a person can read (#1861): the answer of SpacePolicy::view for each space, with a number of queries
 * that does not grow with the spaces.
 */

/**
 * A community with one space of each visibility, a public chat space, and a space that opens by the access group of its
 * space group. The member is in the access group
 *
 * @return array{community: Community, users: array<string, User|null>}
 */
function readableSpacesFixture(int $copies = 1): array
{
    $c = communityWithMembers();
    $community = $c['community'];
    $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Gold']);
    AccessGroupMemberships::addManual($group, $c['member']);
    $plain = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $opened = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $opened->accessGroups()->attach($group);

    for ($i = 0; $i < $copies; $i++) {
        foreach (KnowiiSpaceVisibility::cases() as $visibility) {
            Space::factory()->inGroup($plain)->create(['visibility' => $visibility]);
        }
        Space::factory()->inGroup($plain)->create(['visibility' => KnowiiSpaceVisibility::Public, 'type' => KnowiiSpaceType::Chat]);
        Space::factory()->inGroup($plain)->create(['visibility' => KnowiiSpaceVisibility::Groups])->accessGroups()->attach($group);
        Space::factory()->inGroup($opened)->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    }

    return ['community' => $community, 'users' => ['owner' => $c['owner'], 'admin' => $c['admin'], 'moderator' => $c['moderator'], 'member' => $c['member'], 'outsider' => $c['outsider'], 'visitor' => null]];
}

test('the answer is the one of the reading rule of each space, for each person', function () {
    $f = readableSpacesFixture();
    $numbers = [];
    foreach ($f['users'] as $name => $user) {
        // The people and the spaces as a request reads them
        $reader = $user === null ? null : User::findOrFail($user->id);
        $spaces = Space::query()->where('community_id', $f['community']->id)->get();
        $expected = Space::query()->where('community_id', $f['community']->id)->get()
            ->filter(static fn (Space $space): bool => Gate::forUser($reader)->allows('view', Space::findOrFail($space->id)))->values()->modelKeys();

        $readable = ReadableSpaces::among($reader, $spaces);

        expect($readable->values()->modelKeys())->toEqualCanonicalizing($expected, $name)
            ->and($readable->keys()->all())->toEqualCanonicalizing($expected, $name);
        $numbers[$name] = count($expected);
    }

    // Six spaces: the fixture tells the people apart
    expect($numbers)->toBe(['owner' => 6, 'admin' => 6, 'moderator' => 3, 'member' => 5, 'outsider' => 2, 'visitor' => 1]);
});

test('the spaces can be of several communities, each with its own role of the person', function () {
    $first = readableSpacesFixture();
    $second = readableSpacesFixture();
    $admin = User::findOrFail($first['users']['admin']->id);
    $spaces = Space::query()->whereIn('community_id', [$first['community']->id, $second['community']->id])->get();

    $readable = ReadableSpaces::among($admin, $spaces);

    // Every space of the community where the person is an admin, and only the public ones of the other
    expect($readable->where('community_id', $first['community']->id))->toHaveCount(6)
        ->and($readable->where('community_id', $second['community']->id))->toHaveCount(2);
});

test('an empty set asks nothing', function () {
    DB::enableQueryLog();
    expect(ReadableSpaces::among(null, new Collection))->toBeEmpty()
        ->and(DB::getQueryLog())->toBe([]);
});

test('the number of queries does not grow with the spaces', function (string $name) {
    $queries = [];
    foreach ([1, 8] as $copies) {
        $f = readableSpacesFixture($copies);
        $reader = User::findOrFail($f['users'][$name]->id);
        $spaces = Space::query()->where('community_id', $f['community']->id)->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ReadableSpaces::among($reader, $spaces);
        $queries[] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect($queries[1])->toBe($queries[0])
        ->and($queries[0])->toBeLessThanOrEqual(7);
})->with(['owner', 'admin', 'moderator', 'member', 'outsider']);

test('the spaces of a member for the notifications: none for a person who is not a member, also a public one', function () {
    $f = readableSpacesFixture();
    $numbers = [];
    foreach (['owner', 'moderator', 'member', 'outsider'] as $name) {
        $numbers[$name] = NotificationAccess::viewableSpaces(User::findOrFail($f['users'][$name]->id), $f['community'])->count();
    }

    // The outsider reads two public spaces of this community
    expect($numbers)->toBe(['owner' => 6, 'moderator' => 3, 'member' => 5, 'outsider' => 0]);
});
