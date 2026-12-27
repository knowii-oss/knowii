<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Jobs\EndLiveConnections;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\CommunityInvitation;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\AcceptedInvitation;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\InvitationGrants;
use App\Support\JoinedThroughLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * An invitation and an invite link with a length (#1452, ADR 0088): the access counts from the join. A person gets one length
 * for each group, also after a leave and a new join. A manager can always give the group again by hand.
 */

beforeEach(function () {
    Mail::fake();
    $this->travelTo('2027-01-04T10:00:00Z');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxlength Club']);
    $this->person = $this->c['outsider'];
    $this->person->forceFill(['time_zone' => 'Europe/Brussels'])->save();
});

/**
 * An invitation for the person. A member can have one too: it was sent before they came in another way
 *
 * @param  array<string, mixed>  $input
 */
function invited(array $input = [], ?User $person = null): CommunityInvitation
{
    if (test()->community->users()->whereKey(($person ?? test()->person)->id)->exists()) {
        $invitation = test()->community->communityInvitations()->make(['email' => ($person ?? test()->person)->email, 'role' => 'member']);
        $invitation->forceFill(['access_days' => $input['access_days'] ?? null, 'invited_by_id' => test()->c['owner']->id])->save();
        $invitation->accessGroups()->attach(AccessGroup::query()->whereIn('cuid', $input['access_groups'] ?? [test()->group->cuid])->pluck('id'));

        return $invitation;
    }
    test()->actingAs(test()->c['owner'])->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_INVITATIONS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]), [
        'email' => ($person ?? test()->person)->email, 'role' => 'member', 'access_groups' => [test()->group->cuid], ...$input,
    ])->assertSuccessful();

    return test()->community->communityInvitations()->latest('id')->firstOrFail();
}

function accepted(CommunityInvitation $invitation): AcceptedInvitation
{
    return app(AcceptsCommunityInvitations::class)->accept(User::query()->findOrFail(test()->person->id), $invitation);
}

function linkWith(?int $days): InviteLink
{
    $link = InviteLink::factory()->create(['community_id' => test()->community->id, 'access_days' => $days]);
    $link->accessGroups()->attach(test()->group);

    return $link;
}

function joined(InviteLink $link): JoinedThroughLink
{
    return app(JoinsCommunitiesThroughInviteLinks::class)->join(User::query()->findOrFail(test()->person->id), $link->token);
}

function leaves(): void
{
    app(LeavesCommunities::class)->leave(User::query()->findOrFail(test()->person->id), test()->community->refresh());
}

/**
 * The end of each open reason of the person
 *
 * @return list<?string>
 */
function endsOfThePerson(): array
{
    return AccessGroupGrant::query()->where('user_id', test()->person->id)->whereNull('ended_at')->orderBy('id')->get()
        ->map(static fn (AccessGroupGrant $grant): ?string => $grant->ends_at?->toIso8601ZuluString())->all();
}

function inviteLinks(string $method, array $input, ?InviteLink $link = null): TestResponse
{
    $path = $link === null
        ? ApiRoutes::path(ApiRoutes::COMMUNITY_INVITE_LINKS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid])
        : ApiRoutes::path(ApiRoutes::COMMUNITY_INVITE_LINK, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_INVITE_LINK => $link->cuid]);

    return test()->actingAs(test()->c['owner'])->json($method, $path, $input);
}

test('the days count from the join, until the end of the last day for the person, whatever the date of the invitation', function (string $way) {
    $way === 'an invitation' ? $invitation = invited(['access_days' => 30]) : $link = linkWith(30);
    // Still 4 January in UTC, already 5 January for the person
    $this->travelTo('2027-01-06T23:30:00Z');

    $result = $way === 'an invitation' ? accepted($invitation) : joined($link);

    expect($result->hadAccess)->toBe([])
        ->and(endsOfThePerson())->toBe(['2027-02-06T22:59:59Z'])
        ->and(AccessGroupGrant::query()->sole()->only(['access_days']))->toBe(['access_days' => 30])
        ->and(AccessGroupGrant::query()->sole()->kind->value)->toBe($way === 'an invitation' ? 'invitation' : 'invite_link')
        ->and(AccessGroupMember::query()->count())->toBe(1);
})->with(['an invitation', 'an invite link']);

