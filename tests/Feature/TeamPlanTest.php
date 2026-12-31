<?php

use App\Actions\Communities\TransferCommunityOwnership;
use App\ApiRoutes;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InvitationImports\ResendsInvitationImports;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPlanGate;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\PlanRefusalException;
use App\Http\Controllers\Inertia\CommunityInvitationController;
use App\Jobs\EndLiveConnections;
use App\Mail\CommunityInvitation as CommunityInvitationMail;
use App\Mail\CommunityOwnershipTransferred;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InvitationImport;
use App\Models\User;
use App\Support\InvitationImports\InvitationCsv;
use App\Support\PlanGate;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The number of admins and moderators of a plan (#1910, ADR 0090): one more needs a free place in the team, and everybody keeps the role.
 * The community of the test has an owner, an admin, a moderator and a member, so two people in the team. The plans are the ones of
 * plansConfigured(): Acorn has 2 places in the team, Birch 4, Oak 6 and Forest no number.
 */

beforeEach(function () {
    $this->withoutVite();
    Mail::fake();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Writers Club', 'slug' => 'writers-club']);
    $this->url = route('communities.plan', ['communitySlug' => 'writers-club']);
    plansConfigured();
    // The team of another community never counts
    communityWithMembers()['community']->users()->attach(User::factory()->count(4)->create(), ['role' => KnowiiCommunityMemberRole::Admin]);
    DB::table('communities')->update(['plan_key' => 'acorn']);
});

function teamOfThePlans(?int ...$numbers): void
{
    foreach ($numbers as $plan => $number) {
        config()->set("plans.plans.{$plan}.limits.team", $number);
    }
}

/**
 * The answer of the API for this person, with a session, or with a token that has these abilities
 *
 * @param  array<string, mixed>  $body
 * @param  list<string>|null  $abilities
 */
function teamCall(string $method, string $route, User $person, array $body = [], ?User $member = null, ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail($person->id);
    $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);

    return test()->json($method, '/'.ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ...($member === null ? [] : [ApiRoutes::PARAM_MEMBER => $member->cuid])]), $body);
}

/**
 * A role for a member, asked by this person
 *
 * @param  list<string>|null  $abilities
 */
function teamRole(string $by, User $member, string $role, ?array $abilities = null): TestResponse
{
    return teamCall('PATCH', ApiRoutes::COMMUNITY_MEMBER, test()->c[$by], ['role' => $role], $member, $abilities);
}

/**
 * @param  list<string>|null  $abilities
 */
function teamInvite(string $by, string $email, string $role, ?array $abilities = null): TestResponse
{
    return teamCall('POST', ApiRoutes::COMMUNITY_INVITATIONS, test()->c[$by], ['email' => $email, 'role' => $role], abilities: $abilities);
}

/**
 * The role of each member of now, without the owner, by the key of `$this->c` or the email
 */
function teamRoleOf(User $person): ?string
{
    return test()->community->getMemberById($person->id)?->role->value;
}

function teamSize(): int
{
    return DB::table('community_members')->where('community_id', test()->community->id)->whereIn('role', ['admin', 'moderator'])->count();
}

function teamPerson(?string $role = null, ?string $email = null): User
{
    $person = User::factory()->withUserProfile()->create($email === null ? [] : ['email' => $email]);
    if ($role !== null) {
        test()->community->users()->attach($person, ['role' => KnowiiCommunityMemberRole::from($role)]);
    }

    return $person;
}

/**
 * A file with a header, in its preview
 *
 * @param  array<string, mixed>  $defaults
 */
function teamFile(string $rows, array $defaults = []): InvitationImport
{
    return app(CreatesInvitationImports::class)->create(test()->c['owner']->fresh(), test()->community->fresh(), InvitationCsv::parse("email,role\n{$rows}")->records, $defaults);
}

/**
 * The outcome of each row, with its reason
 *
 * @return list<string>
 */
function teamRows(InvitationImport $import): array
{
    return $import->rows()->orderBy('row_number')->get()->map(fn ($row): string => trim($row->outcome->value.' '.$row->reason?->value))->all();
}

const TEAM_FULL = 'All 2 places for admins and moderators are in use. Everybody keeps the role. For more, you need a larger plan.';
const TEAM_FULL_WITHOUT_A_PLAN = 'This community cannot have more admins and moderators at the moment. Ask the owner or an admin.';

