<?php

use App\ApiRoutes;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Events\Communities\CommunityUpdated;
use App\Exceptions\PlanRefusalException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * A private community, and one by invitation only (#1910, ADR 0090): the rule `private` of a plan. The plans are the ones of
 * plansConfigured(): Acorn is the first one and has nothing, Birch has programs, and Oak is the smallest one with the rule. A community
 * that is private, or by invitation, stays so on every plan.
 */

const PRIVATE_OAK = "\u{2068}Oak\u{2069}";
const NEW_COMMUNITY_IS_OPEN = 'A new community here is open to everybody with an account. Send `visibility: public` and `join_policy: open`.';

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Open]);
    plansConfigured();
    privatePlan('birch');
    $this->url = route('communities.plan', ['communitySlug' => $this->community->slug]);
});

function privatePlan(?string $plan, ?string $kept = null): void
{
    DB::table('communities')->where('id', test()->community->id)->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);
}

/**
 * This person changes the community, with a session, or with a token that has these abilities
 *
 * @param  'visibility'|'join_policy'  $field
 * @param  array<string, mixed>  $body
 * @param  list<string>|null  $abilities
 */
function privateCall(string $role, string $field, array $body, ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail(test()->c[$role]->id);
    $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);

    return test()->patchJson('/'.ApiRoutes::path($field === 'visibility' ? ApiRoutes::COMMUNITY : ApiRoutes::COMMUNITY_JOIN_POLICY, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]), $body);
}

/**
 * @param  array<string, mixed>  $body
 */
function newCommunityCall(array $body, ?User $person = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs(($person ?? test()->c['owner'])->fresh(), 'web')->postJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITIES), ['name' => 'Night Readers', ...$body]);
}

/**
 * The two values of the community that a plan can hold
 *
 * @return array{string, string}
 */
function privateValues(?Community $community = null): array
{
    $row = ($community ?? test()->community)->fresh();

    return [$row->visibility->value, $row->join_policy->value];
}

const TO_PRIVATE = ['visibility', ['visibility' => 'private']];
const TO_INVITATION = ['join_policy', ['join_policy' => 'invitation']];

test('each reader gets the refusal at its field, and only who reads the plan gets its name', function (string $role, array $change, ?array $abilities, string $words, bool $readsThePlan) {
    privateCall($role, ...[...$change, $abilities])->assertForbidden()
        ->assertJsonPath('category', 'business')->assertJsonPath('type', 'authorizationIssue')
        ->assertJsonPath('message', $words)->assertJsonPath('errors', [$change[0] => [$words]])
        ->assertJsonPath('metadata', $readsThePlan ? ['reason' => 'plan_required', 'feature' => 'private', 'plan' => 'oak', 'plan_url' => $this->url] : ['reason' => 'not_available']);
    expect(privateValues())->toBe(['public', 'open']);
})->with([
    'the owner, private' => ['owner', TO_PRIVATE, null, 'A private community is in the plan '.PRIVATE_OAK.'.', true],
    'the owner, private, with a token that reads the community' => ['owner', TO_PRIVATE, ['communities:write', 'communities:read'], 'A private community is in the plan '.PRIVATE_OAK.'.', true],
    'the owner, private, with a token that does not' => ['owner', TO_PRIVATE, ['communities:write'], 'This community cannot become private at the moment.', false],
    'the owner, by invitation' => ['owner', TO_INVITATION, null, 'A community by invitation only is in the plan '.PRIVATE_OAK.'.', true],
    'an admin, by invitation' => ['admin', TO_INVITATION, null, 'A community by invitation only is in the plan '.PRIVATE_OAK.'.', true],
    'an admin, by invitation, with a token that does not read the community' => ['admin', TO_INVITATION, ['communities:write'], 'This community cannot be by invitation only at the moment.', false],
]);

