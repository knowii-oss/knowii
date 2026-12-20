<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Users\UpdatesMemberListVisibility;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Http\Controllers\Inertia\CommunityInvitationController;
use App\Http\Controllers\Inertia\InviteLinkController;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\InvitationImports\InvitationCsv;
use App\Support\InvitationImports\InvitationCsvRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/*
 * An invitation carries the choice "hidden from the member list" of the import of an audience file (#1396, ADR 0079,
 * ADR 0063 decisions 22 to 25): the row and the invitation keep it, the join hides the person, and only an import
 * sets it. The choice that an invitation carries applies at every way to join, and a new invitation for the same
 * address keeps it.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19T10:00:00Z'));
    Queue::fake();
    Mail::fake();
    // The caps and the budget of the test, not those of the environment
    config([
        'mail.invitations.per_community_per_day' => 1000,
        'mail.invitations.per_account_per_day' => 1000,
        'mail.invitations.per_instance_per_day' => 1000,
        'mail.budget.monthly_quota' => null,
    ]);
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->forceFill(['name' => 'Qxcarry Example', 'slug' => 'qxcarry-example'])->save();
    $this->owner = $this->c['owner'];
});

/**
 * A sent import of these records, as the import of an audience file makes it
 *
 * @param  list<InvitationCsvRecord>  $records
 */
function carryImport(User $owner, Community $community, array $records): InvitationImport
{
    $import = app(CreatesInvitationImports::class)->create($owner, $community, $records, []);
    app(ConfirmsInvitationImports::class)->confirm($owner, $import);

    return $import->refresh();
}

function carryAcceptUrl(CommunityInvitation $invitation): string
{
    return URL::temporarySignedRoute('community-invitations.accept', $invitation->expiresAt(), ['invitation' => $invitation]);
}

function carryInvitation(Community $community, string $email): CommunityInvitation
{
    return CommunityInvitation::query()->where('community_id', $community->id)->where('email', $email)->sole();
}

test('the column of the invitation and of the row of an import is false by default (#1396)', function () {
    expect(Schema::hasColumn('community_invitations', 'hidden_from_member_list'))->toBeTrue()
        ->and(Schema::hasColumn('invitation_import_rows', 'hidden_from_member_list'))->toBeTrue();

    $invitation = $this->community->communityInvitations()->create(['email' => 'qx-plain@example.com', 'role' => KnowiiCommunityMemberRole::Member]);

    expect($invitation->refresh()->hidden_from_member_list)->toBeFalse();
});

test('a record that carries the choice keeps it on its row and on its invitation; another record does not (#1396)', function () {
    $import = carryImport($this->owner, $this->community, [
        new InvitationCsvRecord(rowNumber: 2, email: 'qx-hidden@example.com', hiddenFromMemberList: true),
        new InvitationCsvRecord(rowNumber: 3, email: 'qx-shown@example.com'),
    ]);

    $rows = $import->rows()->orderBy('row_number')->get();
    expect($rows->pluck('hidden_from_member_list')->all())->toBe([true, false])
        ->and($rows->pluck('outcome')->map->value->all())->toBe(['queued', 'queued'])
        ->and(carryInvitation($this->community, 'qx-hidden@example.com')->hidden_from_member_list)->toBeTrue()
        ->and(carryInvitation($this->community, 'qx-shown@example.com')->hidden_from_member_list)->toBeFalse();
});

test('a file of the screens never carries the choice: a column of that name is ignored (#1396)', function () {
    $result = InvitationCsv::parse("email,hidden_from_member_list\nqx-file@example.com,true\n");
    $import = carryImport($this->owner, $this->community, $result->records);

    expect($result->ignoredColumns)->toBe(['hidden_from_member_list'])
        ->and($import->rows()->sole()->hidden_from_member_list)->toBeFalse()
        ->and(carryInvitation($this->community, 'qx-file@example.com')->hidden_from_member_list)->toBeFalse();
});

