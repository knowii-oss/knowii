<?php

use App\ApiRoutes;
use App\Contracts\Communities\PausesJoins;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Communities\CommunityUpdated;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Inertia\InviteLinkController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\CommunityJoinBlock;
use App\Models\InviteLink;
use App\Models\MemberAlert;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\JoinDoor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * "Nobody new for 7 days" (#1910, ADR 0044, "Who can join", point 8). The community of the tests is public and open. The clock stands
 * still, so that each end is exact.
 */

const PAUSE_NOW = '2026-12-30 14:05:27.4';
const PAUSE_END = '2027-01-06T14:06:00Z';
const PAUSE_WORDS = "Nobody new can join \u{2068}Writers Club\u{2069} until 6 January 2027, 14:06.";
/** The ways of a person who comes by themselves */
const PAUSED_WAYS = ['by themselves', 'through a link'];

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(PAUSE_NOW);
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Writers Club', 'slug' => 'writers-club', 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
});

/**
 * The answer of the API for this person, with a session, or with a token that has these abilities. Null: a visitor
 *
 * @param  list<string>|null  $abilities
 */
function pauseCall(string $method, string $route, ?User $person, array $parameters = [], ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = $person === null ? null : User::query()->findOrFail($person->id);
    if ($person !== null) {
        $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);
    }

    return test()->json($method, '/'.ApiRoutes::path($route, $parameters === [] ? [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid] : $parameters));
}

/**
 * The pause starts now
 */
function pauseJoins(): void
{
    app(PausesJoins::class)->pause(test()->c['owner'], test()->community);
}

/**
 * A person comes in by themselves: `joined`, or the words of the refusal
 */
function comesIn(string $way, User $person): string
{
    $person = User::query()->findOrFail($person->id);
    try {
        $way === 'by themselves'
            ? app(JoinsCommunities::class)->join($person, Community::query()->findOrFail(test()->community->id))
            : app(JoinsCommunitiesThroughInviteLinks::class)->join($person, InviteLink::factory()->create(['community_id' => test()->community->id])->token);
    } catch (BusinessException $e) {
        return $e->getMessage();
    }

    return 'joined';
}

/**
 * The props of a page for a person, or for a visitor
 *
 * @return array<string, mixed>
 */
function pausePage(string $address, ?User $person): array
{
    newBrowser();
    $test = $person === null ? test() : test()->actingAs(User::query()->findOrFail($person->id), 'web');

    return $test->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->json('props');
}

// ---------------------------------------------------------------------------------------------------------------------
// The setting
// ---------------------------------------------------------------------------------------------------------------------

test('the owner and the admins stop the joins for exactly 7 days, and end the pause', function (string $role, ?array $abilities) {
    pauseCall('PUT', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c[$role], abilities: $abilities)->assertOk()
        ->assertJsonPath('message', 'Nobody new can join for 7 days')->assertJsonPath('data.cuid', $this->community->cuid)
        ->assertJsonPath('data.join_policy', 'open')->assertJsonPath('data.joins_paused_until', PAUSE_END);
    expect($this->community->fresh()->joins_paused_until?->toIso8601ZuluString())->toBe(PAUSE_END);

    expect(pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c[$role], abilities: $abilities)->assertOk()->assertJsonPath('message', 'People can join again')
        ->json('data'))->not->toHaveKey('joins_paused_until')
        ->and($this->community->fresh()->joins_paused_until)->toBeNull();
})->with(['the owner' => ['owner', null], 'an admin' => ['admin', null], 'a token of an admin' => ['admin', ['communities:write']]]);

test('the answer has the community as a read gives it', function () {
    foreach (['PUT', 'DELETE'] as $method) {
        $answer = pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertOk()->json('data');
        // The date of the change is the one of the write
        expect(collect($answer)->except('updated_at')->all())->toEqual(collect(pauseCall('GET', ApiRoutes::COMMUNITY, $this->c['owner'])->json('data'))->except('updated_at')->all());
    }
});

