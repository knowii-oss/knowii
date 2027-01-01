<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\CommunityPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;

/*
 * What the owner and the admins read about the plan of their community (#1910, ADR 0090), on the page and through the API
 */

beforeEach(function () {
    // The page is in no build of the tests
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    Mail::fake();
    plansConfigured();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    // A moderator with every right opens the settings, and still reads nothing about a plan
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Open, 'moderator_permissions' => array_fill_keys(array_column(KnowiiModeratorPermission::cases(), 'value'), true)]);
    CommunityPlan::settle($this->community);
});

function planRead(string $role = 'owner', ?Community $community = null): TestResponse
{
    return test()->actingAs(test()->c[$role])->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PLAN, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]));
}

/**
 * A page as the application asks for it: its status, and what it shows
 *
 * @return array{int, array<string, mixed>}
 */
function planPageOf(string $role, string $address): array
{
    $answer = test()->actingAs(test()->c[$role])->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
    $page = $answer->json();
    // Its own address, and what each answer has for itself
    unset($page['url'], $page['props']['ziggy'], $page['props']['statistics']);

    return [$answer->status(), $page];
}

function planGive(string $plan, string $reason, ?string $until = null): void
{
    app(GivesCommunityPlans::class)->giveFromTheServer(test()->community, ['plan' => $plan, 'reason' => $reason, 'until' => $until]);
}

function planEnd(string $plan, string $reason): void
{
    app(EndsCommunityPlans::class)->endFromTheServer(test()->community->planGrants()->where('plan_key', $plan)->whereNull('ended_at')->firstOrFail(), ['reason' => $reason]);
}

// ---------------------------------------------------------------------------------------------------------------------
// Who reads it
// ---------------------------------------------------------------------------------------------------------------------

test('the page gives the owner and the admins what the API gives', function (string $role) {
    $this->actingAs($this->c[$role])->get(route('communities.plan', ['communitySlug' => $this->community->slug]))->assertOk()
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->component('Communities/Plan')
            ->where('plan', planRead($role)->assertOk()->json('data'))->where('community.cuid', $this->community->cuid)
            // Only the owner asks for another plan
            ->where('isOwner', $role === 'owner'));
})->with(['owner', 'admin']);

test('for everybody else the page and the address of the API do not exist', function (string $role) {
    $path = '/'.ApiRoutes::BASE_PATH.'/communities/'.$this->community->cuid;
    $unknown = $this->actingAs($this->c[$role])->getJson($path.'/plam')->assertNotFound();
    expect(planRead($role)->assertNotFound()->json())->toBe($unknown->json());

    $settings = '/community/'.$this->community->slug.'/settings';
    [$status, $page] = planPageOf($role, $settings.'/plan');
    expect($status)->toBe(404)->and($page)->toBe(planPageOf($role, $settings.'/plam')[1]);
})->with(['moderator', 'member', 'outsider']);

test('a visitor reads nothing', function () {
    $this->get(route('communities.plan', ['communitySlug' => $this->community->slug]))->assertRedirect(route('login'));
    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PLAN, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertUnauthorized();
});

test('a personal community has no page and no address', function () {
    $personal = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);

    planRead('owner', $personal)->assertNotFound();
    expect(planPageOf('owner', '/community/'.$personal->slug.'/settings/plan')[0])->toBe(404)
        ->and(planPageOf('owner', '/community/'.$personal->slug.'/settings')[1]['props']['permissions'])->not->toHaveKey('canViewPlan');
});

