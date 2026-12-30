<?php

use App\ApiRoutes;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * An instance with plans (#1910, ADR 0090): a member, a moderator and a visitor never read a word about one. The names, the keys and
 * the reasons of the plans are the markers
 */

beforeEach(function () {
    // The same people each time: "Forest" is a name that a made person can get, and the scan reads it as the name of a plan
    fake()->seed(1910);
    $this->withoutVite();
    roomsConfigured();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public]);
    $this->event = Event::factory()->inSpace($this->space)->create();
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);

    // On a small plan by hand, with a larger one of before that it keeps
    plansConfigured();
    DB::table('communities')->update(['plan_key' => 'acorn']);
    $large = app(GivesCommunityPlans::class)->giveFromTheServer($this->community, ['plan' => 'oak', 'reason' => 'Zebra one']);
    app(GivesCommunityPlans::class)->giveFromTheServer($this->community, ['plan' => 'birch', 'reason' => 'Zebra two']);
    app(EndsCommunityPlans::class)->endFromTheServer($large, ['reason' => 'Zebra three']);
    expect(DB::table('communities')->where('id', $this->community->id)->first(['plan_key', 'kept_plan_key']))->toEqual((object) ['plan_key' => 'birch', 'kept_plan_key' => 'oak']);
});

/**
 * What the server answers to this person, or to a visitor, without the list of the routes of the application
 */
function planWordsAnswer(?string $role, string $address): string
{
    app('auth')->forgetGuards();
    $test = $role === null ? test() : test()->actingAs(User::query()->findOrFail(test()->c[$role]->id), 'web');
    /** @var TestResponse $response */
    $response = str_contains($address, '/api/') ? $test->getJson($address)
        : $test->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
    expect($response->status())->toBeIn([200, 302, 401, 403, 404], $address);
    $body = json_decode((string) $response->getContent(), true) ?? ['text' => $response->getContent()];
    // Its own address is what the person asked for
    unset($body['props']['ziggy'], $body['url']);

    return $response->status().' '.json_encode($body);
}

const PLAN_WORDS = '/(?<![a-z])plans?(?![a-z])|[a-z]Plans?(?![a-z])|plan_|\b(acorn|birch|oak|forest)\b|zebra/i';

test('the words that the scan looks for are the ones of the stored plans', function () {
    foreach (DB::table('community_plan_grants')->get(['plan_key', 'reason', 'end_reason']) as $row) {
        foreach (array_filter((array) $row) as $value) {
            expect(preg_match(PLAN_WORDS, json_encode(['value' => $value])))->toBe(1, $value);
        }
    }
    foreach (['canViewPlan', 'plan_key', 'plans:read', 'Your plan'] as $word) {
        expect(preg_match(PLAN_WORDS, $word))->toBe(1, $word);
    }
});

test('a member, a moderator and a visitor never read a word about a plan', function (?string $role) {
    $api = '/'.ApiRoutes::BASE_PATH;
    $slug = ['communitySlug' => $this->community->slug];
    $addresses = [
        route('communities.show', $slug), route('communities.settings', $slug), route('communities.storage', $slug), route('communities.plan', $slug), route('dashboard'), route('api-tokens.index'),
        "{$api}/communities", "{$api}/communities/{$this->community->cuid}", "{$api}/communities/{$this->community->cuid}/storage", "{$api}/communities/{$this->community->cuid}/members",
        "{$api}/communities/{$this->community->cuid}/spaces/{$this->space->cuid}", "{$api}/communities/{$this->community->cuid}/spaces/{$this->space->cuid}/events/{$this->event->cuid}",
        "{$api}/communities/{$this->community->cuid}/programs", "{$api}/features",
        "{$api}/communities/{$this->community->cuid}/plan", "{$api}/instance/communities/{$this->community->cuid}/plan-grants",
    ];
    $read = 0;
    foreach ($addresses as $address) {
        $answer = planWordsAnswer($role, $address);
        $read += (int) str_starts_with($answer, '200');
        expect(preg_match(PLAN_WORDS, $answer, $found))->toBe(0, "{$address} for ".($role ?? 'a visitor').': '.($found[0] ?? ''));
    }
    expect($read)->toBeGreaterThanOrEqual(match ($role) {
        null => 2,
        'outsider' => 6,
        default => 8,
    });
})->with(['member', 'moderator', 'outsider', 'a visitor' => null]);