test('a single invitation never carries the choice, also when the request names it (#1396)', function () {
    $this->actingAs($this->owner)
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_INVITATIONS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), [
            'email' => 'qx-single@example.com',
            'role' => 'member',
            'hidden_from_member_list' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.hidden_from_member_list', false);

    expect(carryInvitation($this->community, 'qx-single@example.com')->hidden_from_member_list)->toBeFalse();
});

test('the join of an invitation that carries the choice hides the new member and says so (#1396)', function () {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: true)]);
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);
    expect($ada->showsInMemberList())->toBeTrue();

    $this->actingAs($ada)->get(carryAcceptUrl(carryInvitation($this->community, 'qx-ada@example.com')))
        ->assertRedirect(route('communities.show', ['communitySlug' => $this->community->slug]))
        ->assertSessionHas('flash.banner', 'Welcome to Qxcarry Example. In the tool that this community used before, you chose to be hidden from its member list. So you are hidden from the member lists of all your communities here. You can change this in your profile.')
        ->assertSessionHas('flash.banner', 'Welcome to Qxcarry Example. '.CommunityInvitationController::HIDDEN_FROM_MEMBER_LIST)
        // The message stays until the person closes it
        ->assertSessionHas('flash.bannerSticky', true)
        // A link to the switch of the profile (#1795)
        ->assertSessionHas('flash.bannerAction', ['label' => 'Open the member list setting', 'href' => '/user/profile#member-list']);

    expect($ada->refresh()->show_in_member_list)->toBeFalse()
        ->and($ada->belongsToCommunity($this->community))->toBeTrue();
});

test('the join of an invitation without the choice changes no switch, and says nothing more (#1396)', function (bool $shown) {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-grace@example.com')]);
    $grace = User::factory()->withUserProfile()->create(['email' => 'qx-grace@example.com', 'show_in_member_list' => $shown]);

    $this->actingAs($grace)->get(carryAcceptUrl(carryInvitation($this->community, 'qx-grace@example.com')))
        ->assertSessionHas('flash', ['banner' => 'Welcome to Qxcarry Example', 'bannerStyle' => 'success']);

    expect($grace->refresh()->show_in_member_list)->toBe($shown);
})->with([true, false]);

test('the join of an invitation that carries the choice says nothing more to a person who was hidden already (#1396)', function () {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-grace@example.com', hiddenFromMemberList: true)]);
    $grace = User::factory()->withUserProfile()->create(['email' => 'qx-grace@example.com', 'show_in_member_list' => false]);

    $this->actingAs($grace)->get(carryAcceptUrl(carryInvitation($this->community, 'qx-grace@example.com')))
        ->assertSessionHas('flash', ['banner' => 'Welcome to Qxcarry Example', 'bannerStyle' => 'success']);

    expect($grace->refresh()->show_in_member_list)->toBeFalse();
});

test('a person who is a member already keeps their own choice when they accept an invitation that carries it (#1396)', function () {
    $member = $this->c['member'];
    $member->forceFill(['email' => 'qx-member@example.com'])->save();
    $invitation = $this->community->communityInvitations()->create(['email' => 'qx-member@example.com', 'role' => KnowiiCommunityMemberRole::Member]);
    $invitation->forceFill(['hidden_from_member_list' => true])->save();

    app(AcceptsCommunityInvitations::class)->accept($member, $invitation);

    expect($member->refresh()->show_in_member_list)->toBeTrue();
});

test('the choice that an invitation carries applies at every way to join (#1396)', function (string $way) {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: true)]);
    $ada = User::factory()->withUserProfile()->create(['email' => 'QX-Ada@example.com']);

    match ($way) {
        'the mail link' => app(AcceptsCommunityInvitations::class)->accept($ada, carryInvitation($this->community, 'qx-ada@example.com')),
        'an invite link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($ada, InviteLink::factory()->create(['community_id' => $this->community->id])->token),
        'an open join' => (function () use ($ada) {
            $this->community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Open])->save();

            return app(JoinsCommunities::class)->join($ada, $this->community->refresh());
        })(),
    };

    expect($ada->refresh()->belongsToCommunity($this->community))->toBeTrue()
        ->and($ada->show_in_member_list)->toBeFalse();
})->with(['the mail link', 'an invite link', 'an open join']);

