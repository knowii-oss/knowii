<?php

use App\ApiRoutes;
use App\Contracts\AccessGroups\ChangesAccessEnds;
use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Contracts\AccessGroups\EndsAccessReasons;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\AccessGroups\SetsAccessGroupSpaceGroups;
use App\Contracts\Auth\EndsOtherSessions;
use App\Contracts\Auth\TakesOverUnverifiedAccounts;
use App\Contracts\Cohorts\DeletesCohorts;
use App\Contracts\Cohorts\EntersCohorts;
use App\Contracts\Cohorts\KeepsCohortPlaces;
use App\Contracts\Cohorts\SetsCohortHosts;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Conversations\LeavesConversations;
use App\Contracts\Entitlements\SyncsEntitlementRules;
use App\Contracts\Events\AnswersEvents;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\SpaceGroups\SetsSpaceGroupAccessGroups;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\UpdatesOnlineStatus;
use App\Enums\KnowiiAddressProof;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiRoomEndReason;
use App\Enums\KnowiiSpaceVisibility;
use App\Jobs\CheckRoomPlaces;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupRule;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Program;
use App\Models\RoomSession;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Support\AccessReason;
use App\Support\JoinGrants;
use App\Support\Rooms\RoomNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

/*
 * Every way to lose an access, with a person in the live room (#1931, ADR 0093): the real action runs, and the person is out, or
 * stays. The place of before opens nothing any more, and a person without the right gets no other one.
 *
 * WARNING: the first test reads the code. A new caller of LiveConnections needs a case here, with its file.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->community = $this->c['community'];
    $this->paid = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Paid']);
});

/**
 * The space is for the group "Paid", and these people are in it
 *
 * @param  list<string>  $people
 */
function endsForPaid(array $people = ['member'], ?AccessReason $reason = null, bool $bySpaceGroup = false): void
{
    $t = test();
    $t->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    ($bySpaceGroup ? $t->group : $t->space)->accessGroups()->attach($t->paid);
    inGroup($t->paid, $t->c['host']);
    foreach ($people as $person) {
        inGroup($t->paid, $t->c[$person], $reason);
    }
}

/**
 * The event is for the ones who said Yes, and these people did
 *
 * @param  list<string>  $people
 */
function endsForYes(array $people = ['member']): void
{
    test()->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    foreach ($people as $person) {
        EventAnswer::factory()->create(['event_id' => test()->event->id, 'community_id' => test()->event->community_id, 'user_id' => test()->c[$person]->id, 'answer' => KnowiiEventAnswer::Yes]);
    }
}

/**
 * The space is for the group of a cohort too, and the member is its host, or a person in it
 */
function endsForCohort(bool $asHost = true): void
{
    endsForPaid([]);
    $program = Program::factory()->published()->create(['community_id' => test()->community->id]);
    $cohort = Cohort::factory()->of($program)->open();
    test()->space->accessGroups()->attach(($asHost ? $cohort->hostedBy(test()->c['member']) : $cohort->havingIn(test()->c['member']))->create()->accessGroup);
}

function endsGrant(string $person): AccessGroupGrant
{
    return AccessGroupGrant::query()->where('user_id', test()->c[$person]->id)->where('access_group_id', test()->paid->id)->whereNull('ended_at')->sole();
}

/**
 * The cases with a caller of LiveConnections: the file, what is there before, the change, and whether the person goes out
 *
 * @return array<string, array{0: string, 1: Closure, 2: Closure, 3: bool, 4?: string}>
 */