test('a new community has no pause, and an array of the model never tells the end', function () {
    pauseJoins();
    $column = 'joins_paused_until';
    expect(Community::factory()->create()->joinsPausedUntil())->toBeNull()
        ->and($this->community->fresh()->toArray())->not->toHaveKey($column)->and($this->community->fresh()->getAttributes())->toHaveKey($column);
});

test('nobody else starts or ends a pause', function () {
    // A moderator who has every right of a moderator too
    $this->community->update(['moderator_permissions' => array_fill_keys(array_column(KnowiiModeratorPermission::cases(), 'value'), true)]);
    pauseJoins();
    $before = $this->community->fresh()->getRawOriginal('joins_paused_until');
    $this->travel(1)->days();
    foreach (['PUT', 'DELETE'] as $method) {
        foreach (['moderator', 'member', 'outsider'] as $role) {
            pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c[$role])->assertForbidden();
        }
        pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'], abilities: ['communities:read', 'community-members:write'])->assertForbidden();
        newBrowser();
        pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, null)->assertUnauthorized();
        pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'], [ApiRoutes::PARAM_COMMUNITY => 'no-such-community'])->assertNotFound();
    }
    expect($this->community->fresh()->getRawOriginal('joins_paused_until'))->toBe($before);
});

test('a personal community has no pause', function () {
    $person = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $personal = $person->ownedCommunities()->sole();
    foreach (['PUT', 'DELETE'] as $method) {
        pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, $person, [ApiRoutes::PARAM_COMMUNITY => $personal->cuid])->assertBadRequest()->assertJsonPath('type', 'validationIssue');
        // Another person learns nothing of what it is
        pauseCall($method, ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['outsider'], [ApiRoutes::PARAM_COMMUNITY => $personal->cuid])->assertForbidden();
    }
    expect($personal->fresh()->joins_paused_until)->toBeNull();
});

test('a new pause during a pause starts from now, and the open pages hear about each real change one time', function () {
    Event::fake([CommunityUpdated::class]);
    pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertOk();
    Event::assertNotDispatched(CommunityUpdated::class);

    pauseCall('PUT', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertJsonPath('data.joins_paused_until', PAUSE_END);
    Event::assertDispatchedTimes(CommunityUpdated::class, 1);
    $this->travel(2)->days();
    pauseCall('PUT', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['admin'])->assertJsonPath('data.joins_paused_until', '2027-01-08T14:06:00Z');
    Event::assertDispatchedTimes(CommunityUpdated::class, 2);
    foreach ([1, 2] as $ignored) {
        pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertOk();
        Event::assertDispatchedTimes(CommunityUpdated::class, 3);
    }

    // A pause that is over by itself: nothing to end
    pauseJoins();
    $this->travel(8)->days();
    pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertOk();
    Event::assertDispatchedTimes(CommunityUpdated::class, 4);
});

test('the log says who started and who ended a pause', function () {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        str_contains($line->message, 'pause of joins') && $lines[] = $line->context;
    });
    pauseCall('PUT', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertOk();
    pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['admin'])->assertOk();
    pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['admin'])->assertOk();

    expect($lines)->toBe([
        ['community' => $this->community->cuid, 'until' => PAUSE_END, 'by' => $this->c['owner']->cuid],
        ['community' => $this->community->cuid, 'until' => null, 'by' => $this->c['admin']->cuid],
    ]);
});