// ---------------------------------------------------------------------------------------------------------------------
// A transfer of the community
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The owner asks this person to become the owner, and the person says yes. The answer to the yes, or the refusal of the question
 *
 * @param  array<string, mixed>  $more
 */
function teamTransfer(User $to, array $more = []): TestResponse
{
    $question = teamCall('POST', ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, test()->c['owner'], ['member' => $to->cuid, 'password' => 'password', ...$more]);

    return $question->isSuccessful() ? teamCall('POST', ApiRoutes::COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE, $to, questionOf(test()->c['community'])) : $question;
}

test('after a transfer the owner before is an admin when the team has a place for them, else a member who agreed to it', function (string $to, int $most, string $becomes) {
    teamOfThePlans($most);
    [$owner, $newOwner] = [$this->c['owner'], $this->c[$to]];
    $before = teamSize();
    Queue::fake([EndLiveConnections::class]);
    Event::fake([CommunityMembersChanged::class]);

    if ($becomes === 'member') {
        foreach ([[], ['accept_member_role' => false]] as $more) {
            teamTransfer($newOwner, $more)->assertStatus(400)->assertJsonPath('errors.accept_member_role.0', TransferCommunityOwnership::BECOMES_A_MEMBER);
        }
        expect($this->community->fresh()->owner_id)->toBe($owner->id)->and(teamRoleOf($newOwner))->toBe($to)->and(teamSize())->toBe($before);
        Mail::assertNothingQueued();
        Event::assertNotDispatched(CommunityMembersChanged::class);
        Queue::assertNothingPushed();
    }
    // To agree changes nothing when there is a place
    Log::spy();
    teamTransfer($newOwner, ['accept_member_role' => true])->assertOk()->assertJsonPath('data.member_count', 4);

    expect($this->community->fresh()->owner_id)->toBe($newOwner->id)->and(teamRoleOf($newOwner))->toBeNull()->and(teamRoleOf($owner))->toBe($becomes)
        ->and(teamSize())->toBe($before + ($to === 'member' && $becomes === 'admin' ? 1 : 0));
    Mail::assertQueued(CommunityOwnershipTransferred::class, fn (CommunityOwnershipTransferred $mail): bool => $mail->reader->is($newOwner) && $mail->formerOwnerRole->value === $becomes);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Community ownership transferred' && $context['former_owner_role'] === $becomes)->once();
    // An admin reads every space, as the owner before. A member does not
    Queue::assertPushed(EndLiveConnections::class, $becomes === 'member' ? 1 : 0);
    Queue::assertNotPushed(EndLiveConnections::class, static fn (EndLiveConnections $job): bool => $job->userCuids !== [$owner->cuid]);
})->with([
    'a member, with a free place' => ['member', 3, 'admin'],
    'a member, and the team is full' => ['member', 2, 'member'],
    'a member, and the team is over its number' => ['member', 1, 'member'],
    'a member, and the plan has no place in the team' => ['member', 0, 'member'],
    // They leave their place to the owner before
    'an admin, and the team is full' => ['admin', 2, 'admin'],
    'a moderator, and the team is full' => ['moderator', 2, 'admin'],
    'an admin, and the team is over its number' => ['admin', 1, 'admin'],
    'a moderator, and the plan has no place in the team' => ['moderator', 0, 'admin'],
]);

test('a community without a number for the team always has a place for the owner before', function (?string $plan) {
    $plan === null ? config()->set('plans', null) : DB::table('communities')->update(['plan_key' => $plan]);

    teamTransfer($this->c['member'])->assertOk();
    expect(teamRoleOf($this->c['owner']))->toBe('admin');
})->with(['a plan without a number' => 'forest', 'no plans' => null]);

test('the owner who becomes a member reads the community as a member, and the new owner can give the role back when there is a place', function () {
    $owner = $this->c['owner'];
    teamTransfer($this->c['member'], ['accept_member_role' => true])->assertOk();
    $answer = teamCall('GET', ApiRoutes::COMMUNITY, $owner)->assertOk()->json('data');
    expect($answer)->toHaveKey('is_member', true)->and(array_key_exists('open_moderation_cases', $answer))->toBeFalse();
    teamCall('PATCH', ApiRoutes::COMMUNITY_JOIN_POLICY, $owner, ['join_policy' => 'open'])->assertForbidden();
    teamCall('DELETE', ApiRoutes::COMMUNITY_MEMBER, $owner, member: $this->c['moderator'])->assertForbidden();

    $this->c['owner'] = $this->c['member'];
    teamRole('owner', $owner, 'admin')->assertForbidden()->assertJsonPath('message', TEAM_FULL);
    teamRole('owner', $this->c['moderator'], 'member')->assertOk();
    teamRole('owner', $owner, 'admin')->assertOk();
});