test('without a plan that has it, the words say who can help, and no page can', function (string $role, array $change, string $words) {
    config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'private' => false], config()->array('plans.plans')));

    privateCall($role, ...$change)->assertForbidden()->assertJsonPath('message', $words)->assertJsonPath('metadata', ['reason' => 'plan_required', 'feature' => 'private', 'plan' => null]);
})->with([
    'the owner, private' => ['owner', TO_PRIVATE, 'No plan of this site has private communities. Write to the team of this site.'],
    'the owner, by invitation' => ['owner', TO_INVITATION, 'No plan of this site has communities by invitation only. Write to the team of this site.'],
    'an admin, by invitation' => ['admin', TO_INVITATION, 'No plan of this site has communities by invitation only. The owner can write to the team of this site.'],
]);

test('the right of the person comes first: who may not do it gets the answer of today', function () {
    $answers = fn (): array => array_map(static fn (string $role): array => array_map(static fn (array $change): array => [($answer = privateCall($role, ...$change))->status(), $answer->getContent()], [TO_PRIVATE, TO_INVITATION]), ['moderator', 'member', 'outsider']);

    // The log says nothing of a change that this person may not do
    $logged = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $entry) use (&$logged): void {
        $logged[] = $entry->message;
    });
    $refused = $answers();
    expect(array_filter($logged, static fn (string $message): bool => str_contains(strtolower($message), 'community')))->toBe([]);
    expect(privateCall('admin', ...TO_PRIVATE)->assertForbidden()->json('category'))->not->toBe('business');
    // Also before what is wrong with the request
    foreach (['visibility', 'join_policy'] as $field) {
        privateCall('member', $field, [$field => 'x'])->assertForbidden();
    }
    config()->set('plans', null);
    expect($refused)->toBe($answers())->and(array_unique(array_merge(...array_map(static fn (array $of): array => array_column($of, 0), $refused))))->toBe([403]);
});

test('a public and open community saves its settings on a plan that does not have it', function () {
    // The form of the settings sends every field at once, also the values that stay
    privateCall('owner', 'visibility', ['name' => 'Loud Readers', 'description' => 'We read', 'visibility' => 'public'])->assertOk()->assertJsonPath('data.name', 'Loud Readers');
    privateCall('owner', 'visibility', ['name' => 'Louder Readers'])->assertOk();
    privateCall('admin', 'join_policy', ['join_policy' => 'open'])->assertOk();
    expect(privateValues())->toBe(['public', 'open']);
});

test('a public community that is by invitation asks before it becomes private, and a private one that is open before it is by invitation', function (array $values, array $change) {
    $this->community->update($values);

    privateCall('owner', ...$change)->assertForbidden()->assertJsonPath('metadata.reason', 'plan_required');
    expect(privateValues())->toBe([$values['visibility']->value, $values['join_policy']->value]);
})->with([
    'public and by invitation' => [['visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation], TO_PRIVATE],
    'private and open' => [['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Open], TO_INVITATION],
]);

test('a personal community reads its own rule, and never a word about a plan', function () {
    $personal = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $community = $personal->ownedCommunities()->sole();
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'birch']);

    $this->actingAs($personal, 'web')->patchJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]), ['visibility' => 'private'])
        ->assertBadRequest()->assertJsonPath('errors.visibility', ['A personal community stays personal, and a shared community cannot become personal']);
    expect(privateValues($community))->toBe(['personal', 'invitation']);
});

test('a community that is private, or by invitation, stays so, and everything else can change', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation]);

    // The form of the settings sends every field at once
    privateCall('owner', 'visibility', ['name' => 'Quiet Readers', 'description' => 'We read', 'visibility' => 'private'])->assertOk()->assertJsonPath('data.name', 'Quiet Readers')->assertJsonPath('data.visibility', 'private');
    privateCall('admin', ...TO_INVITATION)->assertOk();
    privateCall('owner', 'visibility', ['direct_messages_enabled' => false])->assertOk();
    expect(privateValues())->toBe(['private', 'invitation']);

    // Out is always free, and there is no way back
    privateCall('admin', 'join_policy', ['join_policy' => 'open'])->assertOk()->assertJsonPath('data.join_policy', 'open');
    // Still private: one rule does not open the other one
    privateCall('admin', ...TO_INVITATION)->assertForbidden();
    privateCall('owner', 'visibility', ['visibility' => 'public'])->assertOk();
    privateCall('owner', ...TO_PRIVATE)->assertForbidden();
    expect(privateValues())->toBe(['public', 'open']);
});

