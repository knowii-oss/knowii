<?php

use App\ApiRoutes;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPlanGate;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\PlanRefusalException;
use App\Http\Controllers\Inertia\InviteLinkController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Mail\CommunityInvitation as CommunityInvitationMail;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\CommunityJoinBlock;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\InviteLinkTexts;
use App\Support\JoinDoor;
use App\Support\PlanGate;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The number of members of a plan (#1910, ADR 0090): a new member needs a free place, and everybody who is in stays. The community of the
 * test has four people: its owner, an admin, a moderator and a member. The plans are the ones of plansConfigured(), with a number that a
 * test can fill: Acorn has 4 places, Birch 6, Oak 8 and Forest no number.
 */

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Writers Club', 'slug' => 'writers-club', 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->url = route('communities.plan', ['communitySlug' => 'writers-club']);
    plansConfigured();
    membersOfThePlans(4, 6, 8, null);
    membersPlan('acorn');
    // The people of another community never count
    communityWithMembers()['community']->users()->attach(User::factory()->count(4)->create(), ['role' => KnowiiCommunityMemberRole::Admin]);
});

function membersOfThePlans(?int ...$numbers): void
{
    foreach ($numbers as $plan => $number) {
        config()->set("plans.plans.{$plan}.limits.members", $number);
    }
}

function membersPlan(?string $plan, ?string $kept = null): void
{
    DB::table('communities')->where('id', test()->community->id)->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);
}

function planInvitation(User|string $person, KnowiiCommunityMemberRole $role = KnowiiCommunityMemberRole::Member): CommunityInvitation
{
    return test()->community->communityInvitations()->create(['email' => $person instanceof User ? $person->email : $person, 'role' => $role]);
}

/**
 * A person joins in one of the three ways, with the code of the application
 */
function planJoin(string $way, User $person): void
{
    $person = User::query()->findOrFail($person->id);
    match ($way) {
        'by themselves' => app(JoinsCommunities::class)->join($person, Community::query()->findOrFail(test()->community->id)),
        'with an invitation' => app(AcceptsCommunityInvitations::class)->accept($person, planInvitation($person)),
        'through a link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($person, InviteLink::factory()->create(['community_id' => test()->community->id])->token),
    };
}

/**
 * The words of the refusal, or `joined`
 */
function planJoinAnswer(string $way, User $person): string
{
    return planJoinAnswerOf(static fn () => planJoin($way, $person));
}

function planJoinAnswerOf(Closure $join): string
{
    try {
        $join();
    } catch (BusinessException $e) {
        return ($e instanceof PlanRefusalException ? '' : 'another rule: ').$e->getMessage();
    }

    return 'joined';
}

function membersNow(): int
{
    return test()->community->users()->count() + 1;
}

function newPerson(): User
{
    return User::factory()->withUserProfile()->create();
}

/**
 * The answer of the API for this person, with a session, or with a token that has these abilities
 *
 * @param  array<string, mixed>  $body
 * @param  list<string>|null  $abilities
 */
function memberCall(string $method, string $path, User $person, array $body = [], ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail($person->id);
    $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);

    return test()->json($method, '/'.$path, $body);
}

function placePath(string $route, array $parameters = []): string
{
    return ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ...$parameters]);
}

const FULL_BY_THEMSELVES = "\u{2068}Writers Club\u{2069} is full at the moment. You can join when there is a place.";
const JOIN_WAYS_OF_A_PLAN = ['by themselves', 'with an invitation', 'through a link'];

test('the last free place is given, and the next person does not join, in each way to join', function (string $way) {
    membersOfThePlans(5);
    [$first, $second] = [newPerson(), newPerson()];

    expect(planJoinAnswer($way, $first))->toBe('joined')
        ->and(planJoinAnswer($way, $second))->toStartWith("\u{2068}Writers Club\u{2069} is full at the moment.")
        ->and(membersNow())->toBe(5)
        ->and($second->fresh()->belongsToCommunity($this->community))->toBeFalse();
})->with(JOIN_WAYS_OF_A_PLAN);