test('the owner who becomes a member gets the access groups of every new member, and an owner who becomes an admin gets none', function (string $to) {
    $group = static fn (string $name, bool $isForAll): AccessGroup => AccessGroup::query()->create(['community_id' => test()->community->id, 'name' => $name, 'for_new_members' => $isForAll]);
    [$free, $paid] = [$group('Everybody', true), $group('Paid', false)];
    $owner = $this->c['owner'];

    teamTransfer($this->c[$to], ['accept_member_role' => true])->assertOk();

    $isMember = $to === 'member';
    expect(teamRoleOf($owner))->toBe($isMember ? 'member' : 'admin')
        ->and($free->members()->whereKey($owner->id)->exists())->toBe($isMember)
        ->and($paid->members()->count())->toBe(0)
        // The new owner reads every space without a group
        ->and($free->members()->count())->toBe($isMember ? 1 : 0)
        ->and(DB::table('access_group_grants')->where('user_id', $owner->id)->pluck('kind')->all())->toBe($isMember ? ['new_member'] : []);
})->with(['member', 'admin']);

test('after a transfer the owner before is what they are now in the rest of the request too', function () {
    AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Everybody', 'for_new_members' => true]);
    // Read before the transfer, as a part of the page or of a policy does
    $owner = $this->c['owner']->fresh()->load(['communities', 'ownedCommunities', 'accessGroups']);
    expect($owner->ownedCommunities)->toHaveCount(1);

    givesCommunity($owner, $this->community->fresh(), $this->c['member'], ['accept_member_role' => true]);

    expect($owner->ownedCommunities)->toHaveCount(0)
        ->and($owner->communities->pluck('id')->all())->toBe([$this->community->id])
        ->and($owner->accessGroups->pluck('name')->all())->toBe(['Everybody']);
});