test('a community whose plan has it, or had it before, and one that nobody settled, can become private and by invitation', function (?string $plan, ?string $kept) {
    privatePlan($plan, $kept);

    privateCall('owner', ...TO_PRIVATE)->assertOk()->assertJsonPath('data.visibility', 'private');
    privateCall('admin', ...TO_INVITATION)->assertOk()->assertJsonPath('data.join_policy', 'invitation');
    expect(privateValues())->toBe(['private', 'invitation']);
})->with(['its plan has it' => ['oak', null], 'the plan of before had it' => ['acorn', 'oak'], 'an exemption' => ['all', null], 'nobody settled it yet' => [null, null]]);

test('the community of now counts, and not the one that the request read before', function () {
    $owner = $this->c['owner'];
    $stale = function (array $read): Community {
        $community = $this->community->fresh();
        $community->forceFill($read)->syncOriginal();

        return $community;
    };
    $private = fn (Community $community): Community => app(UpdatesCommunities::class)->update($owner, $community, ['visibility' => 'private']);
    $invitation = fn (Community $community): Community => app(UpdatesCommunityJoinPolicy::class)->update($owner, $community, ['join_policy' => 'invitation']);

    // It was private when the request read it, and it is public now
    expect(fn () => $private($stale(['visibility' => 'private'])))->toThrow(PlanRefusalException::class)
        ->and(fn () => $invitation($stale(['join_policy' => 'invitation'])))->toThrow(PlanRefusalException::class);
    // The plan too
    expect(fn () => $private($stale(['plan_key' => 'oak'])))->toThrow(PlanRefusalException::class);
    privatePlan('oak');
    expect($private($stale(['visibility' => 'private', 'plan_key' => 'birch']))->visibility)->toBe(KnowiiCommunityVisibility::Private)
        ->and($invitation($stale(['join_policy' => 'invitation']))->join_policy)->toBe(KnowiiCommunityJoinPolicy::Invitation)
        // It is what the answer says
        ->and(privateValues())->toBe(['private', 'invitation']);
    // It was public when the request read it, and it is private now: nothing to ask
    privatePlan('birch');
    expect($private($stale(['visibility' => 'public']))->visibility)->toBe(KnowiiCommunityVisibility::Private)
        ->and($invitation($stale(['join_policy' => 'open']))->join_policy)->toBe(KnowiiCommunityJoinPolicy::Invitation);
});

test('a transfer and a role that goes down count at once: the person has the right of the new role', function () {
    [$owner, $admin, $read] = [$this->c['owner'], $this->c['admin'], $this->community->fresh()];
    // The owner of before is an admin now
    DB::table('communities')->where('id', $read->id)->update(['owner_id' => $admin->id]);
    DB::table('community_members')->where('community_id', $read->id)->where('user_id', $admin->id)->update(['user_id' => $owner->id]);

    expect(fn () => app(UpdatesCommunities::class)->update($owner, $read, ['name' => 'Renamed']))->toThrow(AuthorizationException::class);
    app(UpdatesCommunityJoinPolicy::class)->update($owner, $read, ['join_policy' => 'open']);
    // And a member after that
    DB::table('community_members')->where('community_id', $read->id)->where('user_id', $owner->id)->update(['role' => 'member']);
    expect(fn () => app(UpdatesCommunityJoinPolicy::class)->update($owner, $read, ['join_policy' => 'open']))->toThrow(AuthorizationException::class)
        ->and($this->community->fresh()->name)->toBe($read->name);
});