function endsThroughLiveConnections(): array
{
    $nothing = static fn () => null;
    $owner = static fn (): User => test()->c['owner'];
    $member = static fn (): User => User::query()->findOrFail(test()->c['member']->id);
    $rule = static fn () => endsForPaid(reason: AccessReason::rule());

    return [
        'a member is removed' => ['Actions/CommunityMembers/RemoveCommunityMember.php', $nothing, fn () => app(RemovesCommunityMembers::class)->remove($owner(), test()->community, test()->c['member']->cuid), true],
        'a member leaves' => ['Actions/CommunityMembers/LeaveCommunity.php', $nothing, fn () => app(LeavesCommunities::class)->leave($member(), test()->community), true],
        'an admin becomes a member, in an event for the ones who said Yes' => ['Actions/CommunityMembers/UpdateCommunityMemberRole.php', fn () => endsForYes([]), fn () => app(UpdatesCommunityMemberRoles::class)->update($owner(), test()->community, test()->c['admin']->cuid, ['role' => 'member']), true, 'admin'],
        'an admin becomes a member, in an event for every member' => ['Actions/CommunityMembers/UpdateCommunityMemberRole.php', $nothing, fn () => app(UpdatesCommunityMemberRoles::class)->update($owner(), test()->community, test()->c['admin']->cuid, ['role' => 'member']), false, 'admin'],
        // Oak has rooms and a number for the team, and the team of the test is over it
        'the owner gives the community away and becomes a member, in an event for the ones who said Yes' => ['Actions/Communities/TransferCommunityOwnership.php', function (): void {
            endsForYes([]);
            plansConfigured();
            config()->set('plans.plans.2.limits.team', 1);
            DB::table('communities')->update(['plan_key' => 'oak']);
        }, fn () => givesCommunity($owner(), test()->community, test()->c['member'], ['accept_member_role' => true]), true, 'owner'],
        'the moderators lose a right' => ['Actions/Communities/UpdateModeratorPermissions.php', fn () => test()->community->update(['moderator_permissions' => ['manage_members' => true]]), fn () => app(UpdatesModeratorPermissions::class)->update($owner(), test()->community, ['manage_members' => false]), false, 'moderator'],
        'a member is taken out of a group' => ['Support/AccessNews.php', fn () => endsForPaid(), fn () => app(RemovesAccessGroupMembers::class)->remove($owner(), test()->paid, test()->c['member']->cuid), true],
        'a member is taken out of a group, and a rule keeps them in it' => ['Support/AccessNews.php', function () {
            endsForPaid();
            inGroup(test()->paid, test()->c['member'], AccessReason::rule());
        }, fn () => app(RemovesAccessGroupMembers::class)->remove($owner(), test()->paid, test()->c['member']->cuid), false],
        'a reason of a group ends' => ['Support/AccessNews.php', fn () => endsForPaid(), fn () => app(EndsAccessReasons::class)->end($owner(), endsGrant('member')), true],
        'an access gets an end, and the end comes' => ['Support/AccessDates.php', fn () => endsForPaid(), function () use ($owner) {
            app(ChangesAccessEnds::class)->change($owner(), endsGrant('member'), ['ends_at' => now()->addDays(3)->toIso8601ZuluString()]);
            DB::table('access_group_grants')->where('user_id', test()->c['member']->id)->update(['ends_at' => now()->addMinute()]);
            expect(roomPeople())->toContain('member');
            test()->travel(2)->minutes();
            test()->artisan('access:settle')->assertSuccessful();
        }, true],
        'a row without a reason is repaired at night' => ['Support/AccessDates.php', fn () => endsForPaid(), function () {
            DB::table('access_group_grants')->where('user_id', test()->c['member']->id)->update(['ended_at' => now()]);
            test()->artisan('access:compare')->assertSuccessful();
        }, true],
        'a second length after the end of the first one' => ['Support/JoinGrants.php', fn () => endsForPaid(reason: AccessReason::invitation(null)->forDays(30)), function () use ($member) {
            DB::table('access_group_grants')->where('user_id', test()->c['member']->id)->update(['ends_at' => now()->subSecond()]);
            JoinGrants::apply(test()->community, $member(), [test()->paid], [], isNew: false, given: AccessReason::invitation(null)->forDays(30), givenIds: [test()->paid->id]);
        }, true],
        'the link to the account of the provider goes' => ['Actions/Entitlements/SyncEntitlementRules.php', $rule, fn () => app(SyncsEntitlementRules::class)->clearMember($member()), true],
        'no rule can apply any more' => ['Actions/Entitlements/SyncEntitlementRules.php', $rule, fn () => app(SyncsEntitlementRules::class)->clearUnlisted(), true],
        'a rule of one member does not hold any more' => ['Actions/Entitlements/SyncEntitlementRules.php', fn () => endsWithEntitlement(), function () use ($member) {
            UserEntitlement::query()->delete();
            app(SyncsEntitlementRules::class)->syncMember($member());
        }, true],
        'a rule of the community does not hold any more' => ['Actions/Entitlements/SyncEntitlementRules.php', fn () => endsWithEntitlement(), function () {
            UserEntitlement::query()->delete();
            app(SyncsEntitlementRules::class)->syncCommunity(test()->community);
        }, true],
        'a group is deleted' => ['Actions/AccessGroups/DeleteAccessGroup.php', fn () => endsForPaid(), fn () => app(DeletesAccessGroups::class)->delete($owner(), test()->paid), true],
        'a group opens the space group no more' => ['Actions/AccessGroups/SetAccessGroupSpaceGroups.php', fn () => endsForPaid(bySpaceGroup: true), fn () => app(SetsAccessGroupSpaceGroups::class)->set($owner(), test()->paid, ['space_groups' => []]), true],
        'a space group is opened by no group any more' => ['Actions/SpaceGroups/SetSpaceGroupAccessGroups.php', fn () => endsForPaid(bySpaceGroup: true), fn () => app(SetsSpaceGroupAccessGroups::class)->set($owner(), test()->group, ['access_groups' => []]), true],
        'a space is for a group now' => ['Actions/Spaces/UpdateSpace.php', $nothing, fn () => app(UpdatesSpaces::class)->update($owner(), test()->space, ['visibility' => 'groups', 'access_groups' => [test()->paid->cuid]]), true],
        'a host of a cohort is one no more' => ['Support/CohortHosts.php', fn () => endsForCohort(), fn () => app(SetsCohortHosts::class)->set($owner(), Cohort::query()->sole(), ['hosts' => [test()->c['admin']->cuid]]), true],
        'another host comes to a cohort' => ['Support/CohortHosts.php', fn () => endsForCohort(), fn () => app(SetsCohortHosts::class)->set($owner(), Cohort::query()->sole(), ['hosts' => [test()->c['member']->cuid, test()->c['admin']->cuid]]), false],
        'a person leaves a cohort' => ['Support/CohortPeople.php', fn () => endsForCohort(asHost: false), fn () => app(EntersCohorts::class)->leave($member(), Cohort::query()->sole()), true],
        'a host takes a person out of a cohort' => ['Support/CohortPeople.php', fn () => endsForCohort(asHost: false), fn () => app(KeepsCohortPlaces::class)->takeOut($owner(), Cohort::query()->sole(), test()->c['member']->cuid), true],
        'a cohort is deleted' => ['Actions/Cohorts/DeleteCohort.php', fn () => endsForCohort(), fn () => app(DeletesCohorts::class)->delete($owner(), Cohort::query()->sole()), true],
        'a community changes its visibility' => ['Actions/Communities/UpdateCommunity.php', $nothing, fn () => app(UpdatesCommunities::class)->update($owner(), test()->community, ['visibility' => 'public']), false],
        'a member blocks another one' => ['Actions/Users/BlockMember.php', $nothing, fn () => app(BlocksMembers::class)->block(test()->c['host'], $member()), false],
        'a member hides their online status' => ['Actions/Users/UpdateOnlineStatus.php', $nothing, fn () => app(UpdatesOnlineStatus::class)->update($member(), ['show_online_status' => false]), false],
        'a member leaves a group conversation' => ['Actions/Conversations/LeaveConversation.php', $nothing, function () use ($member) {
            $conversation = Conversation::create(['community_id' => test()->community->id, 'created_by' => test()->c['host']->id]);
            $conversation->participants()->attach([test()->c['host']->id, test()->c['member']->id, test()->c['admin']->id]);
            app(LeavesConversations::class)->leave($member(), $conversation);
        }, false],
    ];
}