test('a transfer that waits for the last place asks before the second factor, so a recovery code stays', function () {
    $this->c['owner']->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one'])), 'two_factor_confirmed_at' => now()])->save();

    teamTransfer($this->c['member'], ['code' => 'recovery-one'])->assertStatus(400)->assertJsonStructure(['errors' => ['accept_member_role']]);
    expect($this->c['owner']->fresh()->recoveryCodes())->toContain('recovery-one');

    // The same for a new owner who has the most communities already
    config()->set('communities.max_owned', 1);
    Community::factory()->create(['owner_id' => $this->c['member']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    teamTransfer($this->c['member'], ['code' => 'recovery-one', 'accept_member_role' => true])->assertStatus(422)->assertJsonPath('message', TransferCommunityOwnership::CANNOT_OWN);
    expect($this->c['owner']->fresh()->recoveryCodes())->toContain('recovery-one');

    config()->set('communities.max_owned', 2);
    teamTransfer($this->c['member'], ['code' => 'recovery-one', 'accept_member_role' => true])->assertOk();
});

// ---------------------------------------------------------------------------------------------------------------------
// A role
// ---------------------------------------------------------------------------------------------------------------------

test('a member gets the last free place in the team, and the next one keeps the role of a member', function (string $role) {
    teamOfThePlans(3);
    [$first, $second] = [$this->c['member'], teamPerson('member')];

    teamRole('owner', $first, $role)->assertOk()->assertJsonPath('data.role', $role);
    Event::fake([CommunityMembersChanged::class]);
    teamRole('owner', $second, $role)->assertForbidden();
    expect(teamRoleOf($first))->toBe($role)->and(teamRoleOf($second))->toBe('member')->and(teamSize())->toBe(3);
    Event::assertNotDispatched(CommunityMembersChanged::class);
})->with(['moderator', 'admin']);

test('the owner and an admin read the number and the way to the plans, and a token that does not read the community gets the reason alone', function (string $by) {
    foreach ([null, ['communities:read', 'communities:write'], ['*']] as $abilities) {
        teamRole($by, $this->c['member'], 'moderator', $abilities)->assertForbidden()
            ->assertJsonPath('category', 'business')->assertJsonPath('type', 'authorizationIssue')->assertJsonPath('message', TEAM_FULL)->assertJsonPath('errors.role.0', TEAM_FULL)
            ->assertJsonPath('metadata', ['reason' => 'limit_reached', 'limit' => 'team', 'used' => 2, 'most' => 2, 'plan' => 'birch', 'plan_url' => $this->url]);
    }
    teamRole($by, $this->c['member'], 'moderator', ['communities:write'])->assertForbidden()
        ->assertJsonPath('message', TEAM_FULL_WITHOUT_A_PLAN)->assertJsonPath('errors.role.0', TEAM_FULL_WITHOUT_A_PLAN)->assertJsonPath('metadata', ['reason' => 'limit_reached']);
    expect(teamRoleOf($this->c['member']))->toBe('member');
})->with(['owner', 'admin']);

test('a person of the team changes the role, leaves the team or becomes the owner without a question, also over the number', function () {
    teamOfThePlans(1);
    [$admin, $moderator] = [$this->c['admin'], $this->c['moderator']];
    expect(teamSize())->toBe(2);

    teamRole('owner', $moderator, 'admin')->assertOk();
    teamRole('owner', $admin, 'moderator')->assertOk();
    teamRole('owner', $admin, 'moderator')->assertOk();
    teamRole('owner', $this->c['member'], 'member')->assertOk();
    expect([teamRoleOf($moderator), teamRoleOf($admin), teamRoleOf($this->c['member'])])->toBe(['admin', 'moderator', 'member']);

    givesCommunity($this->c['owner']->fresh(), $this->community->fresh(), $moderator);
    expect(teamRoleOf($this->c['owner']))->toBe('admin')->and(teamSize())->toBe(2);

    // One less is still the number: nobody new
    $this->c['owner'] = $moderator;
    teamRole('owner', $admin, 'member')->assertOk();
    teamRole('owner', $admin, 'moderator')->assertForbidden()->assertJsonPath('message', 'The one place for admins and moderators is in use. That person keeps the role. For more, you need a larger plan.');
    app(RemovesCommunityMembers::class)->remove($moderator->fresh(), $this->community->fresh(), User::query()->findOrFail($this->c['member']->id)->cuid, []);
    teamRole('owner', $admin, 'moderator')->assertForbidden();
    // Under the number again
    teamOfThePlans(2);
    teamRole('owner', $admin, 'moderator')->assertOk();
});

test('the right of the person comes first, and says nothing about a plan', function () {
    DB::table('communities')->update(['moderator_permissions' => json_encode(['manage_members' => true])]);
    $member = $this->c['member'];
    $answers = [
        'a moderator makes no moderator' => teamRole('moderator', $member, 'moderator'),
        'an admin makes no admin' => teamRole('admin', $member, 'admin'),
        'an admin changes no admin' => teamRole('admin', $this->c['admin'], 'moderator'),
        'a member' => teamRole('member', $member, 'moderator'),
        'an outsider' => teamRole('outsider', $member, 'moderator'),
        'a moderator invites no moderator' => teamInvite('moderator', 'new@example.com', 'moderator'),
        'an admin invites no admin' => teamInvite('admin', 'new@example.com', 'admin'),
        'a member invites nobody' => teamInvite('member', 'new@example.com', 'moderator'),
    ];
    foreach ($answers as $name => $answer) {
        $answer->assertForbidden();
        expect($answer->json('metadata'))->toBeNull($name)->and((string) $answer->getContent())->not->toMatch('/\bplans?\b|places for/i', $name);
    }
    // Nobody changes the owner, and a person who is no member is not found
    teamRole('admin', $this->c['owner'], 'moderator')->assertForbidden()->assertJsonMissingPath('metadata.reason');
    teamRole('owner', $this->c['outsider'], 'moderator')->assertNotFound();
});

test('the number of the plan of before counts too, and a community without a number never asks', function (?string $plan, ?string $kept, bool $works) {
    DB::table('communities')->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);

    teamRole('owner', $this->c['member'], 'moderator')->assertStatus($works ? 200 : 403);
})->with([
    'the plan of before has more' => ['acorn', 'birch', true],
    'the plan of before has no more' => ['acorn', 'acorn', false],
    'a plan without a number' => ['forest', null, true],
    'an exemption' => ['all', null, true],
]);

// ---------------------------------------------------------------------------------------------------------------------
// An invitation with a role
// ---------------------------------------------------------------------------------------------------------------------

test('an invitation with a role needs a free place when it is sent, and one for a member does not', function (string $by, string $role) {
    teamInvite($by, 'new@example.com', $role)->assertForbidden()->assertJsonPath('message', TEAM_FULL)->assertJsonPath('errors', ['role' => [TEAM_FULL]])->assertJsonPath('metadata.reason', 'limit_reached')->assertJsonPath('metadata.plan_url', $this->url);
    teamInvite($by, 'new@example.com', $role, ['communities:write'])->assertForbidden()->assertJsonPath('errors', ['role' => [TEAM_FULL_WITHOUT_A_PLAN]])->assertJsonPath('metadata', ['reason' => 'limit_reached']);
    expect(CommunityInvitation::query()->count())->toBe(0)->and(DB::table('invitation_mails')->count())->toBe(0);
    Mail::assertNothingOutgoing();

    teamInvite($by, 'new@example.com', 'member')->assertCreated();
    // A refusal keeps the invitation that the person has
    teamInvite($by, 'new@example.com', $role)->assertForbidden();
    expect(CommunityInvitation::query()->sole()->role)->toBe(KnowiiCommunityMemberRole::Member);
})->with(['the owner, an admin' => ['owner', 'admin'], 'the owner, a moderator' => ['owner', 'moderator'], 'an admin, a moderator' => ['admin', 'moderator']]);

test('an invitation that waits takes no place: both people get one at one free place', function () {
    teamOfThePlans(3);
    teamInvite('owner', 'first@example.com', 'moderator')->assertCreated();
    teamInvite('owner', 'second@example.com', 'moderator')->assertCreated();
    expect(teamSize())->toBe(2)->and(CommunityInvitation::query()->count())->toBe(2);

    // "Invite again" for the first one, when somebody else has the place
    teamRole('owner', $this->c['member'], 'moderator')->assertOk();
    teamInvite('owner', 'first@example.com', 'moderator')->assertForbidden();
    expect(CommunityInvitation::query()->count())->toBe(2);
});

test('an admin who cannot replace the invitation of an admin reads that, and not that the team is full', function () {
    $this->community->communityInvitations()->create(['email' => 'new@example.com', 'role' => KnowiiCommunityMemberRole::Admin]);

    teamInvite('admin', 'new@example.com', 'moderator')->assertForbidden()->assertJsonPath('message', 'This address has an invitation with a role that you cannot give')->assertJsonMissingPath('metadata.reason');
});

test('the plan answers before a hold of the mail and before a daily cap: another day would not help', function () {
    $this->freezeTime();
    DB::table('mail_usage_months')->insert(['cuid' => 'teamplanmonth00000000001', 'month' => now()->utc()->startOfMonth()->toDateString(), 'sent_count' => 0, 'held_until' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
    teamInvite('owner', 'new@example.com', 'member')->assertStatus(422)->assertJsonPath('category', 'business');
    teamInvite('owner', 'new@example.com', 'moderator')->assertForbidden()->assertJsonPath('message', TEAM_FULL);

    DB::table('mail_usage_months')->delete();
    config(['mail.invitations.per_community_per_day' => 1]);
    teamInvite('owner', 'first@example.com', 'member')->assertCreated();
    teamInvite('owner', 'new@example.com', 'member')->assertStatus(422);
    teamInvite('owner', 'new@example.com', 'moderator')->assertForbidden()->assertJsonPath('message', TEAM_FULL);
});

test('a person with an invitation for a role gets it when there is a place, and otherwise joins as a member and reads why', function (int $most, string $role, string $gets) {
    teamOfThePlans($most);
    $person = teamPerson();
    $address = (new CommunityInvitationMail($this->community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::from($role)]), $this->c['owner']))->build()->viewData['acceptUrl'];

    $flash = $this->actingAs($person)->get($address)->assertRedirect(route('communities.show', ['communitySlug' => 'writers-club']))->getSession()->get('flash');
    expect(teamRoleOf($person))->toBe($gets)->and(CommunityInvitation::query()->count())->toBe(0)
        ->and($flash)->toBe($gets === $role ? ['banner' => 'Welcome to Writers Club', 'bannerStyle' => 'success']
            : ['banner' => 'Welcome to Writers Club. You joined as a member, because the team has no free place at the moment. Ask the owner or an admin.', 'bannerStyle' => 'success', 'bannerSticky' => true]);
})->with([
    'a free place, a moderator' => [3, 'moderator', 'moderator'],
    'a free place, an admin' => [3, 'admin', 'admin'],
    'no place, a moderator' => [2, 'moderator', 'member'],
    'no place, an admin' => [2, 'admin', 'member'],
    'over the number' => [1, 'moderator', 'member'],
    'no place, a member' => [2, 'member', 'member'],
]);

test('a member who accepts an invitation with a role keeps the role of before, and reads nothing about a place', function () {
    $invitation = $this->community->communityInvitations()->create(['email' => $this->c['member']->email, 'role' => KnowiiCommunityMemberRole::Moderator]);

    $accepted = app(AcceptsCommunityInvitations::class)->accept($this->c['member']->fresh(), $invitation);
    expect([$accepted->joined, $accepted->withoutRole])->toBe([false, false])->and(teamRoleOf($this->c['member']))->toBe('member');
});

test('a full community comes before a full team: the person keeps the invitation with its role', function () {
    config()->set('plans.plans.0.limits.members', 4);
    $person = teamPerson();
    $invitation = $this->community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Moderator]);

    expect(fn () => app(AcceptsCommunityInvitations::class)->accept($person, $invitation))->toThrow(PlanRefusalException::class, 'is full at the moment')
        ->and($invitation->fresh()?->role)->toBe(KnowiiCommunityMemberRole::Moderator);
});