test('the right is the one of now, and not the one of the community that the request read before', function (Closure $change) {
    $before = $this->community->fresh();
    DB::table('communities')->where('id', $this->community->id)->update(['owner_id' => $this->c['outsider']->id]);

    expect(fn () => $change($this->c['owner'], $before))->toThrow(AuthorizationException::class)
        ->and($this->community->fresh()->name)->toBe($before->name)->and(privateValues())->toBe(['public', 'open']);
})->with([
    'the details' => [static fn (User $person, Community $community): Community => app(UpdatesCommunities::class)->update($person, $community, ['name' => 'Renamed', 'visibility' => 'public'])],
    // Before the plan answers
    'private' => [static fn (User $person, Community $community): Community => app(UpdatesCommunities::class)->update($person, $community, ['visibility' => 'private'])],
    'who can join' => [static fn (User $person, Community $community): Community => app(UpdatesCommunityJoinPolicy::class)->update($person, $community, ['join_policy' => 'open'])],
    'by invitation' => [static fn (User $person, Community $community): Community => app(UpdatesCommunityJoinPolicy::class)->update($person, $community, ['join_policy' => 'invitation'])],
]);

test('a refusal leaves nothing behind, and the log has no error for it', function () {
    Event::fake([CommunityUpdated::class]);
    Exceptions::fake();
    $before = $this->community->fresh()->getAttributes();

    privateCall('owner', 'visibility', ['name' => 'Quiet Readers', 'visibility' => 'private'])->assertForbidden();
    privateCall('admin', ...TO_INVITATION)->assertForbidden();
    newCommunityCall(['visibility' => 'private'])->assertForbidden();

    expect($this->community->fresh()->getAttributes())->toBe($before);
    Event::assertNotDispatched(CommunityUpdated::class);
    Exceptions::assertNothingReported();
});

test('a new shared community of an instance whose first plan does not have it is open, and the request has to say so', function (array $body, string $field) {
    $communities = Community::query()->count();

    newCommunityCall($body)->assertForbidden()
        ->assertJsonPath('category', 'business')->assertJsonPath('message', NEW_COMMUNITY_IS_OPEN)
        ->assertJsonPath('errors', [$field => [NEW_COMMUNITY_IS_OPEN]])
        // Every account can ask for one: no name of a plan
        ->assertJsonPath('metadata', ['reason' => 'not_available']);
    expect(Community::query()->count())->toBe($communities);
})->with([
    'private' => [['visibility' => 'private'], 'visibility'],
    'private, and open' => [['visibility' => 'private', 'join_policy' => 'open'], 'visibility'],
    'private, and by invitation' => [['visibility' => 'private', 'join_policy' => 'invitation'], 'visibility'],
    'by invitation' => [['visibility' => 'public', 'join_policy' => 'invitation'], 'join_policy'],
    // Nothing becomes open in silence
    'public, and no word about who can join' => [['visibility' => 'public'], 'join_policy'],
]);

test('it is created when the request says that it is open, and a personal one as today', function () {
    newCommunityCall(['visibility' => 'public', 'join_policy' => 'open'])->assertCreated()->assertJsonPath('data.visibility', 'public')->assertJsonPath('data.join_policy', 'open');
    $new = Community::query()->where('name', 'Night Readers')->sole();
    expect(privateValues($new))->toBe(['public', 'open'])->and($new->plan_key)->toBe('acorn');

    newCommunityCall(['name' => 'My notes', 'visibility' => 'personal'])->assertCreated()->assertJsonPath('data.visibility', 'personal');
});

test('the largest number of shared communities of an account still answers, after the question about the plan', function () {
    config()->set('communities.max_owned', 1);

    newCommunityCall(['visibility' => 'private'])->assertForbidden();
    newCommunityCall(['visibility' => 'public', 'join_policy' => 'open'])->assertBadRequest()->assertJsonStructure(['errors' => ['visibility']]);
});

/**
 * The instances where a new community can be private
 */
dataset('a new community can be private', [
    'no plans' => [static function (): void {
        config()->set('plans', null);
    }],
    'the plans are off' => [static function (): void {
        config()->set('features.off', ['plans']);
    }],
    'the first plan has it' => [static function (): void {
        config()->set('plans.plans.0.private', true);
    }],
]);