test('a leave and a new join do not start the days again', function (string $way, string $goes, string $back) {
    $way === 'an invitation' ? accepted(invited(['access_days' => 30])) : joined(linkWith(30));
    $this->travelTo($back);
    if ($goes === 'a leave') {
        $this->travelTo('2027-01-10T10:00:00Z');
        leaves();
        expect(AccessGroupMember::query()->count())->toBe(0)
            ->and(AccessGroupGrant::query()->sole()->ended_at?->toIso8601ZuluString())->toBe('2027-01-10T10:00:00Z');
        $this->travelTo($back);
    } else {
        // Their access ended, then they leave
        $this->artisan('access:settle');
        leaves();
        expect(AccessGroupGrant::query()->sole()->ended_at?->toIso8601ZuluString())->toBe('2027-02-03T22:59:59Z');
    }

    $result = $way === 'an invitation' ? accepted(invited(['access_days' => 90])) : joined(linkWith(365));

    $at = $goes === 'a leave' ? '2027-01-10T10:00:00+00:00' : '2027-02-03T22:59:59+00:00';
    expect(endsOfThePerson())->toBe([])
        ->and(AccessGroupMember::query()->count())->toBe(0)
        ->and($this->community->users()->whereKey($this->person->id)->exists())->toBeTrue()
        ->and($result->hadAccess)->toBe([['group' => ['cuid' => $this->group->cuid, 'name' => 'Qxlength Club'], 'state' => 'had', 'at' => $at]]);
})->with(['an invitation', 'an invite link'])->with([
    ['a leave', '2027-01-20T10:00:00Z'],
    ['a leave', '2027-12-20T10:00:00Z'],
    ['the end', '2027-06-20T10:00:00Z'],
]);

test('"Your access" says that an access for a number of days does not come back, while the person has it', function () {
    $own = fn (): array => array_map(
        static fn (array $line): array => [$line['state'], $line['once']],
        $this->actingAs(User::query()->findOrFail($this->person->id))
            ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data'),
    );
    accepted(invited(['access_days' => 30]));
    expect($own())->toBe([['holds', true]]);

    // An invitation without a length takes the end away: this access has no number of days any more
    accepted(invited());
    expect($own())->toBe([['holds', false]]);

    leaves();
    joined(linkWith(null));
    expect($own())->toBe([['holds', false]]);
    leaves();
    $this->community->users()->attach($this->person, ['role' => 'member']);
    expect($own())->toBe([['had', false]]);
});

test('"Your access" says it for the number of days only: not for an end by a manager, and also before a later start', function () {
    $own = fn (): array => array_map(
        static fn (array $line): array => [$line['state'], $line['once']],
        $this->actingAs(User::query()->findOrFail($this->person->id))
            ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data'),
    );
    accepted(invited(['access_days' => 30]));
    AccessGroupGrant::query()->update(['starts_at' => now()->addDay()]);
    expect($own())->toBe([['starts', true]]);
    AccessGroupGrant::query()->update(['starts_at' => now()]);

    leaves();
    $this->community->users()->attach($this->person, ['role' => 'member']);
    app(AddsAccessGroupMembers::class)->add($this->c['owner'], $this->group, ['member' => $this->person->cuid, 'ends_at' => now()->addMonth()->toIso8601String()]);
    expect($own())->toBe([['holds', false]]);
});

test('a person whom a manager removed from the community keeps the record too', function () {
    accepted(invited(['access_days' => 30]));

    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->community, $this->person->cuid);

    expect(AccessGroupGrant::query()->sole()->ended_at)->not->toBeNull();
    expect(accepted(invited(['access_days' => 30]))->hadAccess)->toHaveCount(1)->and(endsOfThePerson())->toBe([]);
});

test('a second length for a member gives nothing, also a longer one, and says the end that they have', function () {
    accepted(invited(['access_days' => 30]));
    $this->travelTo('2027-01-10T10:00:00Z');

    $result = accepted(invited(['access_days' => 365]));

    expect(endsOfThePerson())->toBe(['2027-02-03T22:59:59Z'])
        ->and($result->joined)->toBeFalse()
        ->and($result->hadAccess)->toBe([['group' => ['cuid' => $this->group->cuid, 'name' => 'Qxlength Club'], 'state' => 'holds', 'at' => '2027-02-03T22:59:59+00:00']]);
});

test('an invitation without a length takes the end away, and the record stays', function () {
    accepted(invited(['access_days' => 30]));
    $result = accepted(invited());

    expect(endsOfThePerson())->toBe([null])
        ->and($result->hadAccess)->toBe([])
        ->and(AccessGroupGrant::query()->sole()->access_days)->toBe(30);
    leaves();
    expect(AccessGroupGrant::query()->sole()->ended_at)->not->toBeNull();
    accepted(invited(['access_days' => 30]));
    expect(endsOfThePerson())->toBe([]);
});

