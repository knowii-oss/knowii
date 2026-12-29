<?php

use App\ApiRoutes;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Event;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * An instance with plans (#1910, ADR 0090): a member, a moderator and a visitor never read a word about one. The names, the keys and
 * the reasons of the plans are the markers
 */

beforeEach(function () {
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
    expect($read)->toBeGreaterThanOrEqual($role === null ? 2 : 8);
})->with(['member', 'moderator', 'a visitor' => null]);

test('the owner and the admins do read them, on the page and in the settings: the scan sees what it looks for', function (string $role) {
    $slug = ['communitySlug' => $this->community->slug];
    foreach ([route('communities.settings', $slug), route('communities.plan', $slug), '/'.ApiRoutes::BASE_PATH."/communities/{$this->community->cuid}/plan"] as $address) {
        expect(planWordsAnswer($role, $address))->toStartWith('200')->toMatch(PLAN_WORDS, $address);
    }
    expect(planWordsAnswer($role, route('communities.plan', $slug)))->toContain('Birch')->toContain('Zebra two')->toContain('Zebra three');
})->with(['owner', 'admin']);
