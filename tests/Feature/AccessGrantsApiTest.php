<?php

use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Jobs\EndLiveConnections;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The dates of an access through the API (#1452, ADR 0088): a start and an end for a person who is added by hand, the change
 * of an end, the end of one reason, and the lists of who loses an access soon. Every role, and a reason of another community.
 */

beforeEach(function () {
    $this->travelTo('2027-01-04T10:00:00Z');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_members' => true]]);
    $this->group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxgrants Club']);
    $this->member = $this->c['member'];
});

function datedMembersPath(): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_ACCESS_GROUP => test()->group->cuid]);
}

function grantPath(AccessGroupGrant $grant): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GRANT, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_ACCESS_GRANT => $grant->cuid]);
}

function grantsPath(): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GRANTS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]);
}

/**
 * Adds the member by hand, as a person of the community
 *
 * @param  array<string, string|null>  $dates
 */
function addWith(array $dates, string $role = 'owner', ?User $member = null): TestResponse
{
    return test()->actingAs(test()->c[$role])->postJson(datedMembersPath(), ['member' => ($member ?? test()->member)->cuid, ...$dates]);
}

/**
 * The start and the end of the one reason of the member
 *
 * @return array{0: string, 1: ?string}
 */
function datesOfTheReason(): array
{
    $grant = AccessGroupGrant::query()->where('user_id', test()->member->id)->sole();

    return [$grant->starts_at->toIso8601ZuluString(), $grant->ends_at?->toIso8601ZuluString()];
}

test('a person is added until a moment, given with any time zone, to the second', function (string $end, string $stored) {
    addWith(['ends_at' => $end])->assertOk()->assertJsonPath('data.cuid', $this->member->cuid);

    expect(datesOfTheReason())->toBe(['2027-01-04T10:00:00Z', $stored])->and(reasonsFor($this->group, $this->member))->toBe(['manual']);
})->with([
    ['2027-01-28T22:59:59Z', '2027-01-28T22:59:59Z'],
    ['2027-01-28T23:59:59+01:00', '2027-01-28T22:59:59Z'],
    ['2027-01-04T10:01:00Z', '2027-01-04T10:01:00Z'],
    ['2027-01-28T22:59:59.900Z', '2027-01-28T22:59:59Z'],
    // The last day that a screen offers
    ['2037-01-04T23:59:59Z', '2037-01-04T23:59:59Z'],
]);

test('dates that cannot be are refused, and nobody comes in', function (array $dates, string $field, string $message) {
    addWith($dates)->assertStatus(400)->assertJsonPath("errors.{$field}.0", $message);

    expect(AccessGroupGrant::query()->count())->toBe(0);
})->with([
    'an end that passed' => [['ends_at' => '2027-01-04T09:59:59Z'], 'ends_at', 'The end must be at least a minute from now'],
    'an end now' => [['ends_at' => '2027-01-04T10:00:00Z'], 'ends_at', 'The end must be at least a minute from now'],
    'an end that can pass before the write' => [['ends_at' => '2027-01-04T10:00:59Z'], 'ends_at', 'The end must be at least a minute from now'],
    'an end after more than 10 years' => [['ends_at' => '2037-01-06T00:00:00Z'], 'ends_at', 'An access starts and ends at most 10 years from now'],
    'a start after more than 10 years' => [['starts_at' => '2037-01-06T00:00:00Z'], 'starts_at', 'An access starts and ends at most 10 years from now'],
    'an end at the start' => [['starts_at' => '2027-01-14T10:00:00Z', 'ends_at' => '2027-01-14T10:00:00Z'], 'ends_at', 'The end must be after the start'],
    'a date without a time zone' => [['ends_at' => '2027-01-28T22:59:59'], 'ends_at', 'The ends at field format is invalid.'],
    'a day' => [['ends_at' => '2027-01-28'], 'ends_at', 'The ends at field format is invalid.'],
    'a number' => [['ends_at' => 20270128], 'ends_at', 'The ends at field must be a string.'],
]);