test('the people who can end the pause read its end on the community and in the settings, and nobody else does', function () {
    // A community with a public space gives its small shape to a person who is no member
    Space::factory()->create(['community_id' => $this->community->id, 'type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public]);
    $read = fn (string $role): array => pauseCall('GET', ApiRoutes::COMMUNITY, $this->c[$role])->assertOk()->json('data');
    $settings = fn (string $role): array => pausePage(route('communities.settings', ['communitySlug' => 'writers-club']), $this->c[$role])['community'];
    $this->community->update(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), 'manage_spaces' => true]]);
    // Without a pause the key is not there, so every answer is the one of before
    foreach (['owner', 'admin', 'moderator', 'member', 'outsider'] as $role) {
        expect($read($role))->not->toHaveKey('joins_paused_until');
    }
    expect($settings('owner'))->not->toHaveKey('joins_paused_until');

    pauseJoins();
    foreach (['owner', 'admin'] as $role) {
        expect($read($role))->toHaveKey('joins_paused_until', PAUSE_END)->and($settings($role))->toHaveKey('joins_paused_until', PAUSE_END)
            // The list of the communities of a person has the small shape
            ->and((string) pauseCall('GET', ApiRoutes::COMMUNITIES, $this->c[$role])->assertOk()->getContent())->toContain($this->community->cuid)->not->toContain('joins_paused_until');
    }
    foreach (['moderator', 'member'] as $role) {
        expect($read($role))->not->toHaveKey('joins_paused_until');
    }
    expect($settings('moderator'))->not->toHaveKey('joins_paused_until');

    $this->travelTo(PAUSE_END);
    expect($read('owner'))->not->toHaveKey('joins_paused_until')->and($settings('owner'))->not->toHaveKey('joins_paused_until');
});

test('a pause stays when the community gets another owner, and when "Who can join" changes', function () {
    pauseJoins();
    app(UpdatesCommunityJoinPolicy::class)->update($this->c['admin'], $this->community->fresh(), ['join_policy' => 'invitation']);
    app(UpdatesCommunityJoinPolicy::class)->update($this->c['admin'], $this->community->fresh(), ['join_policy' => 'open']);
    app(TransfersCommunityOwnership::class)->transfer($this->c['owner'], $this->community->fresh(), ['member' => $this->c['member']->cuid, 'password' => 'password']);

    expect($this->community->fresh()->joinsPausedUntil()?->toIso8601ZuluString())->toBe(PAUSE_END)
        ->and($this->community->fresh()->owner_id)->toBe($this->c['member']->id);
    // The owner before is an admin now
    pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c['owner'])->assertOk();
});

// ---------------------------------------------------------------------------------------------------------------------
// The ways in
// ---------------------------------------------------------------------------------------------------------------------

test('a person who comes by themselves reads until when, one time and without a reason, and nothing changes', function (string $way) {
    pauseJoins();
    $link = InviteLink::factory()->create(['community_id' => $this->community->id, 'max_uses' => 1]);
    $join = fn (): TestResponse => $way === 'by themselves'
        ? pauseCall('POST', ApiRoutes::COMMUNITY_MEMBERSHIP, $this->c['outsider'])
        : pauseCall('POST', ApiRoutes::INVITE_LINK_MEMBERSHIP, $this->c['outsider'], [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]);
    Event::fake([CommunityMembersChanged::class]);
    $errors = 0;
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$errors): void {
        $errors += (int) in_array($line->level, ['error', 'critical'], true);
    });

    $join()->assertUnprocessable()->assertJsonPath('category', 'business')->assertJsonPath('message', PAUSE_WORDS)
        ->assertJsonPath('metadata', ['reason' => 'joins_paused', 'until' => PAUSE_END])->assertJsonPath('errors', []);
    expect($this->c['outsider']->fresh()->belongsToCommunity($this->community))->toBeFalse()
        ->and($link->fresh()->uses_count)->toBe(0)->and(DB::table('invite_link_uses')->count())->toBe(0)->and($errors)->toBe(0);
    Event::assertNotDispatched(CommunityMembersChanged::class);

    // One second before the end, and at the end: the minute that the sentence says
    $this->travelTo('2027-01-06 14:05:59');
    $join()->assertUnprocessable();
    $this->travelTo('2027-01-06 14:06:00');
    $join()->assertSuccessful();
    expect($this->c['outsider']->fresh()->belongsToCommunity($this->community))->toBeTrue();
})->with(PAUSED_WAYS);

