<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\SpaceReaders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * The reading rule of a space has two forms: SpacePolicy::view, and SpaceReaders for the database. They give the same answer
 * for every member, whatever the community, the visibility of the space, the role of the person and their access groups. A
 * person who is not a member never passes the form of the database: its uses are for members.
 */

/**
 * The people of a community, each one with and without the access group of its spaces, by name
 *
 * @return array<string, User>
 */
function srdPeople(AccessGroup $group): array
{
    $community = $group->community;
    $people = ['owner' => $community->owner];
    foreach (['admin' => KnowiiCommunityMemberRole::Admin, 'moderator' => KnowiiCommunityMemberRole::Moderator, 'member' => KnowiiCommunityMemberRole::Member, 'former member' => null, 'outsider' => null] as $name => $role) {
        foreach (['', ' of the access group'] as $inGroup) {
            $person = User::factory()->withUserProfile()->create();
            if ($name !== 'outsider') {
                $community->users()->attach($person, ['role' => $role ?? KnowiiCommunityMemberRole::Member]);
            }
            if ($inGroup !== '') {
                $group->members()->attach($person);
            }
            // The row of the access group can outlive the membership
            if ($name === 'former member') {
                $community->users()->detach($person);
            }
            $people[$name.$inGroup] = $person;
        }
    }

    return $people;
}

/**
 * The spaces of the community for one visibility: without an access group, with the group on the space, and with the group
 * on its space group
 *
 * @return array<string, Space>
 */
function srdSpaces(AccessGroup $group, KnowiiSpaceVisibility $visibility): array
{
    $in = static fn (SpaceGroup $spaceGroup): Space => Space::factory()->inGroup($spaceGroup)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => $visibility]);
    $plain = SpaceGroup::factory()->create(['community_id' => $group->community_id]);
    $opened = SpaceGroup::factory()->create(['community_id' => $group->community_id]);
    $opened->accessGroups()->attach($group);
    $direct = $in($plain);
    $direct->accessGroups()->attach($group);

    return ['no access group' => $in($plain), 'the access group on the space' => $direct, 'the access group on the space group' => $in($opened)];
}

function srdReadsInDatabase(User $person, Space $space): bool
{
    return DB::table('spaces as read_space')->where('read_space.id', $space->id)->whereExists(SpaceReaders::exists('read_space.id', $person->id))->exists();
}

function srdReadsInDatabaseAsColumn(User $person, Space $space): bool
{
    return DB::table('users')->where('users.id', $person->id)->crossJoin('spaces as read_space')->where('read_space.id', $space->id)
        ->whereExists(SpaceReaders::exists('read_space.id', 'users.id'))->exists();
}

test('the policy and the database give the same readers of a space', function (KnowiiCommunityVisibility $community, KnowiiSpaceVisibility $visibility) {
    $c = communityWithMembers($community);
    $group = AccessGroup::query()->create(['community_id' => $c['community']->id, 'name' => 'Staff']);
    $people = srdPeople($group);

    $readers = [];
    foreach (srdSpaces($group, $visibility) as $where => $space) {
        foreach ($people as $name => $person) {
            // Read again: no relation of the set-up stays on the models
            $reader = User::query()->findOrFail($person->id);
            $read = Space::query()->findOrFail($space->id);
            $expected = $reader->belongsToCommunity($read->community) && Gate::forUser($reader)->allows('view', $read);

            expect(srdReadsInDatabase($reader, $read))->toBe($expected, "{$name}, {$where}")
                ->and(srdReadsInDatabaseAsColumn($reader, $read))->toBe($expected, "{$name}, {$where}, as a column");
            if ($expected) {
                $readers[$name] = true;
            }
        }
    }

    // The two forms agree on something: the owner always reads, and a person who is not a member never does
    expect($readers)->toHaveKey('owner')
        ->and(array_intersect(array_keys($readers), ['former member', 'former member of the access group', 'outsider', 'outsider of the access group']))->toBe([]);
})->with(KnowiiCommunityVisibility::cases())->with(KnowiiSpaceVisibility::cases());

test('a public space of a personal community is read by its owner only', function () {
    $c = communityWithMembers(KnowiiCommunityVisibility::Personal);
    $group = AccessGroup::query()->create(['community_id' => $c['community']->id, 'name' => 'Staff']);
    $people = srdPeople($group);

    foreach (srdSpaces($group, KnowiiSpaceVisibility::Public) as $space) {
        $inPolicy = array_keys(array_filter($people, static fn (User $person): bool => Gate::forUser(User::query()->findOrFail($person->id))->allows('view', Space::query()->findOrFail($space->id))));
        $inDatabase = array_keys(array_filter($people, static fn (User $person): bool => srdReadsInDatabase($person, $space)));

        expect($inPolicy)->toBe(['owner'])->and($inDatabase)->toBe(['owner']);
    }
});