test('a person who joins by themselves reads one sentence without a number and without a plan', function () {
    Event::fake([CommunityMembersChanged::class]);

    foreach ([null, ['communities:write'], ['*']] as $abilities) {
        memberCall('POST', placePath(ApiRoutes::COMMUNITY_MEMBERSHIP), $this->c['outsider'], abilities: $abilities)->assertForbidden()
            ->assertJsonPath('category', 'business')->assertJsonPath('type', 'authorizationIssue')
            ->assertJsonPath('message', FULL_BY_THEMSELVES)->assertJsonPath('metadata', ['reason' => 'limit_reached'])->assertJsonPath('errors', []);
    }
    expect(membersNow())->toBe(4);
    Event::assertNotDispatched(CommunityMembersChanged::class);
});

test('a person who comes through a link reads whom to ask, and a use of the link is not counted', function () {
    $link = InviteLink::factory()->create(['community_id' => $this->community->id, 'max_uses' => 1]);

    memberCall('POST', ApiRoutes::path(ApiRoutes::INVITE_LINK_MEMBERSHIP, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]), $this->c['outsider'])->assertForbidden()
        ->assertJsonPath('message', FULL_BY_THEMSELVES.' Ask the person who sent you this link.')->assertJsonPath('metadata', ['reason' => 'limit_reached']);
    expect($link->fresh()->uses_count)->toBe(0)->and(DB::table('invite_link_uses')->count())->toBe(0)->and(membersNow())->toBe(4);

    // The link is still good when there is a place
    app(LeavesCommunities::class)->leave($this->c['member'], $this->community);
    memberCall('POST', ApiRoutes::path(ApiRoutes::INVITE_LINK_MEMBERSHIP, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]), $this->c['outsider'])->assertCreated();
    expect($link->fresh()->uses_count)->toBe(1);
});

test('the page of a link says it after a press too, and the browser keeps the link', function () {
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $this->actingAs($this->c['outsider'])->get(route('invite-links.open', ['inviteLinkToken' => $link->token]))->assertRedirect();

    $this->post(route('invite-links.join'), ['community' => $this->community->cuid])->assertRedirect(route('invite-links.show'))
        ->assertSessionHasErrors([InviteLinkController::CLOSED_KEY => FULL_BY_THEMSELVES.' Ask the person who sent you this link.'])
        ->assertSessionDoesntHaveErrors([InviteLinkController::ERROR_KEY]);
    $this->get(route('invite-links.show'))->assertOk()->assertInertia(fn ($page) => $page->where('state', 'join')->where('is_full', true));
});

test('a person with an invitation keeps it, and reads until when it works in a message that stays', function (string $zone, string $until) {
    $this->travelTo('2026-12-29 13:20:00');
    $person = $this->c['outsider'];
    $person->forceFill(['time_zone' => $zone])->save();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $person->id]);
    $invitation = planInvitation($person);
    $address = (new CommunityInvitationMail($invitation, $this->c['owner']))->build()->viewData['acceptUrl'];

    $this->actingAs($person)->get($address)->assertRedirect(route('dashboard'))->assertSessionHas('flash', [
        'banner' => "\u{2068}Writers Club\u{2069} is full at the moment. Your invitation works until {$until}. Open its link again when there is a place, or ask the person who invited you.",
        'bannerStyle' => 'danger', 'bannerSticky' => true,
    ]);
    // Nothing is used up, and a person whom a manager removed still needs it
    expect($invitation->fresh())->not->toBeNull()->and(CommunityJoinBlock::query()->count())->toBe(1)->and(membersNow())->toBe(4);

    app(LeavesCommunities::class)->leave($this->c['member'], $this->community);
    $this->get($address)->assertRedirect(route('communities.show', ['communitySlug' => 'writers-club']));
    expect(membersNow())->toBe(4)->and($person->fresh()->belongsToCommunity($this->community))->toBeTrue()->and(CommunityJoinBlock::query()->count())->toBe(0);
})->with(['Brussels' => ['Europe/Brussels', '5 January 2027, 14:20'], 'Tokyo' => ['Asia/Tokyo', '5 January 2027, 22:20']]);

test('another refusal of an invitation keeps its short message', function () {
    $invitation = planInvitation('other@example.com');
    $address = (new CommunityInvitationMail($invitation, $this->c['owner']))->build()->viewData['acceptUrl'];

    expect($this->actingAs($this->c['outsider'])->get($address)->assertRedirect(route('dashboard'))->getSession()->get('flash'))->not->toHaveKey('bannerSticky');
});