test('a length never makes an access shorter', function (?string $end, ?string $after) {
    accepted(invited());
    AccessGroupGrant::query()->update(['ends_at' => $end]);

    accepted(invited(['access_days' => 30]));

    expect(endsOfThePerson())->toBe([$after]);
})->with([
    'no end' => [null, null],
    'a later end' => ['2027-06-01T10:00:00Z', '2027-06-01T10:00:00Z'],
    'an earlier end' => ['2027-01-10T10:00:00Z', '2027-02-03T22:59:59Z'],
]);

test('a manager gives the group again by hand after a length', function () {
    accepted(invited(['access_days' => 30]));
    $this->travelTo('2027-03-01T10:00:00Z');
    $this->artisan('access:settle');

    app(AddsAccessGroupMembers::class)->add($this->c['owner'], $this->group, ['member' => $this->person->cuid, 'ends_at' => '2027-04-01T10:00:00Z']);

    expect(endsOfThePerson())->toBe(['2027-04-01T10:00:00Z'])->and(reasonsFor($this->group, $this->person))->toBe(['manual']);
});

test('a leave deletes every reason without a length, also one that ended, in this community only', function () {
    accepted(invited(['access_days' => 30]));
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::rule());
    app(AddsAccessGroupMembers::class)->add($this->c['owner'], $this->group, ['member' => $this->person->cuid]);
    AccessGroupMemberships::releaseRule($this->group->id, $this->person->id);
    $other = communityWithMembers();
    $other['community']->users()->attach($this->person, ['role' => 'member']);
    $elsewhere = AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Qxlength Elsewhere']);
    inGroup($elsewhere, $this->person);

    leaves();

    expect(AccessGroupGrant::query()->where('community_id', $this->community->id)->sole()->kind->value)->toBe('invitation')
        ->and(reasonsFor($elsewhere, $this->person))->toBe(['manual']);
});

test('a leave in the minute after the end keeps the end that passed', function () {
    accepted(invited(['access_days' => 30]));
    $end = AccessGroupGrant::query()->sole()->ends_at?->toImmutable();
    $this->travelTo($end?->addSeconds(30));

    leaves();

    expect(AccessGroupGrant::query()->sole()->ended_at?->equalTo($end))->toBeTrue();
});

test('the length counts for one group and one person: another group and another person get theirs', function () {
    accepted(invited(['access_days' => 30]));
    $second = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxlength Second']);

    $result = accepted(invited(['access_days' => 10, 'access_groups' => [$this->group->cuid, $second->cuid]]));

    expect(array_column($result->hadAccess, 'group'))->toBe([['cuid' => $this->group->cuid, 'name' => 'Qxlength Club']])
        ->and(endsOfThePerson())->toBe(['2027-02-03T22:59:59Z', '2027-01-14T22:59:59Z']);
    $member = $this->c['member'];
    app(AcceptsCommunityInvitations::class)->accept($member, invited(['access_days' => 30], $member));
    expect(AccessGroupGrant::query()->where('user_id', $member->id)->sole()->ends_at?->toIso8601ZuluString())->toBe('2027-02-03T23:59:59Z');
});

test('a group of every new member has no end, also when an invitation gives it with a length', function () {
    $this->group->forceFill(['for_new_members' => true])->save();

    accepted(invited(['access_days' => 30]));

    expect(collect(endsOfThePerson())->sort()->values()->all())->toBe([null, '2027-02-03T22:59:59Z']);
});

test('after its record is gone, a person gets a length again', function () {
    accepted(invited(['access_days' => 30]));
    leaves();
    $ended = AccessGroupGrant::query()->sole()->ended_at;
    $this->travelTo($ended?->toImmutable()->addDays(364));
    $this->artisan('retention:prune');
    expect(AccessGroupGrant::query()->count())->toBe(1);
    $this->travelTo($ended?->toImmutable()->addDays(366));
    $this->artisan('retention:prune');
    expect(AccessGroupGrant::query()->count())->toBe(0);

    expect(accepted(invited(['access_days' => 30]))->hadAccess)->toBe([])->and(endsOfThePerson())->toHaveCount(1);
});