test('the answer to an email address is the same with dates, and wrong dates say nothing of the address', function () {
    foreach (['nobody-qx@example.com', $this->member->email] as $email) {
        $this->actingAs($this->c['owner'])->postJson(datedMembersPath(), ['email' => $email, 'ends_at' => '2027-01-28T22:59:59Z'])->assertNoContent();
        $this->actingAs($this->c['owner'])->postJson(datedMembersPath(), ['email' => $email, 'ends_at' => '2026-01-28T22:59:59Z'])->assertStatus(400);
    }

    expect(datesOfTheReason()[1])->toBe('2027-01-28T22:59:59Z');
});

test('a person who is added again gets the end of the request, and keeps the end without one', function () {
    addWith(['ends_at' => '2027-01-28T22:59:59Z']);
    AccessGroupGrant::query()->update(['reminded_at' => now()]);
    $first = AccessGroupGrant::query()->sole()->cuid;

    addWith([], 'admin');
    expect(datesOfTheReason()[1])->toBe('2027-01-28T22:59:59Z')
        ->and(AccessGroupGrant::query()->sole()->only(['changed_by_id']))->toBe(['changed_by_id' => null])
        ->and(AccessGroupGrant::query()->sole()->reminded_at)->not->toBeNull();

    addWith(['ends_at' => '2027-02-28T22:59:59Z'], 'admin');
    $grant = AccessGroupGrant::query()->sole();
    expect([$grant->cuid, $grant->ends_at?->toIso8601ZuluString(), $grant->granted_by_id, $grant->changed_by_id, $grant->reminded_at])
        ->toBe([$first, '2027-02-28T22:59:59Z', $this->c['owner']->id, $this->c['admin']->id, null]);

    addWith(['ends_at' => null]);
    expect(datesOfTheReason()[1])->toBeNull();
});

test('a later start after the end that is there takes this end away, for each way to name the person', function (string $field) {
    $add = fn (array $body) => $this->actingAs($this->c['owner'])->postJson("/api/v1/communities/{$this->community->cuid}/access-groups/{$this->group->cuid}/members", [$field => $this->c['member']->{$field === 'member' ? 'cuid' : $field}, ...$body]);
    $add(['starts_at' => '2027-01-10T10:00:00Z', 'ends_at' => '2027-01-20T10:00:00Z'])->assertSuccessful();

    $add(['starts_at' => '2027-01-12T10:00:00Z'])->assertSuccessful();
    expect(AccessGroupGrant::query()->sole()->ends_at?->toIso8601ZuluString())->toBe('2027-01-20T10:00:00Z');

    $add(['starts_at' => '2027-01-20T10:00:00Z'])->assertSuccessful();
    $grant = AccessGroupGrant::query()->sole();
    expect($grant->starts_at->toIso8601ZuluString())->toBe('2027-01-20T10:00:00Z')->and($grant->ends_at)->toBeNull();
})->with(['member', 'username', 'email']);

test('a person with a later start is not in the group yet, and the reason is in the list of the community', function () {
    addWith(['starts_at' => '2027-01-14T17:00:00Z', 'ends_at' => '2027-01-28T22:59:59Z'])->assertOk();

    expect(AccessGroupMember::query()->count())->toBe(0)
        ->and($this->getJson(datedMembersPath())->json('data'))->toBe([]);
    $line = $this->getJson(grantsPath())->assertOk()->json('data.0');
    expect([$line['group'], $line['member']['cuid'], $line['kind'], $line['starts_at'], $line['ends_at'], $line['removable'], $line['granted_by']['cuid']])
        ->toBe([['cuid' => $this->group->cuid, 'name' => 'Qxgrants Club'], $this->member->cuid, 'manual', '2027-01-14T17:00:00+00:00', '2027-01-28T22:59:59+00:00', true, $this->c['owner']->cuid]);
});