/**
 * The cases where a sign-in ends: the file and the change. The right stays, and the person takes a new place where they are signed in
 *
 * @return array<string, array{string, Closure}>
 */
function endsWithTheSignIn(): array
{
    return [
        'a sign-out' => ['Listeners/EndLiveConnectionsAtSignOut.php', function (): void {
            newBrowser();
            test()->post('/login', ['email' => test()->c['member']->email, 'password' => 'password'])->assertRedirect();
            app('auth')->forgetGuards();
            test()->post('/logout')->assertRedirect();
        }],
        'the other browsers are signed out' => ['Actions/Auth/EndOtherSessions.php', fn () => app(EndsOtherSessions::class)->endFor(User::query()->findOrFail(test()->c['member']->id))],
        'a takeover of an account that was never verified' => ['Actions/Auth/TakeOverUnverifiedAccount.php', function (): void {
            DB::table('users')->where('id', test()->c['member']->id)->update(['email_verified_at' => null]);
            $member = User::query()->findOrFail(test()->c['member']->id);
            app(TakesOverUnverifiedAccounts::class)->takeOver($member, KnowiiAddressProof::SignInLink, $member->email);
        }],
    ];
}

/**
 * The member is in the group by a rule of the provider
 */
function endsWithEntitlement(): void
{
    entConfigure([test()->community->slug]);
    endsForPaid([]);
    entIdentity(test()->c['member']);
    AccessGroupRule::query()->create(['access_group_id' => test()->paid->id, 'entitlement_key' => 'example.paid']);
    UserEntitlement::query()->create(['user_id' => test()->c['member']->id, 'issuer' => ENT_ISSUER, 'key' => 'example.paid']);
    app(SyncsEntitlementRules::class)->syncMember(User::query()->findOrFail(test()->c['member']->id));
}