test('the words of a join say each thing one time, in one message that stays', function () {
    $without = CommunityInvitationController::WITHOUT_ROLE;
    $hidden = CommunityInvitationController::HIDDEN_FROM_MEMBER_LIST;
    $words = static fn (bool $isHidden, string $earlier, bool $withoutRole): array => CommunityInvitationController::joinFlash('Writers Club', $isHidden, $earlier, $withoutRole);

    expect($words(false, '', true))->toBe(['banner' => "Welcome to Writers Club. {$without}", 'bannerStyle' => 'success', 'bannerSticky' => true])
        ->and($words(false, 'You had Course for a time.', true)['banner'])->toBe("Welcome to Writers Club. {$without} You had Course for a time.")
        ->and($words(true, 'You had Course for a time.', true)['banner'])->toBe("Welcome to Writers Club. {$without} You had Course for a time. {$hidden}")
        ->and($words(true, '', true))->toHaveKeys(['bannerSticky', 'bannerAction'])
        ->and($words(true, '', false)['banner'])->toBe("Welcome to Writers Club. {$hidden}")
        ->and($without)->not->toMatch('/\bplans?\b|\d/i');
});

// ---------------------------------------------------------------------------------------------------------------------
// A file of invitations
// ---------------------------------------------------------------------------------------------------------------------