test('the end of a reason moves, later and earlier, and goes away: the person stays, and nobody hears of it', function (string $role) {
    addWith(['ends_at' => '2027-01-28T22:59:59Z']);
    $grant = AccessGroupGrant::query()->sole();
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);

    foreach (['2027-02-28T22:59:59Z', '2027-01-05T22:59:59Z', null] as $end) {
        $grant->refresh()->update(['reminded_at' => now()]);
        $answer = $this->actingAs($this->c[$role])->patchJson(grantPath($grant), ['ends_at' => $end])->assertOk()->json('data');
        $stored = $grant->refresh();
        expect($stored->ends_at?->toIso8601ZuluString())->toBe($end)
            ->and($stored->changed_by_id)->toBe($this->c[$role]->id)
            ->and($stored->reminded_at)->toBeNull()
            ->and($answer['cuid'])->toBe($this->member->cuid)
            ->and($answer['ends_at'])->toBe($end === null ? null : CarbonImmutable::parse($end)->toIso8601String())
            ->and($answer['reasons'][0]['cuid'])->toBe($grant->cuid)
            ->and(reasonsFor($this->group, $this->member))->toBe(['manual']);
    }
    Event::assertNotDispatched(AccessGroupsChanged::class);
    Event::assertNotDispatched(SpaceTreeChanged::class);
})->with(['owner', 'admin', 'moderator']);

test('the same end again changes nothing, also not the reminder that went', function () {
    addWith(['ends_at' => '2027-01-28T22:59:59Z']);
    AccessGroupGrant::query()->update(['reminded_at' => now()]);
    $before = AccessGroupGrant::query()->sole()->getAttributes();

    $this->actingAs($this->c['admin'])->patchJson(grantPath(AccessGroupGrant::query()->sole()), ['ends_at' => '2027-01-28T22:59:59Z'])->assertOk();

    expect(AccessGroupGrant::query()->sole()->getAttributes())->toBe($before);
});

test('one reason ends: the person keeps the group while another one holds, and goes out with the last one', function () {
    addWith([]);
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::invitation($this->c['owner']->id));
    [$manual, $invitation] = AccessGroupGrant::query()->orderBy('id')->get()->all();
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    Queue::fake([EndLiveConnections::class]);

    $this->actingAs($this->c['admin'])->deleteJson(grantPath($manual))->assertNoContent();
    expect(reasonsFor($this->group, $this->member))->toBe(['invitation'])
        ->and($manual->refresh()->ended_by_id)->toBe($this->c['admin']->id)
        ->and($manual->ended_at?->toIso8601ZuluString())->toBe('2027-01-04T10:00:00Z');
    Event::assertNotDispatched(AccessGroupsChanged::class);
    Queue::assertNothingPushed();

    $this->deleteJson(grantPath($invitation))->assertNoContent();
    expect(reasonsFor($this->group, $this->member))->toBe([]);
    Event::assertDispatchedTimes(AccessGroupsChanged::class, 1);
    Event::assertDispatchedTimes(SpaceTreeChanged::class, 1);
    Queue::assertPushed(EndLiveConnections::class, fn (EndLiveConnections $job): bool => $job->userCuids === [$this->member->cuid]);

    $this->deleteJson(grantPath($invitation))->assertNotFound();
});

test('a reason that starts later ends before it starts', function () {
    addWith(['starts_at' => '2027-01-14T17:00:00Z']);
    Event::fake([AccessGroupsChanged::class]);

    $this->deleteJson(grantPath(AccessGroupGrant::query()->sole()))->assertNoContent();

    expect(reasonsFor($this->group, $this->member))->toBe([]);
    Event::assertNotDispatched(AccessGroupsChanged::class);
    $this->travelTo('2027-01-20T10:00:00Z');
    $this->artisan('access:settle');
    expect(AccessGroupMember::query()->count())->toBe(0);
});

test('a reason that starts later gets an end after its start only', function () {
    addWith(['starts_at' => '2027-01-14T17:00:00Z']);
    $path = grantPath(AccessGroupGrant::query()->sole());

    $this->patchJson($path, ['ends_at' => '2027-01-14T17:00:00Z'])->assertStatus(400)->assertJsonPath('errors.ends_at.0', 'The end must be after the start');
    $this->patchJson($path, ['ends_at' => '2027-01-15T17:00:00Z'])->assertOk();
    expect(datesOfTheReason())->toBe(['2027-01-14T17:00:00Z', '2027-01-15T17:00:00Z'])
        ->and(AccessGroupMember::query()->count())->toBe(0);
});