test('a person who makes a community, and one at the door of an open one, read no word about a plan', function (?string $file) {
    if ($file === 'no plan has it') {
        config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'private' => false], config()->array('plans.plans')));
    }
    $this->community->forceFill(['join_policy' => 'open'])->save();

    foreach (['outsider', 'member', 'owner'] as $role) {
        $page = planWordsAnswer($role, route('dashboard'));
        expect($page)->toStartWith('200')->toContain('new_community')->not->toMatch(PLAN_WORDS);
        foreach ([['visibility' => 'private'], ['visibility' => 'public', 'join_policy' => 'invitation'], ['visibility' => 'public']] as $body) {
            app('auth')->forgetGuards();
            $answer = $this->actingAs(User::query()->findOrFail($this->c[$role]->id), 'web')
                ->postJson('/'.ApiRoutes::BASE_PATH.'/communities', ['name' => 'Night Readers', 'description' => '', ...$body])->assertForbidden();
            expect($answer->json('metadata'))->toBe(['reason' => 'not_available'])->and((string) $answer->getContent())->not->toMatch(PLAN_WORDS);
        }
    }
    expect(planWordsAnswer('outsider', route('members.index', ['communitySlug' => $this->community->slug])))->toStartWith('403')->toContain('Communities\/NoAccess')->toContain('"kind":"open"')->not->toMatch(PLAN_WORDS);
})->with(['a plan has it' => [null], 'no plan has it']);

test('a token of the owner that does not read the plan gets no word about one when the community cannot become private', function () {
    DB::table('communities')->update(['plan_key' => 'acorn', 'kept_plan_key' => null, 'plan_lost_on' => null]);
    $this->community->forceFill(['join_policy' => 'open'])->save();
    $address = '/'.ApiRoutes::BASE_PATH."/communities/{$this->community->cuid}";

    foreach ([[$address, ['visibility' => 'private']], ["{$address}/join-policy", ['join_policy' => 'invitation']]] as [$path, $body]) {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['owner']->id), ['communities:write']);
        $answer = $this->patchJson($path, $body)->assertForbidden();
        expect($answer->json('metadata'))->toBe(['reason' => 'not_available'])->and((string) $answer->getContent())->toContain('at the moment')->not->toMatch(PLAN_WORDS, $path);
        // The scan sees what it looks for
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['owner']->id), ['communities:write', 'communities:read']);
        expect((string) $this->patchJson($path, $body)->assertForbidden()->getContent())->toMatch(PLAN_WORDS, $path);
    }
});

test('a moderator who meets a closed gate reads no word about a plan, before a press and after it', function (?string $file) {
    // Nothing of before is kept, and a moderator writes the programs
    DB::table('communities')->update(['plan_key' => 'acorn', 'kept_plan_key' => null, 'plan_lost_on' => null]);
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true, 'manage_members' => true]]);
    if ($file === 'no plan has it') {
        config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));
    }
    $course = Space::factory()->inGroup($this->space->spaceGroup)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    Page::factory()->inSpace($course)->create();
    // Two spaces, and a place for one. No place for one more member, admin or moderator
    config()->set(['plans.plans.0.limits.spaces' => 1, 'plans.plans.0.limits.members' => 1, 'plans.plans.0.limits.team' => 1]);
    $draft = Program::factory()->create(['community_id' => $this->community->id]);
    $slug = ['communitySlug' => $this->community->slug];

    $pages = [route('programs.index', $slug), route('programs.create', $slug), route('programs.edit', [...$slug, 'programSlug' => $draft->slug]), route('spaces.show', [...$slug, 'spaceSlug' => $course->slug]), route('communities.settings', $slug), route('invitation-imports.index', $slug)];
    foreach ($pages as $address) {
        expect(planWordsAnswer('moderator', $address))->toStartWith('200')->toContain('closed_gates')->toContain('at the moment')->not->toMatch(PLAN_WORDS, $address)
            // The scan sees what it looks for
            ->and(planWordsAnswer('admin', $address))->toMatch(PLAN_WORDS, $address);
    }

    $programs = '/'.ApiRoutes::BASE_PATH."/communities/{$this->community->cuid}/programs";
    $space = ['name' => 'One more', 'type' => 'discussion', 'visibility' => 'members', 'posting_policy' => 'members', 'space_group_cuid' => $this->space->spaceGroup->cuid];
    foreach ([
        ['POST', $programs, ['title' => 'A new one'], 'not_available'],
        ['POST', "{$programs}/from-course/{$course->cuid}", [], 'not_available'],
        ['POST', "{$programs}/{$draft->cuid}/publish", [], 'not_available'],
        ['PUT', "{$programs}/{$draft->cuid}/path", ['stages' => [['steps' => [['target' => ['type' => 'link', 'url' => 'https://example.com/1'], 'title' => 'One']]]]], 'not_available'],
        ['POST', '/'.ApiRoutes::BASE_PATH."/communities/{$this->community->cuid}/spaces", $space, 'limit_reached'],
    ] as [$method, $address, $body, $reason]) {
        app('auth')->forgetGuards();
        $answer = $this->actingAs(User::query()->findOrFail($this->c['moderator']->id), 'web')->json($method, $address, $body)->assertForbidden();
        // Also what a program reads: the reason has no name of a plan
        expect($answer->json('metadata'))->toBe(['reason' => $reason])->and((string) $answer->getContent())->not->toMatch(PLAN_WORDS, $address);
    }
})->with(['a plan has it' => [null], 'no plan has it']);