test('an imported invitation that carries the choice gives the marked groups and the choice at every way to join, and the groups of its row through the mail link (#1398)', function (string $way, array $groups) {
    AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxcarry Free', 'for_new_members' => true]);
    AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxcarry Paid']);
    $cohort = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxcarry Cohort']);
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', accessGroups: 'Qxcarry Paid', hiddenFromMemberList: true)]);
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);

    match ($way) {
        'the mail link' => app(AcceptsCommunityInvitations::class)->accept($ada, carryInvitation($this->community, 'qx-ada@example.com')),
        'an invite link' => (function () use ($ada, $cohort) {
            $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
            $link->accessGroups()->attach($cohort->id);

            return app(JoinsCommunitiesThroughInviteLinks::class)->join($ada, $link->token);
        })(),
        'an open join' => (function () use ($ada) {
            $this->community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Open])->save();

            return app(JoinsCommunities::class)->join($ada, $this->community->refresh());
        })(),
    };

    $given = DB::table('access_group_members')
        ->join('access_groups', 'access_groups.id', '=', 'access_group_members.access_group_id')
        ->where('access_group_members.user_id', $ada->id)
        ->where('access_group_members.manual', true)
        ->orderBy('access_groups.name')
        ->pluck('access_groups.name')
        ->all();
    expect($given)->toBe($groups)
        ->and($ada->refresh()->belongsToCommunity($this->community))->toBeTrue()
        ->and($ada->show_in_member_list)->toBeFalse();
})->with([
    'the mail link' => ['the mail link', ['Qxcarry Free', 'Qxcarry Paid']],
    'an invite link' => ['an invite link', ['Qxcarry Cohort', 'Qxcarry Free']],
    'an open join' => ['an open join', ['Qxcarry Free']],
]);

test('the choice that an invitation carries applies once, at the first join (#1396)', function () {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: true)]);
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);
    app(JoinsCommunitiesThroughInviteLinks::class)->join($ada, InviteLink::factory()->create(['community_id' => $this->community->id])->token);
    expect($ada->refresh()->show_in_member_list)->toBeFalse()
        ->and(carryInvitation($this->community, 'qx-ada@example.com')->hidden_from_member_list)->toBeFalse();

    // The person shows themself, leaves, and joins again
    app(UpdatesMemberListVisibility::class)->update($ada, ['show_in_member_list' => true]);
    app(LeavesCommunities::class)->leave($ada, $this->community);
    $this->community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    app(JoinsCommunities::class)->join($ada->refresh(), $this->community->refresh());

    expect($ada->refresh()->belongsToCommunity($this->community))->toBeTrue()
        ->and($ada->show_in_member_list)->toBeTrue();
});

test('the open join answers whether the join hid the person (#1396)', function (bool $carried) {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: $carried)]);
    $this->community->forceFill(['join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);

    $this->actingAs($ada)
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERSHIP, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))
        ->assertCreated()
        ->assertJsonPath('metadata.hidden_from_member_list', $carried);
})->with(['carried' => true, 'not carried' => false]);