test('a reason that ended, or whose end passed just now, does not change and does not come back', function (string $method, bool $isSettled) {
    addWith(['ends_at' => '2027-01-05T10:00:00Z']);
    $grant = AccessGroupGrant::query()->sole();
    $this->travelTo('2027-01-05T10:00:30Z');
    if ($isSettled) {
        $this->artisan('access:settle');
    }
    $before = $grant->refresh()->getAttributes();
    $rows = AccessGroupMember::query()->count();

    $this->actingAs($this->c['owner'])->json($method, grantPath($grant), ['ends_at' => '2027-02-28T22:59:59Z'])->assertNotFound();

    expect($grant->refresh()->getAttributes())->toBe($before)->and(AccessGroupMember::query()->count())->toBe($rows);
    $this->artisan('access:settle');
    expect(reasonsFor($this->group, $this->member))->toBe([])->and($grant->refresh()->ended_at?->toIso8601ZuluString())->toBe('2027-01-05T10:00:00Z');
})->with(['PATCH', 'DELETE'])->with(['before the task' => false, 'after the task' => true]);

test('a rule has its own end: nobody changes it here, and the reason of another community is not found', function (string $method) {
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::rule());
    $rule = AccessGroupGrant::query()->sole();
    $other = communityWithMembers();
    $elsewhere = AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Qxgrants Elsewhere']);
    inGroup($elsewhere, $other['member']);
    $foreign = AccessGroupGrant::query()->where('community_id', $other['community']->id)->sole();

    foreach ([$rule, $foreign] as $grant) {
        $before = $grant->getAttributes();
        $this->actingAs($this->c['owner'])->json($method, grantPath($grant), ['ends_at' => '2027-02-28T22:59:59Z'])->assertNotFound();
        expect($grant->refresh()->getAttributes())->toBe($before);
    }
})->with(['PATCH', 'DELETE']);

test('only the people who manage the members change a reason or read the list, and a refusal writes nothing', function (string $role, bool $moderatorsManage) {
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_members' => $moderatorsManage]]);
    inGroup($this->group, $this->member);
    $grant = AccessGroupGrant::query()->sole();
    $before = $grant->getAttributes();

    $this->actingAs($this->c[$role])->patchJson(grantPath($grant), ['ends_at' => '2027-02-28T22:59:59Z'])->assertForbidden();
    $this->deleteJson(grantPath($grant))->assertForbidden();
    addWith(['ends_at' => '2027-02-28T22:59:59Z'], $role)->assertForbidden();
    $list = $this->getJson(grantsPath());

    expect($list->status())->toBe($role === 'moderator' && $this->c[$role]->can('viewAccessGroups', $this->community) ? 200 : 403)
        ->and($grant->refresh()->getAttributes())->toBe($before);
})->with([['member', true], ['outsider', true], ['moderator', false]]);

test('a token needs groups:read for the list, and groups:write for a change', function () {
    inGroup($this->group, $this->member);
    $grant = AccessGroupGrant::query()->sole();
    Sanctum::actingAs($this->c['owner'], ['groups:write']);
    $this->getJson(grantsPath())->assertForbidden();
    Sanctum::actingAs($this->c['owner'], ['groups:read']);
    $this->getJson(grantsPath())->assertOk();
    $this->patchJson(grantPath($grant), ['ends_at' => null])->assertForbidden();
    $this->deleteJson(grantPath($grant))->assertForbidden();
    Sanctum::actingAs($this->c['owner'], ['groups:write']);
    $this->patchJson(grantPath($grant), ['ends_at' => null])->assertOk();
    $this->deleteJson(grantPath($grant))->assertNoContent();
});