test('each caller of LiveConnections has a case here', function () {
    $callers = [];
    foreach (applicationPhpFiles(app_path()) as $file) {
        $name = ltrim(substr($file, strlen(app_path())), '/');
        if ($name !== 'Support/LiveConnections.php' && preg_match('/LiveConnections::end\w*\(/', (string) file_get_contents($file)) === 1) {
            $callers[] = $name;
        }
    }
    $cases = array_unique([...array_column(endsThroughLiveConnections(), 0), ...array_column(endsWithTheSignIn(), 0), 'Actions/DeleteUser.php']);

    expect(array_values($cases))->toEqualCanonicalizing($callers);
});

test('an access that goes takes the person out of the room, and another change leaves them there', function (string $file, Closure $before, Closure $change, bool $goesOut, string $person = 'member') {
    $before();
    roomOpen();
    roomEnter('host');
    $place = roomEnter($person);
    $both = $person === 'admin' ? ['admin', 'host'] : ['host', $person];
    expect(roomPeople())->toBe($both);
    $this->travel(5)->seconds();

    $change();

    if ($goesOut) {
        // The host goes too when nobody is in the group any more
        $left = Gate::forUser(User::query()->findOrFail($this->c['host']->id))->allows('joinRoom', EventModel::query()->sole()) ? ['host'] : [];
        expect(roomPeople())->toBe($left, $this->dataName())->and($this->media->join($place))->toBe(401);
        expect(roomCall('POST', '/place', $person)->status())->toBeIn([403, 404]);
    } else {
        expect(roomPeople())->toBe($both)->and($this->media->join($place))->toBeIn([101, 401]);
        roomCall('POST', '/place', $person)->assertCreated();
    }
})->with(fn (): array => endsThroughLiveConnections());

test('a sign-in that ends takes the person out of the room, and a new one lets them in again', function (string $file, Closure $change) {
    roomOpen();
    roomEnter('host');
    $place = roomEnter('member');
    $this->travel(5)->seconds();

    $change();
    expect(roomPeople())->toBe(['host'])->and($this->media->join($place))->toBe(401);

    $this->travel(5)->seconds();
    roomEnter('member');
    // The next checks see the new sign-in, and leave them there
    $this->artisan('rooms:settle')->assertSuccessful();
    expect(roomPeople())->toBe(['host', 'member']);
})->with(fn (): array => endsWithTheSignIn());

test('whoever loses the access or the sign-in is out of their small group as fast, and no place of before opens a room', function (Closure $before, Closure $change, string $person = 'member') {
    $before();
    $session = roomOpen();
    roomEnter('owner');
    $places = [roomGoTo($person, null)];
    roomGroups($session, [$person, 'owner']);
    $places[] = roomGoTo($person, 1);
    expect(roomsWith($person))->toBe([0, 1]);
    $this->travel(5)->seconds();
    $change();

    expect(roomsWith($person))->toBe([])->and(array_map($this->media->join(...), $places))->each->toBeIn([401, 404])
        ->and(RoomNote::read($session)[$this->c[$person]->cuid]['given'] ?? null)->toBeNull();
})->with(function (): array {
    $ways = array_filter(endsThroughLiveConnections(), static fn (array $way): bool => $way[3] && ($way[4] ?? '') !== 'owner');

    return [...array_map(static fn (array $way): array => [$way[1], $way[2], $way[4] ?? 'member'], $ways), ...array_map(static fn (array $way): array => [static fn () => null, $way[1]], endsWithTheSignIn())];
});

test('a place that was given and not used yet ends with the access and with the sign-in too', function (Closure $change) {
    roomOpen();
    $place = roomCall('POST', '/place', 'member')->assertCreated()->json('data.token');
    $this->travel(5)->seconds();
    $change->call($this);

    expect($this->media->join($place))->toBe(401);
})->with([
    'the access' => [fn () => app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->community, $this->c['member']->cuid)],
    'the sign-in' => [fn () => app(EndsOtherSessions::class)->endFor(User::query()->findOrFail($this->c['member']->id))],
]);