test('after "End the pause" people come in again', function (string $way) {
    pauseJoins();
    expect(comesIn($way, $this->c['outsider']))->toBe(PAUSE_WORDS);
    app(PausesJoins::class)->end($this->c['admin'], $this->community->fresh());
    expect(comesIn($way, $this->c['outsider']))->toBe('joined');
})->with(PAUSED_WAYS);

test('the end is in the time zone of the person', function () {
    pauseJoins();
    $this->c['outsider']->forceFill(['time_zone' => 'Asia/Tokyo'])->save();
    expect(comesIn('by themselves', $this->c['outsider']))->toBe("Nobody new can join \u{2068}Writers Club\u{2069} until 6 January 2027, 23:06.");

    // The year is there too when it is the one of today
    $this->travelTo('2027-01-05 09:00:00');
    expect(comesIn('by themselves', $this->c['outsider']))->toBe("Nobody new can join \u{2068}Writers Club\u{2069} until 6 January 2027, 23:06.");
});

test('the sentence says the minute also when the pause ends in the last minute of a day', function () {
    $this->travelTo('2026-12-30 23:58:10');
    pauseJoins();
    $this->c['outsider']->forceFill(['time_zone' => 'UTC'])->save();
    expect(comesIn('by themselves', $this->c['outsider']))->toBe("Nobody new can join \u{2068}Writers Club\u{2069} until 6 January 2027, 23:59.");
});

test('a person whom the team invites by email comes in during a pause', function (KnowiiCommunityJoinPolicy $policy) {
    $this->community->update(['join_policy' => $policy]);
    pauseJoins();
    $invite = fn (User $person) => $this->community->communityInvitations()->create(['email' => $person->email, 'role' => KnowiiCommunityMemberRole::Member]);
    // The team invites a person during the pause, and somebody whom a manager removed before
    $blocked = User::factory()->withUserProfile()->create();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $blocked->id]);
    foreach ([$this->c['outsider'], $blocked] as $person) {
        app(AcceptsCommunityInvitations::class)->accept($person, $invite($person));
        expect($person->fresh()->belongsToCommunity($this->community))->toBeTrue();
    }
})->with(KnowiiCommunityJoinPolicy::cases());

test('the other rules answer first: a pause says nothing to a person who could not come in', function (string $way) {
    $unverified = User::factory()->withUserProfile()->unverified()->create();
    $removed = User::factory()->withUserProfile()->create();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $removed->id]);
    $answers = fn (): array => array_map(fn (User $person): string => comesIn($way, $person), [$this->c['member'], $this->c['owner'], $unverified, $removed]);
    $before = $answers();
    pauseJoins();

    expect($answers())->toBe($before)->and($before)->each->not->toBe('joined');
    if ($way === 'by themselves') {
        $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
        expect(comesIn($way, $this->c['outsider']))->toStartWith('This community is by invitation only.');
    }
})->with(PAUSED_WAYS);

test('a link that does not work gives its answer of before, without the name of the community', function (array $link) {
    $token = InviteLink::factory()->create(['community_id' => $this->community->id, ...$link])->token;
    $answer = function () use ($token): array {
        $response = pauseCall('POST', ApiRoutes::INVITE_LINK_MEMBERSHIP, $this->c['outsider'], [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $token]);

        return [$response->status(), $response->json()];
    };
    $before = $answer();
    pauseJoins();
    expect($answer())->toBe($before)->and($before[0])->not->toBe(200)->and((string) json_encode($before))->not->toContain('Writers Club');
})->with(['off' => [['active' => false]], 'over' => [['expires_at' => '2026-12-29 12:00:00']], 'used' => [['max_uses' => 1, 'uses_count' => 1]]]);

test('a link of a community by invitation has the pause too', function () {
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    pauseJoins();
    expect(comesIn('through a link', $this->c['outsider']))->toBe(PAUSE_WORDS);
});