test('the changes share the limit of the adds and the removals', function () {
    inGroup($this->group, $this->member);
    $grant = AccessGroupGrant::query()->sole();
    $this->actingAs($this->c['owner']);
    foreach (range(1, Constants::ACCESS_GROUP_MEMBER_CHANGES_PER_MINUTE) as $i) {
        $this->patchJson(grantPath($grant), ['ends_at' => null])->assertOk();
    }

    $this->patchJson(grantPath($grant), ['ends_at' => null])->assertTooManyRequests();
    $this->deleteJson(grantPath($grant))->assertTooManyRequests();
});

test('a moderator reads the list without the rules and the names of the links, and nobody reads more than the community', function () {
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::rule());
    inGroup($this->group, $this->c['admin']);
    $link = InviteLink::factory()->create(['community_id' => $this->community->id, 'name' => 'Qxlink secret']);
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::inviteLink($link->id));
    $other = communityWithMembers();
    inGroup(AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Qxgrants Elsewhere']), $other['member']);
    AccessGroupMemberships::takeAway($this->group, $this->c['admin'], $this->c['owner']);

    expect($this->actingAs($this->c['owner'])->getJson(grantsPath())->assertOk()->json('data.*.kind'))->toBe(['rule', 'invite_link'])
        ->and($this->getJson(grantsPath())->json('data.1.invite_link.name'))->toBe('Qxlink secret')
        ->and($this->getJson(grantsPath())->json('metadata.pagination.totalCount'))->toBe(2);
    $seen = $this->actingAs($this->c['moderator'])->getJson(grantsPath())->assertOk();
    expect($seen->json('data.*.kind'))->toBe(['invite_link'])
        ->and($seen->json('metadata.pagination.totalCount'))->toBe(1)
        ->and($seen->getContent())->not->toContain('Qxlink secret');
});

// ---------------------------------------------------------------------------------------------------------------------
// Who loses an access soon
// ---------------------------------------------------------------------------------------------------------------------

test('the filter gives the people whose access ends before a moment, the first end first', function () {
    $person = function (string $name): User {
        $user = User::factory()->withUserProfile()->create(['name' => $name]);
        $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);

        return $user;
    };
    $give = fn (User $user, ?string $end, ?AccessReason $reason = null) => AccessGroupMemberships::give($this->group, $user, ($reason ?? AccessReason::manual($this->c['owner']->id))->until($end === null ? null : CarbonImmutable::parse($end)));
    $invitation = AccessReason::invitation($this->c['owner']->id);
    [$later, $soon, $always, $kept, $two, $far, $over] = array_map($person, ['A later', 'B soon', 'C always', 'D kept by a rule', 'E two ends', 'F far', 'G over']);
    $give($later, '2027-01-20T10:00:00Z');
    $give($soon, '2027-01-10T10:00:00Z');
    $give($always, null);
    $give($kept, '2027-01-10T10:00:00Z');
    AccessGroupMemberships::give($this->group, $kept, AccessReason::rule());
    $give($two, '2027-01-08T10:00:00Z');
    $give($two, '2027-01-15T10:00:00Z', $invitation);
    // The first end is soon, the last one is not
    $give($far, '2027-01-08T10:00:00Z');
    $give($far, '2027-06-15T10:00:00Z', $invitation);
    $give($over, '2027-01-04T10:30:00Z');
    $this->travelTo('2027-01-04T10:31:00Z');

    $read = fn (string $path): array => $this->actingAs($this->c['owner'])->getJson($path.'?ends_before='.urlencode('2027-02-03T11:31:00+01:00'))->assertOk()->json();
    $people = $read(datedMembersPath());
    expect(array_column($people['data'], 'name'))->toBe(['B soon', 'E two ends', 'A later'])
        ->and(array_column($people['data'], 'ends_at'))->toBe(['2027-01-10T10:00:00+00:00', '2027-01-15T10:00:00+00:00', '2027-01-20T10:00:00+00:00'])
        ->and($people['metadata']['pagination']['totalCount'])->toBe(3);
    expect(collect($read(grantsPath())['data'])->map(static fn (array $line): string => $line['member']['name'].' '.substr($line['ends_at'], 5, 5))->all())
        ->toBe(['E two ends 01-08', 'F far 01-08', 'B soon 01-10', 'D kept by a rule 01-10', 'E two ends 01-15', 'A later 01-20']);

    // A moderator, who does not read the rule, reads that this access has no end
    $everybody = collect($this->actingAs($this->c['moderator'])->getJson(datedMembersPath())->json('data'))->keyBy('name');
    expect($everybody['D kept by a rule']['ends_at'])->toBeNull()
        ->and($everybody['F far']['ends_at'])->toBe('2027-06-15T10:00:00+00:00')
        ->and($everybody['G over']['ends_at'])->toBe('2027-01-04T10:30:00+00:00')
        ->and($everybody['G over']['reasons'])->toBe([]);
});