test('the first rows of a file with a role take the free places, and the others are refused with what to do', function () {
    teamOfThePlans(3);
    $import = teamFile("a@example.com,member\nb@example.com,moderator\nc@example.com,admin\nd@example.com,\ne@example.com,moderator\n");

    expect(teamRows($import))->toBe(['valid', 'valid', 'refused team_full', 'valid', 'refused team_full'])
        ->and($import->rows()->where('reason', 'team_full')->first()?->reason?->text(null))->toBe('The team has no free place for this row. Use the role member to invite this person.')
        ->and(CommunityInvitation::query()->count())->toBe(0);
});

test('a row that another rule refuses takes no place, and keeps its own reason', function () {
    teamOfThePlans(3);
    $this->community->communityInvitations()->create(['email' => 'waits@example.com', 'role' => KnowiiCommunityMemberRole::Member]);

    expect(teamRows(teamFile("no address,moderator\n{$this->c['member']->email},moderator\nwaits@example.com,moderator\nb@example.com,moderator\nb@example.com,moderator\nc@example.com,moderator\n")))
        ->toBe(['refused invalid_email', 'refused already_member', 'refused pending_invitation', 'valid', 'refused duplicate_in_file', 'refused team_full']);
});

test('in a full team too, a row that another rule refuses keeps its own reason: another role would not help', function () {
    $this->community->communityInvitations()->create(['email' => 'waits@example.com', 'role' => KnowiiCommunityMemberRole::Member]);
    $removed = teamPerson('member', 'removed@example.com');
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->community, $removed->cuid, []);

    expect(teamRows(teamFile("no address,moderator\n{$this->c['member']->email},moderator\nremoved@example.com,moderator\nwaits@example.com,moderator\nb@example.com,moderator\nb@example.com,moderator\nc@example.com,chief\nd@example.com,member\n")))
        ->toBe(['refused invalid_email', 'refused already_member', 'refused removed_by_manager', 'refused pending_invitation', 'refused team_full', 'refused duplicate_in_file', 'refused unknown_role', 'valid']);
});