test('the other rules answer first, as before: a full community says nothing to a person who could not join it', function (string $way) {
    $closed = function (array $values, User $person) use ($way): array {
        $answers = [];
        foreach ([4, null] as $most) {
            membersOfThePlans($most);
            DB::beginTransaction();
            DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'acorn', ...$values]);
            $answers[] = planJoinAnswer($way, $person);
            DB::rollBack();
        }

        return $answers;
    };
    $unverified = User::factory()->withUserProfile()->unverified()->create();
    $removed = newPerson();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $removed->id]);

    if ($way === 'with an invitation') {
        // A person whom a manager removed can join with one, so it is their place that is missing
        $forAnother = fn (): string => planJoinAnswerOf(fn () => app(AcceptsCommunityInvitations::class)->accept($this->c['outsider']->fresh(), planInvitation('other@example.com')));
        $expired = fn (): string => planJoinAnswerOf(function (): void {
            $invitation = planInvitation($this->c['outsider']);
            $invitation->forceFill(['created_at' => now()->subDays(CommunityInvitation::VALIDITY_DAYS + 1)])->save();
            app(AcceptsCommunityInvitations::class)->accept($this->c['outsider']->fresh(), $invitation);
        });
        expect($forAnother())->toStartWith('another rule: This invitation is for another email address')->and($expired())->toBe('another rule: This invitation expired. Ask for a new one')
            ->and($closed([], $removed)[0])->toStartWith("\u{2068}Writers Club\u{2069} is full");
    } else {
        expect($closed([], $this->c['member']))->toBe(array_fill(0, 2, 'another rule: You are already a member of this community'))
            ->and($closed([], $this->c['owner']))->toBe(array_fill(0, 2, 'another rule: You are already a member of this community'))
            ->and($closed([], $unverified))->toBe(array_fill(0, 2, 'another rule: Verify your email address before you join a community'))
            ->and($closed([], $removed))->toBe(array_fill(0, 2, 'another rule: You cannot join this community by yourself. Ask the team for an invitation.'));
    }
    if ($way === 'by themselves') {
        expect($closed(['join_policy' => 'invitation'], $this->c['outsider']))->toBe(array_fill(0, 2, 'another rule: This community is by invitation only. Ask the team for an invitation.'));
    }
})->with(JOIN_WAYS_OF_A_PLAN);

test('a person who came in by another way in the meantime is a member, and does not read that the community is full', function () {
    membersOfThePlans(5);
    $person = $this->c['outsider']->fresh();
    // The request read the communities of the person before
    expect($person->communities)->toHaveCount(0)->and(planJoinAnswer('through a link', $person))->toBe('joined');

    expect(fn () => app(JoinsCommunities::class)->join($person, $this->community->fresh()))->toThrow(BusinessException::class, 'You are already a member of this community');
});

test('a member of a full community uses an invitation for the access groups that it gives', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Course 2026']);
    $invitation = planInvitation($this->c['member']);
    $invitation->accessGroups()->attach($group);

    $accepted = app(AcceptsCommunityInvitations::class)->accept($this->c['member']->fresh(), $invitation);
    expect($accepted->joined)->toBeFalse()->and($group->members()->whereKey($this->c['member']->id)->exists())->toBeTrue()->and(CommunityInvitation::query()->count())->toBe(0);
});