test('a deleted account is out of the rooms of the others, and its own communities end theirs', function () {
    roomOpen();
    roomEnter('host');
    roomEnter('member');
    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['member']->id), ['password' => 'password']);
    expect(roomPeople())->toBe(['host']);

    // The owner of the community deletes the account and the community
    $name = RoomSession::query()->sole()->room_name;
    DB::table('community_members')->where('community_id', $this->community->id)->delete();
    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['owner']->id), ['password' => 'password']);
    expect(Community::query()->whereKey($this->community->id)->exists())->toBeFalse()
        ->and(array_column($this->media->rooms(), 'name'))->not->toContain($name);
});

test('what changes who may join the event is asked again at once', function (Closure $before, Closure $change, array $left, string $person = 'member') {
    $before->call($this);
    roomOpen();
    roomEnter('owner');
    $place = roomEnter($person);
    $this->travel(5)->seconds();

    $change->call($this);
    expect(roomPeople())->toBe($left);
    if (! in_array($person, $left, true)) {
        expect($this->media->join($place))->toBeIn([401, 404]);
        roomCall('POST', '/place', $person)->assertNotFound();
    }
})->with([
    'the Yes becomes a No' => [fn () => endsForYes(), fn () => app(AnswersEvents::class)->answer(User::query()->findOrFail($this->c['member']->id), $this->event, ['answer' => 'no']), ['owner']],
    'the answer is cleared' => [fn () => endsForYes(), fn () => app(AnswersEvents::class)->clear(User::query()->findOrFail($this->c['member']->id), $this->event), ['owner']],
    'a No in an event for every member' => [fn () => null, fn () => app(AnswersEvents::class)->answer(User::query()->findOrFail($this->c['member']->id), $this->event, ['answer' => 'no']), ['member', 'owner']],
    'the event is for the ones who said Yes now' => [fn () => null, fn () => app(UpdatesEvents::class)->update($this->c['owner'], $this->event, ['location_visibility' => 'going']), ['owner']],
    'the event is for the ones who said Yes now, and the person did' => [fn () => EventAnswer::factory()->create(['event_id' => $this->event->id, 'community_id' => $this->event->community_id, 'user_id' => $this->c['member']->id, 'answer' => 'yes']), fn () => app(UpdatesEvents::class)->update($this->c['owner'], $this->event, ['location_visibility' => 'going']), ['member', 'owner']],
    'another host' => [fn () => endsForYes([]), fn () => app(UpdatesEvents::class)->update($this->c['owner'], $this->event, ['host_cuid' => $this->c['admin']->cuid]), ['owner'], 'host'],
    'another owner of the community' => [fn () => endsForYes([]), fn () => givesCommunity($this->c['owner'], $this->community, $this->c['admin']), ['admin', 'owner'], 'admin'],
]);

test('an event without a room any more ends the session, for everybody at once', function (Closure $change, ?KnowiiRoomEndReason $reason) {
    $session = roomOpen();
    $place = roomEnter('member');
    $this->travel(5)->seconds();
    $change->call($this);

    expect(RoomSession::query()->whereKey($session->id)->first()?->end_reason)->toBe($reason)
        ->and($this->media->rooms())->toBe([])
        ->and($this->media->join($place))->toBe(404);
    if (EventModel::query()->exists()) {
        roomCall('POST', '/place', 'member')->assertNotFound();
    }
})->with([
    'cancelled' => [fn () => app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']), KnowiiRoomEndReason::Event],
    'a draft again' => [fn () => app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'draft']), KnowiiRoomEndReason::Event],
    'another address' => [fn () => app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['meeting_url' => 'https://meet.example.com/a']), KnowiiRoomEndReason::Event],
    'no room' => [fn () => app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['has_room' => false]), KnowiiRoomEndReason::Event],
    'deleted by its host' => [fn () => app(DeletesEvents::class)->delete($this->c['host'], $this->event), null],
    'deleted by the team with a rule' => [fn () => app(DeletesEvents::class)->delete($this->c['owner'], $this->event, ['ground' => 'policy_harassment', 'note' => 'It insults a member.']), null],
    'the space is deleted' => [fn () => app(DeletesSpaces::class)->delete($this->c['owner'], $this->space), null],
    'the community is deleted' => [fn () => app(DeletesCommunities::class)->delete($this->c['owner'], $this->community), null],
]);

