<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InvitationImport;
use App\Models\User;
use App\Support\InvitationImports\InvitationCsv;
use App\Support\InvitationImports\InvitationCsvRecord;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/*
 * An invitation carries the choice "hidden from the member list" of the import of an audience file (#1396, ADR 0079,
 * ADR 0063 decisions 22 to 25): the row and the invitation keep it, the join hides the person, and only an import
 * carries it.
 */

beforeEach(function () {
    Queue::fake();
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
        ->assertSessionHas('flash.banner', 'Welcome to Qxcarry Example. You are hidden from the member lists of your communities, as you chose before. You can change this in your profile.');

    expect($ada->refresh()->show_in_member_list)->toBeFalse()
        ->and($ada->belongsToCommunity($this->community))->toBeTrue();
});

test('the join of an invitation without the choice changes no switch, and says nothing more (#1396)', function (bool $shown) {
    carryImport($this->owner, $this->community, [new InvitationCsvRecord(rowNumber: 2, email: 'qx-grace@example.com')]);
    $grace = User::factory()->withUserProfile()->create(['email' => 'qx-grace@example.com', 'show_in_member_list' => $shown]);

    $this->actingAs($grace)->get(carryAcceptUrl(carryInvitation($this->community, 'qx-grace@example.com')))
        ->assertSessionHas('flash.banner', 'Welcome to Qxcarry Example');

    expect($grace->refresh()->show_in_member_list)->toBe($shown);
})->with([true, false]);

test('a person who is a member already keeps their own choice when they accept an invitation that carries it (#1396)', function () {
    $member = $this->c['member'];
    $member->forceFill(['email' => 'qx-member@example.com'])->save();
    $invitation = $this->community->communityInvitations()->create(['email' => 'qx-member@example.com', 'role' => KnowiiCommunityMemberRole::Member]);
    $invitation->forceFill(['hidden_from_member_list' => true])->save();

    app(AcceptsCommunityInvitations::class)->accept($member, $invitation);

    expect($member->refresh()->show_in_member_list)->toBeTrue();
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