test('a smaller plan removes nobody: the people who are in read, change places and go, and only a new person waits', function () {
    membersOfThePlans(2);
    expect(membersNow())->toBe(4);
    foreach (['owner', 'admin', 'moderator', 'member'] as $role) {
        memberCall('GET', placePath(ApiRoutes::COMMUNITY_MEMBERS), $this->c[$role])->assertOk()->assertJsonCount(4, 'data');
    }

    app(TransfersCommunityOwnership::class)->transfer($this->c['owner']->fresh(), $this->community->fresh(), ['member' => $this->c['admin']->cuid, 'password' => 'password']);
    expect(membersNow())->toBe(4);
    app(RemovesCommunityMembers::class)->remove($this->c['admin']->fresh(), $this->community->fresh(), $this->c['moderator']->cuid, []);
    expect(membersNow())->toBe(3)->and(planJoinAnswer('by themselves', $this->c['outsider']))->toBe(FULL_BY_THEMSELVES);
    app(LeavesCommunities::class)->leave($this->c['member']->fresh(), $this->community->fresh());
    expect(membersNow())->toBe(2)->and(planJoinAnswer('by themselves', $this->c['outsider']))->toBe(FULL_BY_THEMSELVES);
    // Under the number again
    app(LeavesCommunities::class)->leave($this->c['owner']->fresh(), $this->community->fresh());
    expect(planJoinAnswer('by themselves', $this->c['outsider']))->toBe('joined')->and(membersNow())->toBe(2);
});

test('the number of a plan of before counts too, and a community without a number is never full', function (?string $plan, ?string $kept, bool $joins) {
    membersPlan($plan, $kept);

    expect(planJoinAnswer('by themselves', $this->c['outsider']))->toBe($joins ? 'joined' : FULL_BY_THEMSELVES);
})->with([
    'the plan of before has more' => ['acorn', 'oak', true],
    'the plan of before has less' => ['acorn', 'acorn', false],
    'a plan without a number' => ['forest', null, true],
    'an exemption' => ['all', null, true],
    'nobody settled it yet' => [null, null, true],
]);

test('an invitation, and a link that works no more, answer as an API reads them', function () {
    try {
        app(AcceptsCommunityInvitations::class)->accept($this->c['outsider']->fresh(), planInvitation($this->c['outsider']));
        $refusal = null;
    } catch (PlanRefusalException $e) {
        $refusal = $e;
    }
    // No number and no plan for a person who does not read the plan
    expect($refusal?->getMetadata())->toBe(['reason' => 'limit_reached'])->and($refusal?->getErrors())->toBe([]);

    foreach ([['expires_at' => now()->subDay()], ['active' => false], ['max_uses' => 1, 'uses_count' => 1]] as $values) {
        $link = InviteLink::factory()->create(['community_id' => $this->community->id, ...$values]);
        $answer = memberCall('POST', ApiRoutes::path(ApiRoutes::INVITE_LINK_MEMBERSHIP, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]), $this->c['outsider']);
        expect($answer->status())->toBeGreaterThanOrEqual(400)->and((string) $answer->getContent())->not->toContain('full at the moment')->not->toContain('limit_reached')
            ->and($answer->json('message'))->toBe(InviteLinkTexts::UNUSABLE);
    }
});

test('one place is the one of the owner', function () {
    membersOfThePlans(1);
    $this->community->users()->detach();

    expect(planJoinAnswer('by themselves', $this->c['outsider']))->toBe(FULL_BY_THEMSELVES);
});

// ---------------------------------------------------------------------------------------------------------------------
// The field `is_full`: at each place that asks a person to join
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The props of a page for a person, or for a visitor
 *
 * @return array<string, mixed>
 */
function planPageProps(string $address, ?User $person): array
{
    newBrowser();
    $test = $person === null ? test() : test()->actingAs(User::query()->findOrFail($person->id), 'web');

    return $test->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->json('props');
}

test('a full community says so where a person could join it, and nowhere else', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public, 'slug' => 'general']);
    $home = route('communities.show', ['communitySlug' => 'writers-club']);
    $space = route('spaces.show', ['communitySlug' => 'writers-club', 'spaceSlug' => 'general']);
    $members = route('members.index', ['communitySlug' => 'writers-club']);
    $removed = newPerson();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $removed->id]);
    $isFull = fn (string $address, ?User $person): mixed => planPageProps($address, $person)['community']['is_full'] ?? null;
    $shapes = fn (?User $person): array => array_map(static fn (string $address): mixed => $isFull($address, $person), $person === null ? [$home, $space] : [$home, $space, $members]);

    expect($shapes(null))->toBe([true, true])
        ->and($shapes($this->c['outsider']))->toBe([true, true, true])
        // A removed person cannot join, whatever the number is
        ->and($shapes($removed))->toBe([null, null, null])
        ->and($shapes($this->c['member']))->toBe([null, null, null])
        ->and($shapes($this->c['owner']))->toBe([null, null, null]);
    memberCall('GET', placePath(ApiRoutes::COMMUNITY), $this->c['outsider'])->assertOk()->assertJsonPath('data.is_full', true);

    // One free place: every answer is the one of before, key by key
    membersOfThePlans(5);
    expect($shapes(null))->toBe([null, null])->and($shapes($this->c['outsider']))->toBe([null, null, null])
        ->and(memberCall('GET', placePath(ApiRoutes::COMMUNITY), $this->c['outsider'])->json('data'))->not->toHaveKey('is_full');

    // By invitation only: "Join" is on none of these pages
    membersOfThePlans(4);
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    expect($shapes(null))->toBe([null, null])->and($shapes($this->c['outsider']))->toBe([null, null, null]);
});

