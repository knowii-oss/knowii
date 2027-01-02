<?php

use App\ApiRoutes;
use App\Contracts\Reports\ReportsContent;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Cohort;
use App\Models\CommunityResource;
use App\Models\ModerationCase;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/*
 * No plan decides who reads (#1910, ADR 0090, design 5.3): each person reads the same before and after the community loses everything
 * that its plan gave. Forest has every feature. Acorn has none, and nothing of before is kept. And who does not read the plan of the
 * community gets the same answers as on an instance without plans.
 */

beforeEach(function () {
    $this->withoutVite();
    roomsSetUp($this);
    $this->community = $this->c['community'];
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Public]);
    $space = fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility): Space => Space::factory()->inGroup($this->group)->create(['type' => $type, 'visibility' => $visibility]);
    $this->spaces = ['public' => $space(KnowiiSpaceType::Pages, KnowiiSpaceVisibility::Public), 'course' => $space(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Members), 'discussion' => $space(KnowiiSpaceType::Discussion, KnowiiSpaceVisibility::Members)];
    $this->pages = array_map(static fn (string $in): Page => Page::factory()->inSpace(test()->spaces[$in])->create(), ['public' => 'public', 'course' => 'course']);
    $this->post = Post::factory()->create(['space_id' => $this->spaces['discussion']->id, 'community_id' => $this->community->id, 'author_id' => $this->c['member']->id]);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->program)->create())->toPage($this->pages['course'])->create();
    $this->draft = Program::factory()->create(['community_id' => $this->community->id]);
    $this->cohort = Cohort::factory()->of($this->program)->byTheDoor()->open()->create();
    $this->spaces['resources'] = $space(KnowiiSpaceType::Resources, KnowiiSpaceVisibility::Members);
    $this->spaces['chat'] = $space(KnowiiSpaceType::Chat, KnowiiSpaceVisibility::Members);
    $this->resource = CommunityResource::factory()->create(['space_id' => $this->spaces['resources']->id, 'community_id' => $this->community->id]);
    app(ReportsContent::class)->report($this->c['other'], $this->community, ['item_kind' => 'post', 'item_cuid' => $this->post->cuid, 'reason' => 'spam']);
    $this->case = ModerationCase::query()->sole();
    plansConfigured();
});

/**
 * The addresses of the community and of what is in it, for a person and for a program
 *
 * @return list<string>
 */
function hidesAddresses(): array
{
    $t = test();
    $slug = ['communitySlug' => $t->community->slug];
    $in = static fn (Space $space): array => [...$slug, 'spaceSlug' => $space->slug];
    $api = '/'.ApiRoutes::BASE_PATH.'/communities/'.$t->community->cuid;
    $events = $api.'/spaces/'.$t->space->cuid.'/events';

    return [
        route('dashboard'), route('events.index'), route('my-programs.index'),
        route('communities.show', $slug), route('communities.about', $slug), route('communities.settings', $slug), route('members.index', $slug), route('members.show', [...$slug, 'username' => $t->c['member']->username]),
        route('programs.index', $slug), route('programs.create', $slug),
        route('programs.show', [...$slug, 'programSlug' => $t->program->slug]), route('programs.edit', [...$slug, 'programSlug' => $t->program->slug]), route('programs.show', [...$slug, 'programSlug' => $t->draft->slug]), route('programs.continue', [...$slug, 'programSlug' => $t->program->slug]),
        route('programs.cohort', [...$slug, 'programSlug' => $t->program->slug, 'cohortSlug' => $t->cohort->slug]),
        route('programs.cohort.host', [...$slug, 'programSlug' => $t->program->slug, 'cohortSlug' => $t->cohort->slug]),
        route('programs.cohort.create', [...$slug, 'programSlug' => $t->program->slug]), route('programs.cohort.edit', [...$slug, 'programSlug' => $t->program->slug, 'cohortSlug' => $t->cohort->slug]),
        route('messages.index', $slug), route('lesson-comments.index', $slug), route('moderation-cases.index', $slug), route('moderation-cases.show', [...$slug, 'moderationCase' => $t->case->cuid]),
        route('resources.show', [...$in($t->spaces['resources']), 'resourceSlug' => $t->resource->slug]),
        ...array_map(static fn (Space $space): string => route('spaces.show', $in($space)), [...array_values($t->spaces), $t->space]),
        route('pages.show', [...$in($t->spaces['public']), 'pageSlug' => $t->pages['public']->slug]), route('pages.show', [...$in($t->spaces['course']), 'pageSlug' => $t->pages['course']->slug]),
        route('posts.show', [...$in($t->spaces['discussion']), 'postSlug' => $t->post->slug]), route('events.show', [...$in($t->space), 'eventSlug' => $t->event->slug]), route('events.edit', [...$in($t->space), 'eventSlug' => $t->event->slug]),

        $api, "{$api}/members", "{$api}/programs", "{$api}/programs/{$t->program->cuid}", "{$api}/programs/{$t->draft->cuid}", "{$api}/programs/{$t->program->cuid}/check", "{$api}/program-targets",
        "{$api}/events", $events, "{$events}/{$t->event->cuid}", "{$events}/{$t->event->cuid}/room", "{$events}/{$t->event->cuid}/answers", "{$api}/space-groups", "{$api}/newest-posts",
        ...array_map(static fn (Space $space): string => "{$api}/spaces/{$space->cuid}", [...array_values($t->spaces), $t->space]),
        "{$api}/spaces/{$t->spaces['course']->cuid}/pages", "{$api}/spaces/{$t->spaces['course']->cuid}/pages/{$t->pages['course']->cuid}", "{$api}/spaces/{$t->spaces['discussion']->cuid}/posts",
        "{$api}/invitations", "{$api}/access-groups", "{$api}/moderation/cases", '/'.ApiRoutes::BASE_PATH.'/communities', '/'.ApiRoutes::BASE_PATH.'/features',
    ];
}