test('a person who left comes back when the pause is over', function () {
    pauseJoins();
    app(LeavesCommunities::class)->leave($this->c['member'], $this->community->fresh());
    expect(comesIn('by themselves', $this->c['member']))->toBe(PAUSE_WORDS);
    $this->travelTo(PAUSE_END);
    expect(comesIn('by themselves', $this->c['member']))->toBe('joined');
});

// ---------------------------------------------------------------------------------------------------------------------
// The doors
// ---------------------------------------------------------------------------------------------------------------------

test('each place that asks a person to join says the end, and no other place does', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public, 'slug' => 'general']);
    $addresses = [route('communities.show', ['communitySlug' => 'writers-club']), route('spaces.show', ['communitySlug' => 'writers-club', 'spaceSlug' => 'general'])];
    $members = route('members.index', ['communitySlug' => 'writers-club']);
    $removed = User::factory()->withUserProfile()->create();
    CommunityJoinBlock::query()->create(['community_id' => $this->community->id, 'user_id' => $removed->id]);
    $shapes = fn (?User $person): array => array_map(static fn (string $address): mixed => pausePage($address, $person)['community']['joins_paused_until'] ?? null, $person === null ? $addresses : [...$addresses, $members]);

    expect($shapes(null))->toBe([null, null])->and($shapes($this->c['outsider']))->toBe([null, null, null]);
    pauseJoins();
    expect($shapes(null))->toBe([PAUSE_END, PAUSE_END])->and($shapes($this->c['outsider']))->toBe([PAUSE_END, PAUSE_END, PAUSE_END])
        ->and($shapes($removed))->toBe([null, null, null])->and($shapes($this->c['member']))->toBe([null, null, null]);
    pauseCall('GET', ApiRoutes::COMMUNITY, $this->c['outsider'])->assertOk()->assertJsonPath('data.joins_paused_until', PAUSE_END);

    // By invitation only, "Join" is on none of these pages
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    expect($shapes(null))->toBe([null, null])->and($shapes($this->c['outsider']))->toBe([null, null, null]);
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->travelTo(PAUSE_END);
    expect($shapes(null))->toBe([null, null])->and($shapes($this->c['outsider']))->toBe([null, null, null]);
});

test('the door of a private and open community at a link to a program says it, and the other doors keep their silence', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Private]);
    $program = Program::factory()->create(['community_id' => $this->community->id]);
    pauseJoins();
    foreach ([$program->slug, 'no-such-program'] as $slug) {
        expect(pausePage(route('programs.show', ['communitySlug' => 'writers-club', 'programSlug' => $slug]), $this->c['outsider'])['community'])
            ->toBe(['cuid' => $this->community->cuid, 'name' => 'Writers Club', 'slug' => 'writers-club', 'join_policy' => 'open', 'joins_paused_until' => PAUSE_END]);
    }
    $props = pausePage(route('members.index', ['communitySlug' => 'writers-club']), $this->c['outsider']);
    expect($props['community'])->toBeNull()->and((string) json_encode($props))->not->toContain('joins_paused_until');
});