test('a person who can leave an open community reads whether they find a place when they come back', function (string $role, ?int $most, bool $isSaid) {
    membersOfThePlans($most);
    $about = fn (): array => planPageProps(route('communities.about', ['communitySlug' => 'writers-club']), $this->c[$role]);

    $props = $about();
    // The page loads this part of itself again: a key that is gone would change nothing there
    expect($props)->toHaveKey('is_full', $isSaid)->and($props['community'])->not->toHaveKey('is_full')
        // Nobody who has no account can leave
        ->and(JoinDoor::placesAfterALeave($this->community->fresh(), null))->toBe(['joins_paused_until' => null, 'is_full' => false]);

    // By invitation, they need an invitation, whatever the places are
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    expect($about())->toHaveKey('is_full', false);
})->with([
    'a member of a full one' => ['member', 4, true],
    'a member of one over its number' => ['member', 2, true],
    'an admin of a full one' => ['admin', 4, true],
    'a member, with a free place' => ['member', 5, false],
    'a member of a community without a number' => ['member', null, false],
    // The owner cannot leave
    'the owner' => ['owner', 4, false],
]);

test('the door of a private and open community at a link to a program says it, and names nothing more', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Private]);
    $program = Program::factory()->create(['community_id' => $this->community->id]);
    foreach ([$program->slug, 'no-such-program'] as $slug) {
        $props = planPageProps(route('programs.show', ['communitySlug' => 'writers-club', 'programSlug' => $slug]), $this->c['outsider']);
        expect($props['kind'])->toBe('program')->and($props['community'])->toBe(['cuid' => $this->community->cuid, 'name' => 'Writers Club', 'slug' => 'writers-club', 'join_policy' => 'open', 'is_full' => true]);
    }
    // Every other page of this community keeps its silence
    $props = planPageProps(route('members.index', ['communitySlug' => 'writers-club']), $this->c['outsider']);
    expect($props['kind'])->toBe('community')->and($props['community'])->toBeNull()->and((string) json_encode($props))->not->toContain('is_full');
});

test('the page and the API of an invite link say it to a person who could join with it, whoever can join by themselves', function (KnowiiCommunityJoinPolicy $policy) {
    $this->community->update(['join_policy' => $policy]);
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $removed = newPerson();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $removed->id]);
    $page = function (?User $person) use ($link): array {
        newBrowser();
        $test = $person === null ? $this : $this->actingAs(User::query()->findOrFail($person->id), 'web');
        $test->get(route('invite-links.open', ['inviteLinkToken' => $link->token]));
        $props = $test->get(route('invite-links.show'))->viewData('page')['props'];

        return [$props['state'], $props['is_full'] ?? null];
    };
    $api = fn (User $person): array => [($answer = memberCall('GET', ApiRoutes::path(ApiRoutes::INVITE_LINK, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]), $person))->json('data.state'), $answer->json('data.is_full')];

    expect($page(null))->toBe(['join', true])->and($page($this->c['outsider']))->toBe(['join', true])->and($page($removed))->toBe(['blocked', null])->and($page($this->c['member']))->toBe(['member', null])
        ->and($api($this->c['outsider']))->toBe(['join', true])->and($api($removed))->toBe(['blocked', null])->and($api($this->c['member']))->toBe(['member', null]);

    membersOfThePlans(5);
    expect($page(null))->toBe(['join', null])->and($page($this->c['outsider']))->toBe(['join', null])
        ->and(memberCall('GET', ApiRoutes::path(ApiRoutes::INVITE_LINK, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]), $this->c['outsider'])->json('data'))->not->toHaveKey('is_full');

    // A link that ended says nothing about the community
    membersOfThePlans(4);
    $link->update(['expires_at' => now()->subDay()]);
    expect($page($this->c['outsider']))->toBe(['unusable', null]);
})->with(KnowiiCommunityJoinPolicy::cases());