test('the record goes with the account and with the group', function (string $what) {
    accepted(invited(['access_days' => 30]));
    leaves();

    $what === 'the account' ? $this->person->delete() : $this->group->delete();

    expect(AccessGroupGrant::query()->count())->toBe(0);
})->with(['the account', 'the group']);

// ---------------------------------------------------------------------------------------------------------------------
// The length of an invitation and of a link
// ---------------------------------------------------------------------------------------------------------------------

test('an invitation keeps its length, and gives it in the list', function () {
    invited(['access_days' => 30]);

    $list = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_INVITATIONS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk();

    expect($list->json('data.0.access_days'))->toBe(30);
    // The new invitation of the address has only what this request says
    invited();
    expect($this->community->communityInvitations()->sole()->access_days)->toBeNull();
});

test('a length that cannot be is refused, on its field', function (mixed $days, ?string $message) {
    foreach (['invitation', 'link'] as $holder) {
        $input = $holder === 'invitation' ? ['email' => 'qxlength@example.com', 'role' => 'member'] : ['name' => 'Qxlength link'];
        $path = ApiRoutes::path($holder === 'invitation' ? ApiRoutes::COMMUNITY_INVITATIONS : ApiRoutes::COMMUNITY_INVITE_LINKS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
        $response = $this->actingAs($this->c['owner'])->postJson($path, [...$input, 'access_groups' => $message === null ? [$this->group->cuid] : [], 'access_days' => $days])->assertStatus(400);
        expect($response->json('errors.access_days.0'))->toBeString();
        if ($message !== null) {
            expect($response->json('errors.access_days.0'))->toBe($message);
        }
    }
    expect(CommunityInvitation::query()->count())->toBe(0)->and(InviteLink::query()->count())->toBe(0);
})->with([
    'zero' => [0, null],
    'more than a year' => [Constants::MAX_ACCESS_DAYS + 1, null],
    'half a day' => [1.5, null],
    'a word' => ['a month', null],
    'yes' => [true, null],
    'no group' => [30, InvitationGrants::DAYS_WITHOUT_GROUP],
]);

test('a link keeps its length, changes it, and loses it with its last group', function () {
    $created = inviteLinks('POST', ['name' => 'Qxlength link', 'access_groups' => [$this->group->cuid], 'access_days' => 30])->assertSuccessful();
    $link = InviteLink::query()->sole();
    expect($created->json('data.access_days'))->toBe(30);

    // A change of something else keeps it
    expect(inviteLinks('PATCH', ['name' => 'Qxlength other'], $link)->assertOk()->json('data.access_days'))->toBe(30)
        ->and(inviteLinks('PATCH', ['access_days' => 60], $link)->assertOk()->json('data.access_days'))->toBe(60)
        ->and(inviteLinks('PATCH', ['access_days' => null], $link)->assertOk()->json('data.access_days'))->toBeNull()
        ->and(inviteLinks('PATCH', ['access_days' => 365], $link)->assertOk()->json('data.access_days'))->toBe(365);

    inviteLinks('PATCH', ['access_groups' => [], 'access_days' => 10], $link)->assertStatus(400)->assertJsonPath('errors.access_days.0', InvitationGrants::DAYS_WITHOUT_GROUP);
    expect($link->refresh()->accessGroups()->count())->toBe(1)->and($link->access_days)->toBe(365);
    expect(inviteLinks('PATCH', ['access_groups' => []], $link)->assertOk()->json('data.access_days'))->toBeNull();
    inviteLinks('PATCH', ['access_days' => 10], $link)->assertStatus(400);
});

test('a change of the length changes nothing for the people who joined before', function () {
    $link = linkWith(30);
    joined($link);

    inviteLinks('PATCH', ['access_days' => 90], $link)->assertOk();

    expect(endsOfThePerson())->toBe(['2027-02-03T22:59:59Z']);
});

test('a token that may not give access groups does not change the length of a link', function () {
    $link = linkWith(30);
    Sanctum::actingAs($this->c['owner'], ['invite-links:write']);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_INVITE_LINK, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_INVITE_LINK => $link->cuid]);

    $this->patchJson($path, ['access_days' => null])->assertForbidden();
    expect($link->refresh()->access_days)->toBe(30);
    $this->patchJson($path, ['access_days' => 30, 'name' => 'Qxlength same'])->assertOk();
});

// ---------------------------------------------------------------------------------------------------------------------
// What the person reads
// ---------------------------------------------------------------------------------------------------------------------