test('a change that is undone ends nothing', function () {
    roomOpen();
    roomEnter('member');
    $calls = count($this->media->calls);
    try {
        DB::transaction(function (): void {
            app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->community, $this->c['member']->cuid);
            app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
            // Nothing leaves before the commit
            expect(count($this->media->calls))->toBe(2 + 3);
            throw new RuntimeException('undone');
        });
    } catch (RuntimeException) {
        // As a request that fails after the change
    }

    expect(count($this->media->calls))->toBe($calls)
        ->and(roomPeople())->toBe(['member'])
        ->and(RoomSession::query()->open()->count())->toBe(1);
});

test('a place that a program got with an API token ends with the token', function (Closure $change, bool $goesOut) {
    roomOpen();
    roomEnter('host');
    $member = User::query()->findOrFail($this->c['member']->id);
    $token = $member->createToken('A program', ['rooms:join', 'events:read'], now()->addHour());
    app('auth')->forgetGuards();
    $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    $place = $this->withToken($token->plainTextToken)->postJson($path)->assertCreated()->json('data.token');
    $this->flushHeaders();
    expect($this->media->join($place))->toBe(101);
    $this->travel(5)->seconds();

    app('auth')->forgetGuards();
    $change->call($this, $member, $token->accessToken->id);

    expect(roomPeople())->toBe($goesOut ? ['host'] : ['host', 'member']);
    if ($goesOut) {
        expect($this->media->join($place))->toBe(401);
        // The person is a member as before, and comes in with the browser
        $this->travel(5)->seconds();
        roomEnter('member');
        $this->artisan('rooms:settle');
        expect(roomPeople())->toBe(['host', 'member']);
    }
})->with([
    'deleted' => [fn (User $member, int $id) => $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])->delete('/user/api-tokens/'.$id)->assertRedirect(), true],
    'without the ability any more' => [fn (User $member, int $id) => $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])->put('/user/api-tokens/'.$id, ['permissions' => ['events:read']])->assertRedirect(), true],
    'with one ability less, and still this one' => [fn (User $member, int $id) => $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])->put('/user/api-tokens/'.$id, ['permissions' => ['rooms:join']])->assertRedirect(), false],
    'at its end' => [function () {
        // Each minute on a server: the note of the room remembers the token of a person who is there
        foreach (range(1, 6) as $time) {
            expect(roomPeople())->toBe(['host', 'member']);
            $this->travel(10)->minutes();
            $this->artisan('rooms:settle');
        }
    }, true],
]);

test('a change for a community of 5,000 members is one job for the room, and the job reads the people of the room only', function () {
    $session = roomOpen();
    // Nobody here runs the room. The job looks for one and stops at the first: with the host there, the number of its queries would
    // depend on the order in which the database gives the two people
    roomEnter('member');
    roomEnter('other');
    $now = now();
    foreach (array_chunk(range(1, 5_000), 1_000) as $numbers) {
        DB::table('users')->insert(array_map(static fn (int $number): array => ['cuid' => 'crowd'.$number, 'name' => 'Crowd', 'username' => 'crowd-'.$number, 'email' => "crowd-{$number}@example.com", 'created_at' => $now, 'updated_at' => $now], $numbers));
    }
    DB::insert("insert into community_members (cuid, community_id, user_id, role, created_at, updated_at) select cuid, ?, id, 'member', now(), now() from users where cuid like 'crowd%'", [$this->community->id]);
    // The queries of one run of the job, and the rows that they give, with a model or without one
    $workOfTheJob = function () use ($session): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        (new CheckRoomPlaces($session->cuid))->handle();
        DB::disableQueryLog();

        $queries = DB::getQueryLog();
        $reads = array_filter($queries, static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'));

        return ['queries' => count($queries), 'rows' => array_sum(array_map(static fn (array $query): int => count(DB::select($query['query'], $query['bindings'])), $reads))];
    };
    expect($this->community->users()->count())->toBeGreaterThan(5_000);

    Queue::fake([CheckRoomPlaces::class]);
    app(UpdatesCommunities::class)->update($this->c['owner'], $this->community, ['visibility' => 'public']);
    Queue::assertPushed(CheckRoomPlaces::class, 1);

    (new CheckRoomPlaces($session->cuid))->handle();
    $this->media->calls = [];
    $withTheCrowd = $workOfTheJob();
    expect($this->media->calls)->toBe(['people'])
        ->and($withTheCrowd['queries'])->toBeLessThan(30)
        ->and($withTheCrowd['rows'])->toBeGreaterThan(0)->toBeLessThan(40);
    DB::table('users')->where('cuid', 'like', 'crowd%')->delete();
    expect($workOfTheJob())->toBe($withTheCrowd);
});