test('no answer has a number, and the question reads no more rows than the plan has places', function () {
    Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public]);
    foreach (range(1, 6) as $ignored) {
        $this->community->users()->attach(newPerson(), ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $asked = [];
    DB::listen(static function ($query) use (&$asked): void {
        if (str_contains($query->sql, 'community_members') && str_contains($query->sql, 'count(')) {
            $asked[] = [$query->sql, $query->bindings];
        }
    });
    $answer = memberCall('GET', placePath(ApiRoutes::COMMUNITY), $this->c['outsider'])->assertOk();

    expect($answer->json('data.is_full'))->toBeTrue()->and($asked)->toHaveCount(1)
        ->and($asked[0][0])->toContain('limit 3')->and($answer->json('data'))->not->toHaveKey('member_count');
});

// ---------------------------------------------------------------------------------------------------------------------
// The email of an invitation
// ---------------------------------------------------------------------------------------------------------------------

test('the email of an invitation to a full community says it first, before a person creates an account for it, with the last day', function () {
    $this->travelTo('2026-12-29 13:20:00');
    $mail = fn (): string => (new CommunityInvitationMail(planInvitation(newPerson()), $this->c['owner']))->render();
    $sentence = 'Writers Club is full at the moment. You can join when there is a place, until Jan 5, 2027.';

    $full = $mail();
    // The date has the form of the last sentence of the email
    expect($full)->toContain($sentence)->toContain('The invitation expires on Jan 5, 2027.')->and(strpos($full, $sentence))->toBeLessThan(strpos($full, 'Create an account'))
        ->and($full)->not->toMatch('/\bplans?\b/i');
    membersOfThePlans(5);
    expect($mail())->not->toContain('is full');
});

test('the email of an invitation differs only by that sentence when the community is full', function () {
    $this->travelTo('2026-12-29 13:20:00');
    $invitation = planInvitation(newPerson());
    $mail = (new CommunityInvitationMail($invitation, $this->c['owner']))->build();
    $parts = static function (bool $isFull) use ($mail): array {
        $data = [...$mail->viewData, 'isFull' => $isFull];

        return ['html' => (string) app(Markdown::class)->render('emails.community-invitation', $data), 'text' => (string) app(Markdown::class)->renderText('emails.community-invitation', $data)];
    };
    [$full, $free] = [$parts(true), $parts(false)];
    $sentence = 'Writers Club is full at the moment. You can join when there is a place, until Jan 5, 2027.';

    expect($full['text'])->toContain($sentence)
        ->and(preg_replace('/\s+/', ' ', str_replace($sentence, '', $full['text'])))->toBe(preg_replace('/\s+/', ' ', $free['text']))
        ->and(preg_replace('#<p[^>]*>'.preg_quote($sentence, '#').'</p>\s*#', '', $full['html']))->toBe($free['html'])
        // Without it, one empty line stands between the first two sentences, as before
        ->and($free['text'])->toContain("community on Knowii.\n\nIf you do not have an account");
});

// ---------------------------------------------------------------------------------------------------------------------
// What the managers read
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The notice of the settings for this person, before a press
 *
 * @return array{message: string, plan_url?: string}|null
 */
function membersNotice(string $role): ?array
{
    $closed = PlanGate::closed(test()->community->fresh(), test()->c[$role]->fresh(), KnowiiPlanGate::Members)['closed_gates'] ?? null;

    return $closed === null ? null : ($closed()['members'] ?? null);
}