test('the page and the API of an invite link say the end to a person who could join with it', function (KnowiiCommunityJoinPolicy $policy) {
    $this->community->update(['join_policy' => $policy]);
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $page = function (?User $person) use ($link): array {
        newBrowser();
        $test = $person === null ? $this : $this->actingAs(User::query()->findOrFail($person->id), 'web');
        $test->get(route('invite-links.open', ['inviteLinkToken' => $link->token]));
        $props = $test->get(route('invite-links.show'))->viewData('page')['props'];

        return [$props['state'], $props['joins_paused_until'] ?? null];
    };
    $api = fn (User $person): array => [($answer = pauseCall('GET', ApiRoutes::INVITE_LINK, $person, [ApiRoutes::PARAM_INVITE_LINK_TOKEN => $link->token]))->json('data.state'), $answer->json('data.joins_paused_until')];

    expect($page(null))->toBe(['join', null])->and($api($this->c['outsider']))->toBe(['join', null]);
    pauseJoins();
    expect($page(null))->toBe(['join', PAUSE_END])->and($page($this->c['outsider']))->toBe(['join', PAUSE_END])->and($page($this->c['member']))->toBe(['member', null])
        ->and($api($this->c['outsider']))->toBe(['join', PAUSE_END])->and($api($this->c['member']))->toBe(['member', null]);

    // The press says it in the place of the button, and the browser keeps the link
    newBrowser();
    $this->actingAs($this->c['outsider'], 'web')->get(route('invite-links.open', ['inviteLinkToken' => $link->token]));
    $this->post(route('invite-links.join'), ['community' => $this->community->cuid])->assertRedirect(route('invite-links.show'))
        ->assertSessionHasErrors([InviteLinkController::CLOSED_KEY => PAUSE_WORDS])->assertSessionDoesntHaveErrors([InviteLinkController::ERROR_KEY]);

    $link->update(['expires_at' => now()->subDay()]);
    expect($page($this->c['outsider']))->toBe(['unusable', null]);
})->with(KnowiiCommunityJoinPolicy::cases());

test('a person who can leave an open community reads until when they cannot come back', function () {
    $about = fn (string $role): array => pausePage(route('communities.about', ['communitySlug' => 'writers-club']), $this->c[$role]);
    // The page loads this part of itself again, so the key is always there
    expect($about('member'))->toHaveKey('joins_paused_until', null);
    pauseJoins();
    foreach (['member' => PAUSE_END, 'admin' => PAUSE_END, 'owner' => null] as $role => $until) {
        expect($about($role))->toHaveKey('joins_paused_until', $until);
    }
    expect(JoinDoor::placesAfterALeave($this->community->fresh(), null)['joins_paused_until'])->toBeNull();
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    expect($about('member'))->toHaveKey('joins_paused_until', null);
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->travel(8)->days();
    expect($about('member'))->toHaveKey('joins_paused_until', null);
});

test('the export of the community has the end of the pause', function () {
    Storage::fake('local');
    $export = function (): mixed {
        expect(Artisan::call('communities:export', ['slug' => 'writers-club']))->toBe(0);
        $zip = new ZipArchive;
        expect($zip->open(trim(Artisan::output())))->toBeTrue();

        return json_decode((string) $zip->getFromName('community.json'), true)['community']['joins_paused_until'];
    };
    expect($export())->toBeNull();
    pauseJoins();
    expect($export())->toStartWith('2027-01-06T14:06:00');
    // Also after it is over
    $this->travelTo(PAUSE_END);
    expect($export())->toStartWith('2027-01-06T14:06:00');
});

// ---------------------------------------------------------------------------------------------------------------------
// With the plans
// ---------------------------------------------------------------------------------------------------------------------

test('a community that is full and has a pause says the pause only, and writes no message about the places', function (string $way) {
    plansConfigured();
    config()->set('plans.plans.0.limits.members', 4);
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'acorn']);
    pauseJoins();

    expect(comesIn($way, $this->c['outsider']))->toBe(PAUSE_WORDS)->and(MemberAlert::query()->count())->toBe(0)
        ->and(JoinDoor::places($this->community->fresh(), null))->toBe(['joins_paused_until' => PAUSE_END])
        ->and(JoinDoor::placesAfterALeave($this->community->fresh(), $this->c['member']))->toBe(['joins_paused_until' => PAUSE_END, 'is_full' => true]);

    app(PausesJoins::class)->end($this->c['owner'], $this->community->fresh());
    expect(comesIn($way, $this->c['outsider']))->toContain(' is full at the moment.')
        ->and(JoinDoor::places($this->community->fresh(), null))->toBe(['is_full' => true]);
})->with(PAUSED_WAYS);

