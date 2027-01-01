<?php

use App\ApiRoutes;
use App\Enums\KnowiiAccessReasonKind;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessNotices;
use App\Support\AccessReason;
use App\Support\AccessReasonFor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;

/*
 * Who reads the reasons for access (#1452, ADR 0088, design 4.5): the owner and the admins read everything, a moderator what a
 * list gives them, a person their own, and another member nothing. The names are markers: a test looks for them in the whole
 * answer.
 */

const REASON_ACCOUNT = 'Qxprovider Club';
const REASON_LINK = 'Qxlink September';
const REASON_GIVER = 'Qxgiver Mara';
const REASON_NOTE = 'Qxnote guest';

beforeEach(function () {
    config()->set('services.oidc.issuer', 'https://id.example.com');
    config()->set('services.oidc.client_id', 'qx-client');
    config()->set('services.oidc.client_secret', 'qx-secret');
    config()->set('services.oidc.label', REASON_ACCOUNT);
    $this->travelTo('2027-01-04T10:00:00Z');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_members' => true]]);
    $this->group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Club']);
    $this->c['admin']->update(['name' => REASON_GIVER]);
    $this->link = InviteLink::factory()->create(['community_id' => $this->community->id, 'name' => REASON_LINK]);
    $this->member = $this->c['member'];
});

function reasonsPath(string $route, ?User $member = null): string
{
    return ApiRoutes::path($route, array_filter([
        ApiRoutes::PARAM_COMMUNITY => test()->community->cuid,
        ApiRoutes::PARAM_ACCESS_GROUP => str_contains($route, 'access-groups') ? test()->group->cuid : null,
        ApiRoutes::PARAM_MEMBER => $member?->cuid,
    ]));
}

/**
 * The member with every kind of reason, in the order of the kinds, a minute apart
 */
function everyReason(): void
{
    // The reason of a cohort is for its own group only (CohortGroupsTest)
    foreach (array_filter(KnowiiAccessReasonKind::cases(), static fn (KnowiiAccessReasonKind $kind): bool => $kind !== KnowiiAccessReasonKind::Cohort) as $kind) {
        AccessGroupMemberships::give(test()->group, test()->member, match ($kind) {
            KnowiiAccessReasonKind::Manual => AccessReason::manual(test()->c['admin']->id),
            KnowiiAccessReasonKind::Invitation => AccessReason::invitation(test()->c['admin']->id),
            KnowiiAccessReasonKind::InviteLink => AccessReason::inviteLink(test()->link->id),
            KnowiiAccessReasonKind::NewMember => AccessReason::newMember(),
            KnowiiAccessReasonKind::Rule => AccessReason::rule(),
        });
        test()->travel(1)->minutes();
    }
    AccessGroupGrant::query()->where('kind', 'manual')->update(['note' => REASON_NOTE]);
}

test('the owner and the admins read every reason, with who gave it, the link, the account and the note', function (string $role) {
    everyReason();

    $row = $this->actingAs($this->c[$role])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk()->json('data.0');

    $giver = ['cuid' => $this->c['admin']->cuid, 'name' => REASON_GIVER];
    $reason = fn (string $kind, string $at, array $fields = []): array => [
        'cuid' => AccessGroupGrant::query()->where('kind', $kind)->sole()->cuid, 'kind' => $kind, 'granted_by' => null, 'invite_link' => null, 'account' => null,
        'starts_at' => "2027-01-04T$at:00+00:00", 'ends_at' => null, 'note' => null, 'removable' => true, 'ended_at' => null, 'ended_by' => null, ...$fields,
    ];
    expect($row['cuid'])->toBe($this->member->cuid)
        ->and($row['reasons'])->toEqual([
            $reason('manual', '10:00', ['granted_by' => $giver, 'note' => REASON_NOTE]),
            $reason('invitation', '10:01', ['granted_by' => $giver]),
            $reason('invite_link', '10:02', ['invite_link' => ['cuid' => $this->link->cuid, 'name' => REASON_LINK]]),
            $reason('new_member', '10:03'),
            $reason('rule', '10:04', ['account' => REASON_ACCOUNT, 'removable' => false]),
        ])
        ->and($row['ended_reasons'])->toBe([])
        ->and($row)->not->toHaveKey('sources');
})->with(['owner', 'admin']);