test('the owner and the admins read the number, and a moderator who can invite reads whom to ask', function (int $most, array $larger, string $owner, string $admin, bool $helps) {
    membersOfThePlans($most, ...$larger);
    DB::table('communities')->update(['moderator_permissions' => json_encode(['manage_members' => true])]);
    $more = $helps ? ['plan_url' => $this->url] : [];

    expect(membersNotice('owner'))->toBe(['message' => $owner, ...$more])->and(membersNotice('admin'))->toBe(['message' => $admin, ...$more])
        ->and(membersNotice('moderator'))->toBe(['message' => "\u{2068}Writers Club\u{2069} is full at the moment: nobody new can join. Ask the owner or an admin."])
        ->and(membersNotice('member'))->toBeNull()->and(membersNotice('outsider'))->toBeNull();
})->with([
    'all places' => [4, [6, 8, null], ...array_fill(0, 2, 'All 4 places for members are in use. Nobody new can join, and everybody who is in stays. For more, you need a larger plan.'), true],
    'over the number' => [3, [6, 8, null], ...array_fill(0, 2, 'You have 4 members. The most is 3 now. Nobody new can join, and everybody who is in stays. For more, you need a larger plan.'), true],
    'only the last plan has more' => [4, [4, 4, null], ...array_fill(0, 2, 'All 4 places for members are in use. Nobody new can join, and everybody who is in stays. For more, you need a larger plan.'), true],
    'no plan has more' => [4, [4, 4, 4], 'All 4 places for members are in use. Nobody new can join, and everybody who is in stays. For more, write to the team of this site.', 'All 4 places for members are in use. Nobody new can join, and everybody who is in stays. For more, the owner can write to the team of this site.', false],
]);

test('a large number is easy to read', function () {
    membersOfThePlans(1200, 5000);
    $rows = array_map(static fn (int $id): array => ['cuid' => 'member'.$id, 'community_id' => test()->community->id, 'user_id' => $id, 'role' => 'member'], User::factory()->count(1196)->create()->modelKeys());
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('community_members')->insert($chunk);
    }

    expect(membersNotice('owner')['message'])->toStartWith('All 1,200 places for members are in use.');
});

test('one place for members is the one of the owner, in the words too', function () {
    membersOfThePlans(1);
    $this->community->users()->detach();

    expect(membersNotice('owner')['message'])->toBe('The one place for members is in use. Nobody new can join. For more, you need a larger plan.');
});

test('a personal community has no notice about members', function () {
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    membersOfThePlans(1);

    expect(PlanGate::closed($personal, $this->c['owner'], KnowiiPlanGate::Members))->toBe([]);
});

test('the settings have the notice for each person who can invite, and a free place has none', function () {
    $settings = route('communities.settings', ['communitySlug' => 'writers-club']);
    expect(planPageProps($settings, $this->c['owner'])['closed_gates']['members']['plan_url'])->toBe($this->url);

    // A moderator without the right has no notice about the members
    DB::table('communities')->update(['moderator_permissions' => json_encode(['manage_members' => false, 'manage_spaces' => true])]);
    expect(planPageProps($settings, $this->c['moderator'])['closed_gates'] ?? null)->toBeNull();

    membersOfThePlans(5);
    expect(planPageProps($settings, $this->c['owner'])['closed_gates']['members'] ?? null)->toBeNull();
});

test('the pages of a file of invitations have the notice too, for each person who can invite', function () {
    DB::table('communities')->update(['moderator_permissions' => json_encode(['manage_members' => true])]);
    $import = InvitationImport::factory()->create(['community_id' => $this->community->id, 'user_id' => $this->c['owner']->id]);
    foreach ([route('invitation-imports.index', ['communitySlug' => 'writers-club']), route('invitation-imports.show', ['communitySlug' => 'writers-club', 'importCuid' => $import->cuid])] as $address) {
        expect(planPageProps($address, $this->c['owner'])['closed_gates']['members'])->toHaveKeys(['message', 'plan_url'])
            ->and(planPageProps($address, $this->c['moderator'])['closed_gates']['members'])->toHaveKeys(['message'])->not->toHaveKey('plan_url');
    }
});

test('to send an invitation to a full community is not refused', function () {
    memberCall('POST', placePath(ApiRoutes::COMMUNITY_INVITATIONS), $this->c['owner'], ['email' => 'new@example.com', 'role' => 'member'])->assertCreated();
    expect(CommunityInvitation::query()->count())->toBe(1);
});