test('a row without a place takes nothing of the daily cap', function () {
    teamOfThePlans(4);
    config(['mail.invitations.per_community_per_day' => 2]);
    $import = teamFile("a@example.com,moderator\nb@example.com,moderator\nc@example.com,member\n");
    expect(teamRows($import))->toBe(array_fill(0, 3, 'valid'));
    teamOfThePlans(3);

    app(ConfirmsInvitationImports::class)->confirm($this->c['owner'], $import->fresh());
    expect(teamRows($import))->toBe(['sent', 'refused team_full', 'sent'])->and(DB::table('invitation_mails')->count())->toBe(2);
});

test('the role of the whole file counts as the one of a row, and the words help there too', function () {
    expect(teamRows(teamFile("a@example.com,\nb@example.com,member\n", ['default_role' => 'moderator'])))->toBe(['refused team_full', 'valid']);
});

test('"Send" asks again: a place that is gone refuses the row, in one statement, and a place that came changes no refused row', function () {
    teamOfThePlans(6);
    $import = teamFile("a@example.com,moderator\nb@example.com,member\nc@example.com,moderator\nd@example.com,admin\ne@example.com,moderator\n");
    expect(teamRows($import))->toBe(array_fill(0, 5, 'valid'));
    teamOfThePlans(3);
    $updates = 0;
    DB::listen(static function ($query) use (&$updates): void {
        $updates += str_starts_with($query->sql, 'update "invitation_import_rows"') && in_array('team_full', $query->bindings, true) ? 1 : 0;
    });
    $counts = null;
    Log::listen(static function ($message) use (&$counts): void {
        $counts = $message->message === 'Invitation import sent' ? Arr::only($message->context, ['queued', 'refused_now']) : $counts;
    });

    app(ConfirmsInvitationImports::class)->confirm($this->c['owner'], $import->fresh());
    expect(teamRows($import))->toBe(['sent', 'sent', 'refused team_full', 'refused team_full', 'refused team_full'])->and($updates)->toBe(1)->and($counts)->toBe(['queued' => 2, 'refused_now' => 3])
        ->and($this->community->communityInvitations()->orderBy('email')->get()->map(fn ($one): string => "{$one->email} {$one->role->value}")->all())->toBe(['a@example.com moderator', 'b@example.com member']);
});

test('a file whose rows all wait for a place sends nothing and ends', function () {
    teamOfThePlans(3);
    $import = teamFile("a@example.com,moderator\n");
    teamOfThePlans(2);

    $sent = app(ConfirmsInvitationImports::class)->confirm($this->c['owner'], $import->fresh());
    expect($sent->state->value)->toBe('done')->and(teamRows($import))->toBe(['refused team_full'])->and(CommunityInvitation::query()->count())->toBe(0);
});

test('"Invite again" for a file does not ask: a person who joins then is a member', function () {
    teamOfThePlans(3);
    $import = teamFile("a@example.com,moderator\n");
    app(ConfirmsInvitationImports::class)->confirm($this->c['owner'], $import->fresh());
    $import->rows()->update(['outcome' => 'sent', 'sent_at' => now()]);
    $import->forceFill(['state' => 'done', 'finished_at' => now()])->save();
    teamRole('owner', $this->c['member'], 'moderator')->assertOk();
    $this->travel(4)->days();

    app(ResendsInvitationImports::class)->resend($this->c['owner']->fresh(), $import->fresh(), ['rows' => 'not_joined']);
    expect(teamRows($import))->toBe(['sent'])->and($import->fresh()->resent_at)->not->toBeNull();
    $accepted = app(AcceptsCommunityInvitations::class)->accept($person = teamPerson(email: 'a@example.com'), CommunityInvitation::query()->sole());
    expect($accepted->withoutRole)->toBeTrue()->and(teamRoleOf($person))->toBe('member')->and(teamSize())->toBe(3);
});