test('a join through a link says in its answer and on the page which group gave nothing', function (string $by) {
    joined(linkWith(30));
    $this->travelTo('2027-01-10T10:00:00Z');
    leaves();
    $link = linkWith(30);
    $person = User::query()->findOrFail($this->person->id);

    if ($by === 'the API') {
        expect($this->actingAs($person)->postJson(ApiRoutes::path(ApiRoutes::INVITE_LINK_MEMBERSHIP, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]))->assertCreated()->json('metadata.had_access'))
            ->toBe([['group' => ['cuid' => $this->group->cuid, 'name' => 'Qxlength Club'], 'state' => 'had', 'at' => '2027-01-10T10:00:00+00:00']]);

        return;
    }
    $this->actingAs($person)->get('/invite/'.$link->token);
    $flash = $this->post('/invite', ['community' => $this->community->cuid])->assertRedirect()->getSession()->get('flash');
    expect($flash['banner'])->toBe("Welcome to {$this->community->name}. You had Qxlength Club until 10 January, 11:00.")->and($flash['bannerSticky'])->toBeTrue();
})->with(['the API', 'the page']);

test('the link of an invitation says the end that the member has, with its year when it is another one', function () {
    accepted(invited(['access_days' => 365]));
    $invitation = invited(['access_days' => 30]);

    $flash = $this->actingAs(User::query()->findOrFail($this->person->id))->get(URL::temporarySignedRoute('community-invitations.accept', now()->addDay(), ['invitation' => $invitation]))->assertRedirect()->getSession()->get('flash');

    expect($flash['banner'])->toBe("Welcome to {$this->community->name}. You have Qxlength Club until 4 January 2028.");
});

test('the own access says what holds, what starts, what ended in the last 30 days, and what a new join did not give again', function () {
    $access = fn (): array => array_map(static fn (array $line): array => [$line['group']['name'], $line['state'], $line['at'], array_column($line['reasons'], 'kind')],
        $this->actingAs(User::query()->findOrFail($this->person->id))->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data'));
    accepted(invited(['access_days' => 30]));
    $later = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxalater']);
    AccessGroupMemberships::give($later, $this->person, AccessReason::manual($this->c['owner']->id)->startingAt(CarbonImmutable::parse('2027-02-14T17:00:00Z')));
    $removed = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxremoved']);
    inGroup($removed, $this->person);
    expect($access())->toBe([
        ['Qxalater', 'starts', '2027-02-14T17:00:00+00:00', []],
        ['Qxlength Club', 'holds', '2027-02-03T22:59:59+00:00', ['invitation']],
        ['Qxremoved', 'holds', null, ['manual']],
    ]);
    // A removal is not the end of an access: nothing says it
    $this->travelTo('2027-01-06T10:00:00Z');
    AccessGroupMemberships::takeAway($removed, $this->person, $this->c['owner']);
    expect(array_column($access(), 0))->toBe(['Qxalater', 'Qxlength Club']);

    // In the minute before the task, and after it
    $this->travelTo('2027-02-03T23:00:10Z');
    $ended = ['Qxlength Club', 'ended', '2027-02-03T22:59:59+00:00', []];
    expect($access()[1])->toBe($ended);
    $this->artisan('access:settle');
    expect($access())->toBe([['Qxalater', 'starts', '2027-02-14T17:00:00+00:00', []], $ended]);
    $this->travelTo('2027-03-05T22:59:00Z');
    expect($access())->toContain($ended);
    $this->travelTo('2027-03-05T23:00:00Z');
    expect(array_column($access(), 1))->not->toContain('ended');

    leaves();
    accepted(invited(['access_days' => 30]));
    $had = ['Qxlength Club', 'had', '2027-02-03T22:59:59+00:00', []];
    expect($access())->toBe([$had]);
    $this->travelTo('2027-04-04T22:59:00Z');
    expect($access())->toBe([$had]);
    $this->travelTo('2027-04-04T23:00:01Z');
    expect($access())->toBe([]);
});

test('a second length in the minute after the end ends the access: the open pages of the person hear it', function () {
    accepted(invited(['access_days' => 30]));
    $this->travelTo('2027-02-03T23:00:10Z');
    $second = invited(['access_days' => 30]);
    Queue::fake();

    expect(accepted($second)->hadAccess[0]['state'])->toBe('had')
        ->and(AccessGroupMember::query()->count())->toBe(0);
    Queue::assertPushed(EndLiveConnections::class, 1);
});