test('a moderator reads the reasons that people gave, no name of a link, and only "another way" for a rule', function () {
    everyReason();
    AccessGroupMemberships::releaseRule($this->group->id, $this->member->id);
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::rule());

    $response = $this->actingAs($this->c['moderator'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk();

    expect($response->getContent())->not->toContain(REASON_ACCOUNT)->not->toContain(REASON_LINK)->not->toContain($this->link->cuid)
        ->not->toContain(AccessGroupGrant::query()->where('kind', 'rule')->whereNull('ended_at')->sole()->cuid)
        ->and(array_column($response->json('data.0.reasons'), 'kind'))->toBe(['manual', 'invitation', 'invite_link', 'new_member', 'other'])
        ->and($response->json('data.0.reasons.4'))->toEqual([
            'cuid' => null, 'kind' => 'other', 'granted_by' => null, 'invite_link' => null, 'account' => null, 'starts_at' => null, 'ends_at' => null,
            'note' => null, 'removable' => false, 'ended_at' => null, 'ended_by' => null,
        ])
        // An earlier rule is not even counted
        ->and($response->json('data.0.ended_reasons'))->toBe([])
        ->and($response->json('data.0.reasons.0.granted_by.name'))->toBe(REASON_GIVER);
    expect($this->actingAs($this->c['owner'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->json('data.0.ended_reasons.*.kind'))->toBe(['rule']);
});

test('a member and an outsider do not read the reasons of others', function (string $role) {
    everyReason();

    $response = $this->actingAs($this->c[$role])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertForbidden();

    expect($response->getContent())->not->toContain(REASON_GIVER);
})->with(['member', 'outsider']);

test('the reasons that ended come newest first, with who took them away, 20 at most', function () {
    foreach (range(1, AccessReasonFor::MAX_ENDED + 2) as $i) {
        inGroup($this->group, $this->member);
        $this->travel(1)->minutes();
        AccessGroupMemberships::takeAway($this->group, $this->member, $this->c['admin']);
    }
    inGroup($this->group, $this->member);

    $row = $this->actingAs($this->c['owner'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk()->json('data.0');

    expect($row['reasons'])->toHaveCount(1)
        ->and($row['ended_reasons'])->toHaveCount(AccessReasonFor::MAX_ENDED)
        ->and($row['ended_reasons'][0]['ended_at'])->toBe('2027-01-04T10:22:00+00:00')
        ->and($row['ended_reasons'][0]['ended_by']['name'])->toBe(REASON_GIVER)
        ->and(array_unique(array_column($row['ended_reasons'], 'removable')))->toBe([false]);
});

test('a reason of another group or another person never shows', function () {
    $second = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Second']);
    inGroup($this->group, $this->member);
    AccessGroupMemberships::give($second, $this->member, AccessReason::newMember());
    AccessGroupMemberships::give($this->group, $this->c['moderator'], AccessReason::invitation($this->c['admin']->id));

    $rows = collect($this->actingAs($this->c['owner'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk()->json('data'))->keyBy('cuid');

    expect(array_column($rows[$this->member->cuid]['reasons'], 'kind'))->toBe(['manual'])
        ->and(array_column($rows[$this->c['moderator']->cuid]['reasons'], 'kind'))->toBe(['invitation']);
});

test('a reason that ended in another group never shows, and one whose end passed reads as ended', function () {
    $second = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Second']);
    inGroup($second, $this->member);
    AccessGroupMemberships::takeAway($second, $this->member, $this->c['admin']);
    inGroup($this->group, $this->member);
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::newMember());
    AccessGroupGrant::query()->where('kind', 'new_member')->update(['ends_at' => '2027-01-04T11:00:00Z']);
    $this->travelTo('2027-01-04T12:00:00Z');

    $row = $this->actingAs($this->c['owner'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk()->json('data.0');

    expect(array_column($row['reasons'], 'kind'))->toBe(['manual'])
        ->and(array_map(static fn (array $reason): array => [$reason['kind'], $reason['ended_at'], $reason['ended_by'], $reason['removable']], $row['ended_reasons']))
        ->toBe([['new_member', '2027-01-04T11:00:00+00:00', null, false]]);
});

test('a person never reads the reasons of another person in the same group', function () {
    inGroup($this->group, $this->member);
    AccessGroupMemberships::give($this->group, $this->c['moderator'], AccessReason::invitation($this->c['admin']->id));

    $response = $this->actingAs($this->member)->getJson(reasonsPath(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS))->assertOk();

    expect($response->json('data.0.reasons.*.kind'))->toBe(['manual'])
        ->and($response->getContent())->not->toContain(REASON_GIVER);
});

test('the member list costs the same number of queries, whatever the number of members and reasons', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->c['owner'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    everyReason();
    inGroup($this->group, $this->c['moderator']);
    AccessGroupMemberships::takeAway($this->group, $this->c['moderator'], $this->c['admin']);
    inGroup($this->group, $this->c['moderator']);
    $few = $count();
    foreach (range(1, 5) as $i) {
        $user = User::factory()->withUserProfile()->create();
        $this->community->users()->attach($user, ['role' => 'member']);
        AccessGroupMemberships::give($this->group, $user, AccessReason::inviteLink($this->link->id));
        AccessGroupMemberships::give($this->group, $user, AccessReason::manual($user->id));
    }

    expect($count())->toBe($few);
});

test('a removal answers 204 when the person left the group, and 200 with what stays when they did not', function (string $role) {
    $remove = fn () => $this->actingAs($this->c[$role])->deleteJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBER, $this->member));
    everyReason();

    $response = $remove()->assertOk()->assertJsonPath('data.cuid', $this->member->cuid)->assertJsonCount(1, 'data.reasons')
        ->assertJsonPath('data.reasons.0.kind', $role === 'moderator' ? 'other' : 'rule')
        ->assertJsonCount(4, 'data.ended_reasons');
    expect(str_contains((string) $response->getContent(), REASON_ACCOUNT))->toBe($role !== 'moderator')
        ->and(reasonsFor($this->group, $this->member))->toBe(['rule']);

    AccessGroupMemberships::releaseRule($this->group->id, $this->member->id);
    $remove()->assertNotFound();
    inGroup($this->group, $this->member);
    $remove()->assertNoContent();
    expect(reasonsFor($this->group, $this->member))->toBe([]);
})->with(['owner', 'admin', 'moderator']);

// ---------------------------------------------------------------------------------------------------------------------
// The own reasons
// ---------------------------------------------------------------------------------------------------------------------

test('a person reads their own groups with the reasons that hold, who invited them, and no name of a manager or a link', function () {
    everyReason();
    AccessGroupGrant::query()->where('kind', 'invitation')->update(['granted_by_id' => $this->c['owner']->id]);
    $other = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Another group']);
    inGroup($other, $this->member);
    AccessGroupMemberships::takeAway($other, $this->member, $this->c['admin']);
    AccessGroupMemberships::give($other, $this->member, AccessReason::newMember());
    // The groups of another person, and of another community of the person
    inGroup(AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxhidden group']), $this->c['moderator']);
    $elsewhere = communityWithMembers();
    $elsewhere['community']->users()->attach($this->member, ['role' => 'member']);
    inGroup(AccessGroup::query()->create(['community_id' => $elsewhere['community']->id, 'name' => 'Qxhidden elsewhere']), $this->member);

    $response = $this->actingAs($this->member)->getJson(reasonsPath(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS))->assertOk();

    expect($response->json('data.*.group.name'))->toBe(['Another group', 'Qxreason Club'])
        ->and($response->json('data.0.reasons.*.kind'))->toBe(['new_member'])
        ->and($response->json('data.1.reasons.*.kind'))->toBe(['manual', 'invitation', 'invite_link', 'new_member', 'rule'])
        ->and($response->json('data.1.reasons.*.granted_by.name'))->toBe([null, $this->c['owner']->name, null, null, null])
        ->and($response->json('data.1.reasons.4.account'))->toBe(REASON_ACCOUNT)
        ->and($response->json('data.1.reasons.0.note'))->toBe(REASON_NOTE)
        ->and($response->json('data.1.reasons.0.starts_at'))->toBe('2027-01-04T10:00:00+00:00')
        ->and($response->json('data.*.reasons.*.removable'))->each->toBeFalse()
        ->and($response->getContent())->not->toContain(REASON_GIVER)->not->toContain(REASON_LINK)->not->toContain('Qxhidden');
});

test('the own reasons need a member and the ability communities:read', function () {
    $path = reasonsPath(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS);
    $this->getJson($path)->assertUnauthorized();
    $this->actingAs($this->c['outsider'])->getJson($path)->assertForbidden();

    Sanctum::actingAs($this->member, ['groups:read', 'user:read']);
    $this->getJson($path)->assertForbidden();
    Sanctum::actingAs($this->member, ['communities:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data', []);
});

test('the page "About" gives a person their own groups only, as the API does', function (string $role) {
    everyReason();
    $own = $this->actingAs($this->c[$role])->getJson(reasonsPath(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS))->assertOk()->json('data');

    $response = $this->get('/community/'.$this->community->slug.'/about')->assertInertia(fn (AssertableInertia $page) => $page->where('access', $own));

    expect(count($own))->toBe($role === 'member' ? 1 : 0)
        ->and(html_entity_decode((string) $response->getContent()))->not->toContain(REASON_LINK);
})->with(['member', 'moderator', 'owner']);

test('a person does not read the note of a reason from before the reasons were kept, a manager does', function () {
    inGroup($this->group, $this->member);
    $grant = AccessGroupGrant::query()->where('user_id', $this->member->id)->sole();
    $grant->forceFill(['note' => 'Given before the reasons were kept'])->save();

    expect(AccessReasonFor::own($this->member, $this->community)[0]['reasons'][0]['note'])->toBeNull();
    $this->actingAs($this->c['owner'])->getJson(reasonsPath(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS))->assertOk()
        ->assertJsonPath('data.0.reasons.0.note', 'Given before the reasons were kept');

    $grant->forceFill(['note' => REASON_NOTE])->save();
    expect(AccessReasonFor::own($this->member, $this->community)[0]['reasons'][0]['note'])->toBe(REASON_NOTE);
});

// ---------------------------------------------------------------------------------------------------------------------
// The exports
// ---------------------------------------------------------------------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function reasonsExported(string $command, array $arguments, string $file): array
{
    expect(Artisan::call($command, $arguments))->toBe(0);
    $path = trim(Artisan::output());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $content = (string) $zip->getFromName($file);
    $zip->close();
    File::delete($path);

    return ['json' => json_decode($content, true), 'text' => $content];
}

test('the export of a person holds every reason, the ones that ended and those of a group they left, and names no other person', function () {
    everyReason();
    AccessGroupMemberships::takeAway($this->group, $this->member, $this->c['admin']);
    $left = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxreason Left']);
    inGroup($left, $this->member);
    AccessGroupMemberships::takeAway($left, $this->member, $this->c['admin']);
    inGroup($left, $this->c['moderator']);

    $export = reasonsExported('users:export', ['email' => $this->member->email], 'memberships.json');

    $groups = collect($export['json']['access_groups'])->keyBy('name');
    expect($groups->keys()->all())->toBe(['Qxreason Club', 'Qxreason Left'])
        ->and(array_column($groups['Qxreason Club']['reasons'], 'kind'))->toBe(['manual', 'invitation', 'invite_link', 'new_member', 'rule'])
        ->and($groups['Qxreason Club']['joined_at'])->not->toBeNull()
        ->and($groups['Qxreason Club']['reasons'][0]['note'])->toBe(REASON_NOTE)
        ->and(array_map(is_null(...), array_column($groups['Qxreason Club']['reasons'], 'ended_at')))->toBe([false, false, false, false, true])
        ->and($groups['Qxreason Left']['joined_at'])->toBeNull()
        ->and($groups['Qxreason Left']['reasons'])->toHaveCount(1)
        ->and($groups['Qxreason Left']['community'])->toBe($this->community->cuid)
        ->and(json_encode($export['json']['access_groups']))->not->toContain(REASON_GIVER)->not->toContain($this->c['admin']->cuid);
});

test('the export of a person holds the length of an access, the group of a line about its end, and the invitations that they sent (#1452)', function () {
    AccessGroupMemberships::give($this->group, $this->member, AccessReason::invitation($this->c['admin']->id)->forDays(30));
    AccessNotices::endsSoon([AccessGroupGrant::query()->where('user_id', $this->member->id)->sole()->id]);
    $sent = $this->community->communityInvitations()->create(['email' => 'qx-new@example.com', 'role' => 'member']);
    $sent->forceFill(['access_days' => 14, 'invited_by_id' => $this->member->id])->save();
    $sent->accessGroups()->attach($this->group);
    $this->community->communityInvitations()->create(['email' => 'qx-other@example.com', 'role' => 'member'])->forceFill(['invited_by_id' => $this->c['admin']->id])->save();
    $arguments = ['email' => $this->member->email];

    $memberships = reasonsExported('users:export', $arguments, 'memberships.json')['json'];
    $activity = reasonsExported('users:export', $arguments, 'activity.json')['json'];

    expect($memberships['access_groups'][0]['reasons'][0])->toMatchArray(['access_days' => 30, 'ended_at' => null])
        ->and($memberships['access_groups'][0]['reasons'][0]['ends_at'])->toStartWith('2027-02-03')
        ->and($memberships['invitations_sent'])->toHaveCount(1)
        ->and($memberships['invitations_sent'][0])->toMatchArray(['email' => 'qx-new@example.com', 'community' => $this->community->cuid, 'role' => 'member', 'access_groups' => [['cuid' => $this->group->cuid, 'name' => 'Qxreason Club']], 'access_days' => 14, 'member_tags' => []])
        ->and(array_column($activity['notifications'], 'access_group', 'kind'))->toBe(['access_ends_soon' => $this->group->cuid]);
});

test('the export of a community holds the reasons of each group by the identifiers of the people, and who sent an invitation', function () {
    everyReason();
    AccessGroupMemberships::takeAway($this->group, $this->member, $this->c['admin']);
    $this->community->communityInvitations()->create(['email' => 'qx-new@example.com', 'role' => 'member'])->forceFill(['access_days' => 14, 'invited_by_id' => $this->c['admin']->id])->save();
    $this->link->update(['access_days' => 30]);
    AccessGroupMemberships::give($this->group, $this->c['moderator'], AccessReason::inviteLink($this->link->id)->forDays(30));

    $community = reasonsExported('communities:export', ['slug' => $this->community->slug], 'community.json')['json'];

    $timed = collect($community['access_groups'][0]['reasons'])->where('user', $this->c['moderator']->cuid)->sole();
    $reasons = collect($community['access_groups'][0]['reasons'])->where('user', $this->member->cuid)->keyBy('kind');
    expect($reasons->keys()->all())->toBe(['manual', 'invitation', 'invite_link', 'new_member', 'rule'])
        ->and($reasons->pluck('user')->unique()->all())->toBe([$this->member->cuid])
        ->and($reasons['invitation'])->toMatchArray(['granted_by' => $this->c['admin']->cuid, 'ended_by' => $this->c['admin']->cuid, 'invite_link' => null, 'changed_by' => null])
        ->and($reasons['invite_link']['invite_link'])->toBe($this->link->cuid)
        ->and($reasons['manual']['note'])->toBe(REASON_NOTE)
        ->and($reasons['rule'])->toMatchArray(['ended_at' => null, 'granted_by' => null])
        ->and($community['invitations'][0]['invited_by'])->toBe($this->c['admin']->cuid)
        ->and($community['invitations'][0]['access_days'])->toBe(14)
        ->and($community['invite_links'][0]['access_days'])->toBe(30)
        ->and($timed['access_days'])->toBe(30)
        ->and($timed['ends_at'])->toStartWith('2027-02-03');
});