test('without plans, and with a first plan that has it, a new community is as today, and the request can say who can join', function (Closure $instance) {
    $instance();
    foreach ([
        'Reads one' => [['visibility' => 'private'], ['private', 'invitation']],
        'Reads two' => [['visibility' => 'public'], ['public', 'invitation']],
        'Reads three' => [['visibility' => 'private', 'join_policy' => 'open'], ['private', 'open']],
        'Reads four' => [['visibility' => 'public', 'join_policy' => 'invitation'], ['public', 'invitation']],
    ] as $name => [$body, $values]) {
        newCommunityCall(['name' => $name, ...$body])->assertCreated()->assertJsonPath('data.visibility', $values[0])->assertJsonPath('data.join_policy', $values[1]);
        expect(privateValues(Community::query()->where('name', $name)->sole()))->toBe($values, $name);
    }
})->with('a new community can be private');

test('nobody joins a personal community, and a wrong value is refused, with and without plans', function (?Closure $instance) {
    $instance === null || $instance();
    foreach (['open', 'invitation'] as $value) {
        newCommunityCall(['visibility' => 'personal', 'join_policy' => $value])->assertBadRequest()->assertJsonPath('errors.join_policy', ['Nobody joins a personal community']);
    }
    foreach (['closed', '', null] as $value) {
        newCommunityCall(['visibility' => 'public', 'join_policy' => $value])->assertBadRequest()->assertJsonStructure(['errors' => ['join_policy']]);
    }
    expect(Community::query()->where('name', 'Night Readers')->exists())->toBeFalse();
})->with(['a small first plan' => [null], 'no plans' => [static function (): void {
    config()->set('plans', null);
}]]);

/**
 * The properties of a page for this person
 *
 * @return array<string, mixed>
 */
function privatePage(User $person, string $address): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($person->fresh(), 'web')->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertOk()->json('props');
}

test('the page with the form of a new community says what a new one is, only when nobody can choose it', function () {
    // The same for each account: also for one that owns nothing, and for a community that has everything
    privatePlan('forest');
    foreach (['owner', 'member', 'outsider'] as $role) {
        expect(privatePage($this->c[$role], route('dashboard'))['new_community'])->toBe(['visibility' => 'public', 'join_policy' => 'open'], $role);
    }
});

test('the page with the form of a new community says nothing where a new one can be private', function (Closure $instance) {
    $instance();
    expect(privatePage($this->c['owner'], route('dashboard')))->not->toHaveKey('new_community');
})->with('a new community can be private');

test('the settings say before a press what the plan does not give, to the person who could do it', function () {
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $settings = route('communities.settings', ['communitySlug' => $this->community->slug]);
    $closed = fn (string $role): array => privatePage($this->c[$role], $settings);
    $private = ['message' => 'A private community is in the plan '.PRIVATE_OAK.'.', 'plan_url' => $this->url];
    $invitation = ['message' => 'A community by invitation only is in the plan '.PRIVATE_OAK.'.', 'plan_url' => $this->url];

    expect($closed('owner')['closed_gates'])->toBe(['private' => $private, 'invitation' => $invitation])
        // Only the owner changes the details of the community
        ->and($closed('admin')['closed_gates'])->toBe(['invitation' => $invitation])
        ->and($closed('moderator')['closed_gates'])->toBeNull();

    // A community that kept it: the question before it opens needs to know that there is no way back
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Private, 'join_policy' => KnowiiCommunityJoinPolicy::Invitation]);
    expect($closed('owner')['closed_gates'])->toBe(['private' => $private, 'invitation' => $invitation]);

    privatePlan('oak');
    expect($closed('owner')['closed_gates'])->toBeNull()->and($closed('admin')['closed_gates'])->toBeNull();
});

test('the settings of a personal community say nothing about a plan', function () {
    $personal = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    expect(privatePage($personal, route('communities.settings', ['communitySlug' => $personal->ownedCommunities()->sole()->slug])))->not->toHaveKey('closed_gates');
});