test('a token needs communities:read', function () {
    $address = ApiRoutes::path(ApiRoutes::COMMUNITY_PLAN, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    Sanctum::actingAs($this->c['owner'], ['posts:read']);
    $this->getJson($address)->assertForbidden();
    Sanctum::actingAs($this->c['owner'], ['communities:read']);
    $this->getJson($address)->assertOk();
});

test('the pages tell the owner and the admins that they can read it, and give nobody else the key', function (string $role, bool $reads) {
    foreach (['', ...in_array($role, ['owner', 'admin', 'moderator'], true) ? ['/settings'] : []] as $page) {
        $permissions = planPageOf($role, '/community/'.$this->community->slug.$page)[1]['props']['permissions'];
        expect($permissions['canViewPlan'] ?? 'no key')->toBe($reads ? true : 'no key');
    }
})->with(['owner' => ['owner', true], 'admin' => ['admin', true], 'moderator' => ['moderator', false], 'member' => ['member', false]]);

// ---------------------------------------------------------------------------------------------------------------------
// What it says
// ---------------------------------------------------------------------------------------------------------------------

test('a community that has nothing else reads its first plan, what it uses, and the plans of the instance', function () {
    roomsConfigured();
    $gigabyte = ByteSizes::GB;

    planRead()->assertOk()->assertExactJson(['category' => 'business', 'type' => 'success', 'message' => 'Plan of the community', 'data' => [
        'plan' => ['key' => 'acorn', 'name' => 'Acorn'], 'source' => 'first', 'reason' => null, 'ends_on' => null, 'kept_plan' => null, 'can_be_private' => false,
        // The ones that this instance has: no sales and no recordings
        'features' => [['feature' => 'programs', 'allowed' => false], ['feature' => 'cohorts', 'allowed' => false], ['feature' => 'rooms', 'allowed' => false]],
        'limits' => [
            ['limit' => 'members', 'used' => 4, 'most' => 40, 'of_the_plan' => 40, 'state' => 'room'],
            ['limit' => 'team', 'used' => 2, 'most' => 2, 'of_the_plan' => 2, 'state' => 'full'],
            ['limit' => 'spaces', 'used' => 0, 'most' => 6, 'of_the_plan' => 6, 'state' => 'room'],
            ['limit' => 'storage', 'used' => 0, 'most' => $gigabyte / 2, 'of_the_plan' => $gigabyte / 2, 'state' => 'room'],
        ],
        'plans' => [
            ['key' => 'acorn', 'name' => 'Acorn', 'private' => false, 'features' => [], 'limits' => ['members' => 40, 'team' => 2, 'spaces' => 6, 'storage' => $gigabyte / 2], 'prices' => null],
            ['key' => 'birch', 'name' => 'Birch', 'private' => false, 'features' => ['programs'], 'limits' => ['members' => 80, 'team' => 4, 'spaces' => 12, 'storage' => $gigabyte], 'prices' => ['currency' => 'EUR', 'month' => 700, 'year' => 7000]],
            ['key' => 'oak', 'name' => 'Oak', 'private' => true, 'features' => ['programs', 'rooms'], 'limits' => ['members' => null, 'team' => 6, 'spaces' => 25, 'storage' => 3 * $gigabyte], 'prices' => ['currency' => 'EUR', 'month' => 1300, 'year' => 13000]],
            ['key' => 'forest', 'name' => 'Forest', 'private' => true, 'features' => ['programs', 'cohorts', 'rooms'], 'limits' => ['members' => null, 'team' => null, 'spaces' => 90, 'storage' => 8 * $gigabyte], 'prices' => ['currency' => 'EUR', 'month' => 3100, 'year' => 31000]],
        ],
        'acts' => [],
    ]]);
});

test('a plan by hand says why and until when, and never who gave it', function () {
    $administrator = User::factory()->withUserProfile()->create(['name' => 'Ada Lind', 'email' => 'operator@example.com']);
    config()->set('communities.reserved_names_owners', ['operator@example.com']);
    app(GivesCommunityPlans::class)->give($administrator, $this->community, ['plan' => 'oak', 'reason' => 'Pilot of the course', 'until' => '2027-06-30']);

    foreach (['owner', 'admin'] as $role) {
        $answer = planRead($role)->assertOk()
            ->assertJsonPath('data.plan', ['key' => 'oak', 'name' => 'Oak'])->assertJsonPath('data.source', 'given')
            ->assertJsonPath('data.reason', 'Pilot of the course')->assertJsonPath('data.ends_on', '2027-06-30')
            ->assertJsonPath('data.kept_plan', null)->assertJsonPath('data.can_be_private', true)
            ->assertJsonPath('data.limits.0', ['limit' => 'members', 'used' => 4, 'most' => null, 'of_the_plan' => null, 'state' => null])
            ->assertJsonPath('data.acts', [['kind' => 'given', 'plan' => ['key' => 'oak', 'name' => 'Oak'], 'on' => '2027-03-10', 'ends_on' => '2027-06-30', 'reason' => 'Pilot of the course']]);
        expect((string) $answer->getContent())->not->toContain('Ada')->not->toContain('operator')->not->toContain($administrator->cuid)->not->toContain('given_by');
    }
});

test('the acts tell what happened, the newest one first, and a plan that was given again is one act', function () {
    planGive('birch', 'A start', '2027-03-31');
    planGive('oak', 'Pilot', '2027-03-12');
    $this->travel(1)->days();
    planGive('birch', 'It goes well', '2027-05-31');
    planGive('birch', 'It goes very well', '2027-05-31');
    $this->travel(3)->days();
    CommunityPlan::settle($this->community);
    $this->travel(1)->days();
    planGive('birch', 'For good');
    planEnd('birch', 'The course is over');
    $this->travel(1)->days();
    planGive('birch', 'Once more', '2027-06-30');
    planEnd('birch', 'A mistake');
    [$birch, $oak] = [['key' => 'birch', 'name' => 'Birch'], ['key' => 'oak', 'name' => 'Oak']];

    expect(planRead()->json('data.acts'))->toBe([
        // After its end, it is a new plan and not another last day. It ended on the day of the act
        ['kind' => 'ended', 'plan' => $birch, 'on' => '2027-03-16', 'ends_on' => '2027-06-30', 'reason' => 'A mistake'],
        ['kind' => 'given', 'plan' => $birch, 'on' => '2027-03-16', 'ends_on' => '2027-06-30', 'reason' => 'Once more'],
        ['kind' => 'ended', 'plan' => $birch, 'on' => '2027-03-15', 'ends_on' => null, 'reason' => 'The course is over'],
        ['kind' => 'changed', 'plan' => $birch, 'on' => '2027-03-15', 'ends_on' => null, 'reason' => 'For good'],
        // Nobody did it, so there is no reason. The day is the last one, not the day after
        ['kind' => 'last_day', 'plan' => $oak, 'on' => '2027-03-12', 'ends_on' => '2027-03-12', 'reason' => null],
        // The same last day: another reason only
        ['kind' => 'given', 'plan' => $birch, 'on' => '2027-03-11', 'ends_on' => '2027-05-31', 'reason' => 'It goes very well'],
        ['kind' => 'changed', 'plan' => $birch, 'on' => '2027-03-11', 'ends_on' => '2027-05-31', 'reason' => 'It goes well'],
        ['kind' => 'given', 'plan' => $oak, 'on' => '2027-03-10', 'ends_on' => '2027-03-12', 'reason' => 'Pilot'],
        ['kind' => 'given', 'plan' => $birch, 'on' => '2027-03-10', 'ends_on' => '2027-03-31', 'reason' => 'A start'],
    ]);
});

test('an exemption says why, in the file or by hand, and the one that lasts longer counts', function (?string $inFile, ?string $byHand, ?array $says) {
    config()->set('communities.storage_bytes', 20 * ByteSizes::GB);
    if ($inFile !== null) {
        config()->set('plans.exempt', [['community' => 'another', 'reason' => 'Another community', 'until' => null], ['community' => $this->community->cuid, 'reason' => 'In the file', 'until' => $inFile === 'none' ? null : $inFile]]);
    }
    if ($byHand !== null) {
        planGive('all', 'By hand', $byHand === 'none' ? null : $byHand);
    }
    CommunityPlan::settle($this->community->refresh());

    planRead()->assertOk()->assertJsonPath('data.plan', ['key' => 'all', 'name' => null])->assertJsonPath('data.source', 'exemption')
        ->assertJsonPath('data.reason', $says[0])->assertJsonPath('data.ends_on', $says[1])->assertJsonPath('data.can_be_private', true)
        // It has no number of a plan. The spaces and the storage have the one of the instance
        ->assertJsonPath('data.limits.1', ['limit' => 'team', 'used' => 2, 'most' => null, 'of_the_plan' => null, 'state' => null])
        ->assertJsonPath('data.limits.2', ['limit' => 'spaces', 'used' => 0, 'most' => Constants::MAX_SPACES_PER_COMMUNITY, 'of_the_plan' => Constants::MAX_SPACES_PER_COMMUNITY, 'state' => 'room'])
        ->assertJsonPath('data.limits.3.most', 20 * ByteSizes::GB)->assertJsonPath('data.limits.3.of_the_plan', 20 * ByteSizes::GB);
})->with([
    'in the file' => ['none', null, ['In the file', null]],
    'in the file, with a last day' => ['2027-04-30', null, ['In the file', '2027-04-30']],
    'by hand' => [null, '2027-05-31', ['By hand', '2027-05-31']],
    'both, by hand lasts longer' => ['2027-04-30', '2027-05-31', ['By hand', '2027-05-31']],
    'both, the file lasts longer' => ['none', '2027-05-31', ['In the file', null]],
    'both, by hand has no last day' => ['2027-04-30', 'none', ['By hand', null]],
]);

test('the reason is the one of the plan of now, and its last day counts until the run of the night', function () {
    $says = static fn (): array => array_values(array_intersect_key(planRead()->assertOk()->json('data'), ['source' => 1, 'reason' => 1, 'ends_on' => 1]));
    $inFile = fn (?string $until): array => [['community' => $this->community->cuid, 'reason' => 'In the file', 'until' => $until]];
    planGive('birch', 'A smaller plan');
    planGive('oak', 'Of before');
    planGive('oak', 'Pilot', '2027-03-12');
    expect($says())->toBe(['given', 'Pilot', '2027-03-12']);

    // An exemption that is in the file, and that the community has only after the next run
    config()->set('plans.exempt', $inFile(null));
    expect($says())->toBe(['given', 'Pilot', '2027-03-12']);
    config()->set('plans.exempt', []);
    $this->travelTo(CarbonImmutable::parse('2027-03-13T00:05:00Z'));
    expect($says())->toBe(['given', 'Pilot', '2027-03-12']);

    config()->set('plans.exempt', $inFile('2027-03-20'));
    CommunityPlan::settle($this->community->refresh());
    $this->travelTo(CarbonImmutable::parse('2027-03-21T00:05:00Z'));
    expect($says())->toBe(['exemption', 'In the file', '2027-03-20']);
});

test('a community that keeps a larger plan reads what its plan does not have, and both numbers', function () {
    roomsConfigured();
    planGive('oak', 'Pilot');
    $this->travel(2)->days();
    planEnd('oak', 'The pilot is over');

    planRead()->assertOk()->assertJsonPath('data.plan', ['key' => 'acorn', 'name' => 'Acorn'])->assertJsonPath('data.source', 'first')->assertJsonPath('data.reason', null)
        ->assertJsonPath('data.kept_plan', ['key' => 'oak', 'name' => 'Oak', 'since' => '2027-03-12', 'private' => true, 'features' => ['programs', 'rooms']])
        ->assertJsonPath('data.can_be_private', true)
        ->assertJsonPath('data.features', [['feature' => 'programs', 'allowed' => true], ['feature' => 'cohorts', 'allowed' => false], ['feature' => 'rooms', 'allowed' => true]])
        ->assertJsonPath('data.limits.1', ['limit' => 'team', 'used' => 2, 'most' => 6, 'of_the_plan' => 2, 'state' => 'room'])
        ->assertJsonPath('data.limits.0', ['limit' => 'members', 'used' => 4, 'most' => null, 'of_the_plan' => 40, 'state' => null]);

    // Between two plans, only what the smaller one does not have
    planGive('birch', 'A smaller one');
    planRead()->assertJsonPath('data.kept_plan', ['key' => 'oak', 'name' => 'Oak', 'since' => '2027-03-12', 'private' => true, 'features' => ['rooms']]);
});

test('a kept plan names no private community when the plan of now has it too', function () {
    roomsConfigured();
    config()->set('plans.plans.2.features', ['programs']);
    planGive('oak', 'Pilot');
    planGive('forest', 'More for a month');
    planEnd('forest', 'The month is over');

    planRead()->assertOk()->assertJsonPath('data.plan.key', 'oak')
        ->assertJsonPath('data.kept_plan', ['key' => 'forest', 'name' => 'Forest', 'since' => '2027-03-10', 'private' => false, 'features' => ['cohorts', 'rooms']]);
});

test('what the instance does not have is not there, and a kept plan with nothing else is not named', function () {
    planGive('birch', 'Pilot');
    planEnd('birch', 'The pilot is over');
    planRead()->assertJsonPath('data.kept_plan.features', ['programs'])->assertJsonPath('data.kept_plan.private', false)
        ->assertJsonPath('data.features', [['feature' => 'programs', 'allowed' => true], ['feature' => 'cohorts', 'allowed' => false]])->assertJsonPath('data.plans.3.features', ['programs', 'cohorts']);

    config()->set('features.off', ['programs']);
    planRead()->assertOk()->assertJsonPath('data.kept_plan', null)->assertJsonPath('data.features', [])->assertJsonPath('data.plans.3.features', []);

    // A private community alone is something to name
    planGive('oak', 'Another pilot');
    planEnd('oak', 'It is over too');
    planRead()->assertJsonPath('data.kept_plan', ['key' => 'oak', 'name' => 'Oak', 'since' => '2027-03-10', 'private' => true, 'features' => []]);
});

test('a limit says how near it is, and the storage says what its own page says', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $states = static fn (): array => array_column(planRead()->json('data.limits'), 'state', 'limit');
    Space::factory()->inGroup($group)->count(4)->create();
    expect($states())->toBe(['members' => 'room', 'team' => 'full', 'spaces' => 'room', 'storage' => 'room']);

    // From 80 % on: 4 of 5 is there, 5 of 7 is not, 5 of 6 is above
    config()->set('plans.plans.0.limits.spaces', 5);
    expect($states()['spaces'])->toBe('nearly_full');
    Space::factory()->inGroup($group)->create();
    config()->set('plans.plans.0.limits.spaces', 7);
    expect($states()['spaces'])->toBe('room');
    config()->set('plans.plans.0.limits.spaces', 6);
    $this->community->users()->updateExistingPivot($this->c['moderator']->id, ['role' => KnowiiCommunityMemberRole::Member]);
    // Almost no room for a large image, and still not at the number
    Upload::query()->create(['community_id' => $this->community->id, 'user_id' => $this->c['member']->id, 'disk' => 'public', 'path' => 'uploads/a.webp', 'mime_type' => 'image/webp', 'width' => 10, 'height' => 10, 'size_bytes' => 1, 'stored_bytes' => ByteSizes::GB / 2 - 1000, 'alt' => 'A photo', 'sizes' => []]);
    expect($states())->toBe(['members' => 'room', 'team' => 'room', 'spaces' => 'nearly_full', 'storage' => 'full'])
        ->and($this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_STORAGE, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->json('data.state'))->toBe('full');
});

test('a plan without a number of spaces or of storage has the one of the platform: nobody gets more', function () {
    config()->set(['plans.plans.3.limits.spaces' => null, 'plans.plans.3.limits.storage' => null, 'communities.storage_bytes' => 20 * ByteSizes::GB]);

    planRead()->assertOk()->assertJsonPath('data.plans.2.limits.spaces', 25)
        ->assertJsonPath('data.plans.3.limits', ['members' => null, 'team' => null, 'spaces' => Constants::MAX_SPACES_PER_COMMUNITY, 'storage' => 20 * ByteSizes::GB]);
});

test('a community that has no plan yet can use everything, and the page says that it has none', function () {
    Community::query()->whereKey($this->community->id)->update(['plan_key' => null]);

    planRead()->assertOk()->assertJsonPath('data.plan', null)->assertJsonPath('data.source', null)->assertJsonPath('data.can_be_private', true)
        ->assertJsonPath('data.limits.0', ['limit' => 'members', 'used' => 4, 'most' => null, 'of_the_plan' => null, 'state' => null]);
});