test('a host and a member who meet a live room that cannot open read no word about a plan', function (?string $file) {
    DB::table('communities')->update(['plan_key' => 'acorn', 'kept_plan_key' => null, 'plan_lost_on' => null]);
    if ($file === 'no plan has it') {
        config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));
    }
    $this->c['host'] = User::factory()->withUserProfile()->create();
    $this->community->users()->attach($this->c['host'], ['role' => KnowiiCommunityMemberRole::Member]);
    $new = fn (KnowiiEventState $state): Event => Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['state' => $state, 'starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(90)]);
    [$event, $draft] = [$new(KnowiiEventState::Published), $new(KnowiiEventState::Draft)];
    $slug = ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->space->slug];
    $events = '/'.ApiRoutes::BASE_PATH."/communities/{$this->community->cuid}/spaces/{$this->space->cuid}/events";

    foreach (['host', 'member', 'moderator'] as $role) {
        expect(planWordsAnswer($role, "{$events}/{$event->cuid}/room"))->toStartWith('200')->toContain('cannot_open')->toContain('at the moment')->not->toMatch(PLAN_WORDS);
    }
    // The form of a new event says nothing, and the one of an event in a room says what to do
    expect(planWordsAnswer('host', route('events.create', $slug)))->toStartWith('200')->not->toContain('closed_gates')->not->toMatch(PLAN_WORDS);
    foreach ([$event, $draft] as $one) {
        expect(planWordsAnswer('host', route('events.edit', [...$slug, 'eventSlug' => $one->slug])))->toStartWith('200')->toContain('closed_gates')->toContain('at the moment')->not->toMatch(PLAN_WORDS);
    }
    foreach ([
        ['POST', $events, ['title' => 'One more', 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDay()->addHour()->toIso8601String(), 'time_zone' => 'UTC', 'has_room' => true]],
        ['PUT', "{$events}/{$draft->cuid}/state", ['state' => 'published']],
        ['POST', "{$events}/{$event->cuid}/room/sessions", []],
    ] as [$method, $address, $body]) {
        app('auth')->forgetGuards();
        $answer = $this->actingAs(User::query()->findOrFail($this->c['host']->id), 'web')->json($method, $address, $body)->assertForbidden();
        expect($answer->json('metadata'))->toBe(['reason' => 'not_available'])->and((string) $answer->getContent())->not->toMatch(PLAN_WORDS, $address);
    }
    // The scan sees what it looks for
    expect(planWordsAnswer('owner', "{$events}/{$event->cuid}/room"))->toMatch(PLAN_WORDS)
        ->and(planWordsAnswer('owner', route('events.create', $slug)))->toMatch(PLAN_WORDS);
})->with(['a plan has it' => [null], 'no plan has it']);

test('the owner and the admins do read them, on the page and in the settings: the scan sees what it looks for', function (string $role) {
    $slug = ['communitySlug' => $this->community->slug];
    foreach ([route('communities.settings', $slug), route('communities.plan', $slug), '/'.ApiRoutes::BASE_PATH."/communities/{$this->community->cuid}/plan"] as $address) {
        expect(planWordsAnswer($role, $address))->toStartWith('200')->toMatch(PLAN_WORDS, $address);
    }
    expect(planWordsAnswer($role, route('communities.plan', $slug)))->toContain('Birch')->toContain('Zebra two')->toContain('Zebra three');
})->with(['owner', 'admin']);