// ---------------------------------------------------------------------------------------------------------------------
// What the managers read before a press
// ---------------------------------------------------------------------------------------------------------------------

/**
 * @return array{message: string, plan_url?: string, is_over?: true}|null
 */
function teamNotice(string $role): ?array
{
    $closed = PlanGate::closed(test()->community->fresh(), test()->c[$role]->fresh(), KnowiiPlanGate::Team)['closed_gates'] ?? null;

    return $closed === null ? null : ($closed()['team'] ?? null);
}

test('the owner and the admins read the number of the team, and nobody else has a word about it', function (int $most, array $larger, string $owner, string $admin, bool $helps, bool $isOver = false) {
    teamOfThePlans($most, ...$larger);
    DB::table('communities')->update(['moderator_permissions' => json_encode(['manage_members' => true])]);
    $more = [...$helps ? ['plan_url' => $this->url] : [], ...$isOver ? ['is_over' => true] : []];

    expect(teamNotice('owner'))->toBe(['message' => $owner, ...$more])->and(teamNotice('admin'))->toBe(['message' => $admin, ...$more])
        // A moderator can give no role of the team
        ->and(teamNotice('moderator'))->toBeNull()->and(teamNotice('member'))->toBeNull()->and(teamNotice('outsider'))->toBeNull();
})->with([
    'all places' => [2, [4, 6, null], TEAM_FULL, TEAM_FULL, true],
    'over the number' => [1, [4, 6, null], ...array_fill(0, 2, 'You have 2 admins and moderators. The most is 1 now. Everybody keeps the role. For more, you need a larger plan.'), true, true],
    'no place at all' => [0, [4, 6, null], ...array_fill(0, 2, "New admins and moderators are in the plan \u{2068}Birch\u{2069}. Everybody who has a role keeps it."), true, true],
    'no plan has more' => [2, [2, 2, 2], 'All 2 places for admins and moderators are in use. Everybody keeps the role. For more, write to the team of this site.', 'All 2 places for admins and moderators are in use. Everybody keeps the role. For more, the owner can write to the team of this site.', false],
    'no plan has one' => [0, [0, 0, 0], 'No plan of this site has a place for one more admin or moderator. Write to the team of this site. Everybody who has a role keeps it.', 'No plan of this site has a place for one more admin or moderator. The owner can write to the team of this site. Everybody who has a role keeps it.', false, true],
]);

test('a community whose owner works alone reads no word about people who have a role', function () {
    teamOfThePlans(0);
    $this->community->users()->detach();

    expect(teamNotice('owner')['message'])->toBe("New admins and moderators are in the plan \u{2068}Birch\u{2069}.");
});

test('a personal community has no notice about a team', function () {
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    teamOfThePlans(0);

    expect(PlanGate::closed($personal, $this->c['owner'], KnowiiPlanGate::Team))->toBe([]);
});

test('the settings and the pages of a file have the notice, beside the one about the members, and a free place has none', function () {
    config()->set('plans.plans.0.limits.members', 4);
    $import = InvitationImport::factory()->create(['community_id' => $this->community->id, 'user_id' => $this->c['owner']->id]);
    $addresses = [route('communities.settings', ['communitySlug' => 'writers-club']), route('invitation-imports.index', ['communitySlug' => 'writers-club']), route('invitation-imports.show', ['communitySlug' => 'writers-club', 'importCuid' => $import->cuid])];
    $closed = fn (string $address): ?array => $this->actingAs($this->c['owner']->fresh(), 'web')->get($address)->assertOk()->viewData('page')['props']['closed_gates'];

    foreach ($addresses as $address) {
        expect($closed($address))->toHaveKeys(['members', 'team'])->and($closed($address)['team'])->toBe(['message' => TEAM_FULL, 'plan_url' => $this->url]);
    }
    teamOfThePlans(3);
    foreach ($addresses as $address) {
        expect($closed($address))->toHaveKey('members')->not->toHaveKey('team');
    }
});

test('an invitation with a role still gives its access groups to a person who joins as a member', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Course 2026']);
    $person = teamPerson();
    $invitation = $this->community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Moderator]);
    $invitation->accessGroups()->attach($group);

    expect(app(AcceptsCommunityInvitations::class)->accept($person, $invitation)->withoutRole)->toBeTrue()
        ->and($group->members()->whereKey($person->id)->exists())->toBeTrue();
});