test('the join by an invite link answers with one message: the welcome, or the welcome with the words of a join that hid the person; the API with its field (#1396, #1795)', function () {
    carryImport($this->owner, $this->community, [
        new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: true),
        new InvitationCsvRecord(rowNumber: 3, email: 'qx-grace@example.com', hiddenFromMemberList: true),
        new InvitationCsvRecord(rowNumber: 4, email: 'qx-linus@example.com'),
    ]);
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);
    $grace = User::factory()->withUserProfile()->create(['email' => 'qx-grace@example.com']);
    $linus = User::factory()->withUserProfile()->create(['email' => 'qx-linus@example.com']);

    $this->actingAs($linus)->withSession([InviteLinkController::SESSION_KEY => $link->token_hash])
        ->post(route('invite-links.join'), ['community' => $this->community->cuid])
        ->assertSessionHas('flash', ['banner' => 'Welcome to Qxcarry Example', 'bannerStyle' => 'success']);

    $this->actingAs($ada)->withSession([InviteLinkController::SESSION_KEY => $link->token_hash])
        ->post(route('invite-links.join'), ['community' => $this->community->cuid])
        ->assertRedirect(route('communities.show', ['communitySlug' => $this->community->slug]))
        ->assertSessionHas('flash.banner', 'Welcome to Qxcarry Example. '.CommunityInvitationController::HIDDEN_FROM_MEMBER_LIST)
        ->assertSessionHas('flash.bannerSticky', true)
        ->assertSessionHas('flash.bannerAction.href', '/user/profile#member-list');

    $this->actingAs($grace)
        ->postJson(ApiRoutes::path(ApiRoutes::INVITE_LINK_MEMBERSHIP, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]))
        ->assertCreated()
        ->assertJsonPath('metadata.hidden_from_member_list', true);
});

test('a join by another way with an invitation that does not carry the choice changes no switch (#1396)', function () {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com')]);
    $ada = User::factory()->withUserProfile()->create(['email' => 'qx-ada@example.com']);

    app(JoinsCommunitiesThroughInviteLinks::class)->join($ada, InviteLink::factory()->create(['community_id' => $this->community->id])->token);

    expect($ada->refresh()->show_in_member_list)->toBeTrue();
});

test('a new invitation for the same address keeps the choice: by the page or the API, also of an expired invitation (#1396)', function (bool $expired) {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: true)]);
    if ($expired) {
        $this->travel(CommunityInvitation::VALIDITY_DAYS + 1)->days();
    }

    $this->actingAs($this->owner)
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_INVITATIONS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), ['email' => 'QX-ADA@example.com', 'role' => 'member'])
        ->assertCreated()
        ->assertJsonPath('data.hidden_from_member_list', true);

    expect(carryInvitation($this->community, 'qx-ada@example.com')->hidden_from_member_list)->toBeTrue();
})->with(['pending' => false, 'expired' => true]);

test('a file of the screens that replaces an expired invitation that carries the choice keeps it (#1396)', function () {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-ada@example.com', hiddenFromMemberList: true)]);
    $this->travel(CommunityInvitation::VALIDITY_DAYS + 1)->days();

    $import = carryImport($this->owner, $this->community, InvitationCsv::parse("email\nqx-ada@example.com\nqx-new@example.com\n")->records);

    expect($import->rows()->orderBy('row_number')->pluck('outcome')->map->value->all())->toBe(['queued', 'queued'])
        ->and(carryInvitation($this->community, 'qx-ada@example.com')->hidden_from_member_list)->toBeTrue()
        ->and(carryInvitation($this->community, 'qx-new@example.com')->hidden_from_member_list)->toBeFalse();
});

test('the pending invitations and the rows of an import give the choice to their readers (#1396)', function () {
    $import = carryImport($this->owner, $this->community, [
        new InvitationCsvRecord(rowNumber: 2, email: 'qx-hidden@example.com', hiddenFromMemberList: true),
        new InvitationCsvRecord(rowNumber: 3, email: 'qx-shown@example.com'),
    ]);

    $invitations = $this->actingAs($this->owner)
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_INVITATIONS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))
        ->assertOk()
        ->json('data');
    $byEmail = collect($invitations)->keyBy('email');

    expect($byEmail['qx-hidden@example.com']['hidden_from_member_list'])->toBeTrue()
        ->and($byEmail['qx-shown@example.com']['hidden_from_member_list'])->toBeFalse();

    $this->actingAs($this->owner)
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_INVITATION_IMPORT_ROWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_INVITATION_IMPORT => $import->cuid]))
        ->assertOk()
        ->assertJsonPath('data.0.hidden_from_member_list', true)
        ->assertJsonPath('data.1.hidden_from_member_list', false);
});