test('a moment that is no moment is refused in both lists', function (string $value) {
    foreach ([datedMembersPath(), grantsPath()] as $path) {
        $this->actingAs($this->c['owner'])->getJson($path.'?ends_before='.urlencode($value))->assertStatus(400)->assertJsonStructure(['errors' => ['ends_before']]);
    }
})->with(['soon', '2027-02-03', '2047-01-01T00:00:00Z']);

test('the number of queries of the lists does not grow with the people', function (string $path) {
    $count = function () use ($path): int {
        $user = User::query()->findOrFail($this->c['owner']->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->getJson($path.'?limit=50&ends_before=2027-02-03T00:00:00Z')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    addWith(['ends_at' => '2027-01-28T22:59:59Z']);
    $count();
    $one = $count();
    foreach (range(1, 12) as $i) {
        $user = User::factory()->withUserProfile()->create();
        $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
        AccessGroupMemberships::give($this->group, $user, AccessReason::manual($this->c['owner']->id)->until(now()->addDays($i)));
        AccessGroupMemberships::give($this->group, $user, AccessReason::invitation($this->c['admin']->id)->until(now()->addDays($i + 1)));
    }

    expect($count())->toBe($one);
})->with([fn () => datedMembersPath(), fn () => grantsPath()]);

test('the list of a group says who reads every space, also without the group', function () {
    foreach (['owner', 'admin', 'moderator', 'member'] as $role) {
        inGroup($this->group, $this->c[$role]);
    }

    $people = collect($this->actingAs($this->c['owner'])->getJson(datedMembersPath())->json('data'))->mapWithKeys(static fn (array $person): array => [$person['cuid'] => $person['reads_every_space']]);

    expect($people[$this->c['owner']->cuid])->toBeTrue()->and($people[$this->c['admin']->cuid])->toBeTrue()
        ->and($people[$this->c['moderator']->cuid])->toBeFalse()->and($people[$this->c['member']->cuid])->toBeFalse();
});

test('an account that is gone when the change is made gives no reason, ends none, and is not an error of the server', function (string $change) {
    inGroup($this->group, $this->member);
    $grant = AccessGroupGrant::query()->sole();
    $admin = $this->c['admin'];
    // The account goes after the check of the rights, as in two requests of the same moment
    $gone = User::query()->findOrFail($admin->id);
    DB::table('users')->where('id', $admin->id)->delete();

    expect(fn () => match ($change) {
        'a removal' => AccessGroupMemberships::takeAway($this->group, $this->member, $gone),
        'the end of one reason' => AccessGroupMemberships::endReason($grant, $gone),
        'another end' => AccessGroupMemberships::changeEnd($grant, CarbonImmutable::parse('2027-02-01T10:00:00Z'), $gone),
        'a gift' => AccessGroupMemberships::give($this->group, $this->c['moderator'], AccessReason::manual($gone->id)),
    })->toThrow(ModelNotFoundException::class);
    expect(reasonsFor($this->group, $this->member))->toBe(['manual'])->and(AccessGroupGrant::query()->count())->toBe(1);
})->with(['a removal', 'the end of one reason', 'another end', 'a gift']);