/**
 * What this person gets at each address, without what is new at each answer. Three keys say what the plan does not give, and they are the
 * only difference: `closed_gates` for the owner, the admins and the host of an event in a live room, `cannot_open` for the readers of its
 * room, and `new_community` for the form of a new community, for everybody (RoomPlanTest, PlanWordsPrivacyTest and PrivatePlanTest read them)
 *
 * @return array<string, array{int, string|null, mixed}>
 */
function hidesAnswers(?string $role, ?Closure $only = null): array
{
    $answers = [];
    foreach (array_filter(hidesAddresses(), $only) as $address) {
        app('auth')->forgetGuards();
        cache()->store()->flush();
        $test = $role === null ? test() : test()->actingAs(User::query()->findOrFail(test()->c[$role]->id), 'web');
        $answer = str_contains($address, '/api/') ? $test->getJson($address)
            : $test->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
        $body = json_decode((string) $answer->getContent(), true);
        unset($body['props']['ziggy']);
        if (in_array($role, ['owner', 'admin'], true) || ($role === 'host' && str_ends_with($address, '/edit'))) {
            unset($body['props']['closed_gates']);
        }
        if ($address === route('dashboard')) {
            unset($body['props']['new_community']);
        }
        if (str_ends_with($address, '/room')) {
            unset($body['data']['cannot_open']);
        }
        // "About" says on each instance with plans whether a person who leaves finds a place. No is the answer of an instance without plans
        if (Arr::get($body, 'props.is_full') === false) {
            Arr::forget($body, 'props.is_full');
        }
        $answers[$address] = [$answer->status(), $answer->headers->get('Location'), $body];
    }

    return $answers;
}

test('each person reads the same after the plan has nothing any more', function (?string $role) {
    DB::table('communities')->update(['plan_key' => 'forest']);
    // The first visit of a page writes that the person was there
    hidesAnswers($role, static fn (string $address): bool => ! str_contains($address, '/api/'));
    $before = hidesAnswers($role);
    DB::table('communities')->update(['plan_key' => 'acorn', 'kept_plan_key' => null]);
    $after = hidesAnswers($role);
    config()->set('plans', null);
    $without = in_array($role, ['owner', 'admin'], true) ? $before : hidesAnswers($role);

    foreach ($before as $address => $answer) {
        expect($after[$address])->toBe($answer, $address)->and($without[$address])->toBe($answer, $address);
    }
    expect(count(array_filter($before, static fn (array $answer): bool => $answer[0] === 200)))->toBeGreaterThanOrEqual(match ($role) {
        null => 8,
        'outsider' => 10,
        default => 40,
    });
})->with(['owner', 'admin', 'moderator', 'member', 'host', 'outsider', 'a visitor' => null]);

test('a full community hides nothing from a visitor and from a person who could join it: one key is new, at its door', function (?string $role) {
    $this->community->update(['join_policy' => KnowiiCommunityJoinPolicy::Open]);
    config()->set('plans.plans.0.limits.members', 1);
    DB::table('communities')->update(['plan_key' => 'forest']);
    hidesAnswers($role, static fn (string $address): bool => ! str_contains($address, '/api/'));
    $before = hidesAnswers($role);
    DB::table('communities')->update(['plan_key' => 'acorn', 'kept_plan_key' => null]);
    $new = 0;
    foreach (hidesAnswers($role) as $address => [$status, $location, $body]) {
        foreach (['props.community', 'data'] as $door) {
            if (Arr::has($body, "{$door}.is_full")) {
                expect(Arr::get($body, "{$door}.is_full"))->toBeTrue()->and(Arr::get($body, "{$door}.join_policy"))->toBe('open', $address);
                Arr::forget($body, "{$door}.is_full");
                $new++;
            }
        }
        expect([$status, $location, $body])->toBe($before[$address], $address);
    }
    expect($new)->toBeGreaterThanOrEqual($role === null ? 3 : 6);
})->with(['outsider', 'a visitor' => null]);