test('the owner and the admins can start and end a pause on every plan', function (?string $plan) {
    plansConfigured();
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => $plan]);
    foreach (['owner', 'admin'] as $role) {
        pauseCall('PUT', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c[$role])->assertOk()->assertJsonPath('data.joins_paused_until', PAUSE_END);
        pauseCall('DELETE', ApiRoutes::COMMUNITY_JOIN_PAUSE, $this->c[$role])->assertOk();
    }
})->with(['acorn', 'birch', 'oak', 'forest', 'no plan yet' => null]);

// ---------------------------------------------------------------------------------------------------------------------
// At the same moment
// ---------------------------------------------------------------------------------------------------------------------

const PAUSE_LOCK = '/from "communities" .* for no key update$/';

/**
 * An open community with an owner and an admin, outside of the transaction of the test
 *
 * @param  Closure(Community, User, User, User): void  $test  The community, its owner, its admin and a person who comes
 */
function pauseRace(bool $hasPlans, Closure $test): void
{
    $hasPlans && plansConfigured();
    withoutTestTransaction(function () use ($hasPlans, $test): void {
        [$owner, $admin, $person] = User::factory()->withUserProfile()->count(3)->create();
        $community = Community::factory()->create(['owner_id' => $owner->id, 'name' => 'Writers Club', 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
        $hasPlans && DB::table('communities')->update(['plan_key' => 'oak']);
        $community->users()->attach($admin, ['role' => KnowiiCommunityMemberRole::Admin]);
        test()->community = $community;
        $test($community, $owner, $admin, $person);
    });
}

test('a person who waits for the start of a pause does not come in', function (string $way, bool $hasPlans) {
    pauseRace($hasPlans, function (Community $community, User $owner, User $admin, User $person) use ($way): void {
        $answer = changesAtTheSameMoment(fn () => app(PausesJoins::class)->pause($owner, Community::query()->findOrFail($community->id)), fn (): string => comesIn($way, $person), $way === 'by themselves' ? '/from "communities" .* for update$/' : PAUSE_LOCK);

        expect($answer)->toBe(PAUSE_WORDS)->and($community->users()->whereKey($person->id)->exists())->toBeFalse();
    });
})->with(PAUSED_WAYS)->with(['with plans' => true, 'without plans' => false]);

test('a person who came before the pause stays', function (string $way) {
    pauseRace(false, function (Community $community, User $owner, User $admin, User $person) use ($way): void {
        changesAtTheSameMoment(function () use ($way, $person): void {
            expect(comesIn($way, $person))->toBe('joined');
        }, fn () => app(PausesJoins::class)->pause(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id)), PAUSE_LOCK);

        expect($community->users()->whereKey($person->id)->exists())->toBeTrue()->and($community->fresh()->joinsPausedUntil())->not->toBeNull();
    });
})->with(PAUSED_WAYS);

test('a person who loses the right while they wait starts and ends no pause', function (string $act, string $who) {
    pauseRace(false, function (Community $community, User $owner, User $admin, User $person) use ($act, $who): void {
        $act === 'end' && app(PausesJoins::class)->pause($owner, $community->fresh());
        $before = $community->fresh()->getRawOriginal('joins_paused_until');
        $loses = function () use ($community, $admin, $person, $who): void {
            $locked = Community::query()->whereKey($community->id)->lockForUpdate()->sole();
            $who === 'the owner' ? $locked->update(['owner_id' => $person->id]) : $locked->users()->updateExistingPivot($admin->id, ['role' => KnowiiCommunityMemberRole::Member]);
        };
        $waits = $who === 'the owner' ? $owner : $admin;

        expect(fn () => changesAtTheSameMoment($loses, fn () => app(PausesJoins::class)->{$act}(User::query()->findOrFail($waits->id), Community::query()->findOrFail($community->id)), PAUSE_LOCK))->toThrow(AuthorizationException::class)
            ->and($community->fresh()->getRawOriginal('joins_paused_until'))->toBe($before);
    });
})->with(['pause', 'end'])->with(['the owner', 'an admin']);
