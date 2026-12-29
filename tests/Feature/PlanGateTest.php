<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\PlanGate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * What the plan of a community does not give (#1910, ADR 0090): one class refuses, inside the transaction of the action. The owner and
 * the admins read the name of the plan, and everybody else reads what to do. The plans are the ones of plansConfigured(): Acorn has no
 * feature, and Birch is the smallest one with programs.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->program = Program::factory()->create(['community_id' => $this->community->id, 'title' => 'Notes that work', 'outcome' => 'Ten notes']);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->step = ProgramStep::factory()->inStage($this->stage)->create();
    plansConfigured();
    planOf('acorn');
});

/**
 * The community is on this plan now, for every request that comes
 */
function planOf(?string $plan, ?string $kept = null): void
{
    DB::table('communities')->where('id', test()->community->id)->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);
}

/**
 * A call of the programs by this person: with a session, or with a token that has these abilities
 *
 * @param  array<string, mixed>  $body
 * @param  list<string>|null  $abilities
 */
function gateCall(string $role, string $method, string $path, array $body = [], ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail(test()->c[$role]->id);
    $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);

    return test()->json($method, '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]).$path, $body);
}

/**
 * The path of the program with this many new steps after its own one
 *
 * @return list<array<string, mixed>>
 */
function gatePath(int $new): array
{
    $step = static fn (int $number): array => ['target' => ['type' => 'link', 'url' => 'https://example.com/'.$number], 'title' => 'Step '.$number];

    return [['cuid' => test()->stage->cuid, 'steps' => [['cuid' => test()->step->cuid], ...array_map($step, $new === 0 ? [] : range(1, $new))]]];
}

const GATE_BIRCH = "\u{2068}Birch\u{2069}";

test('each reader gets the refusal in their words, and only the owner and the admins read a plan', function (string $role, ?array $abilities, bool $readsThePlan) {
    $url = route('communities.plan', ['communitySlug' => $this->community->slug]);
    $metadata = $readsThePlan
        ? ['reason' => 'plan_required', 'feature' => 'programs', 'plan' => 'birch', 'plan_url' => $url]
        : ['reason' => 'not_available'];

    gateCall($role, 'POST', '', ['title' => 'A new one'], $abilities)->assertForbidden()
        ->assertJsonPath('category', 'business')->assertJsonPath('type', 'authorizationIssue')
        ->assertJsonPath('message', $readsThePlan ? 'Programs are in the plan '.GATE_BIRCH.'.' : 'This community cannot have new programs at the moment. Ask the owner or an admin.')
        ->assertJsonPath('metadata', $metadata);
    gateCall($role, 'PUT', '/'.$this->program->cuid.'/path', ['stages' => gatePath(1)], $abilities)->assertForbidden()
        ->assertJsonPath('category', 'business')
        ->assertJsonPath('message', $readsThePlan ? 'New steps are in the plan '.GATE_BIRCH.'. Take out what you added to save the rest.'
            : 'This community cannot have new steps at the moment. Take out what you added to save the rest, or ask the owner or an admin.')
        ->assertJsonPath('metadata', $metadata);
    gateCall($role, 'POST', '/'.$this->program->cuid.'/publish', [], $abilities)->assertForbidden()
        ->assertJsonPath('message', $readsThePlan ? 'Programs are in the plan '.GATE_BIRCH.'.' : 'This community cannot publish programs at the moment. Ask the owner or an admin.')
        ->assertJsonPath('metadata', $metadata);
})->with([
    'the owner' => ['owner', null, true],
    'an admin' => ['admin', null, true],
    'a moderator who writes the programs' => ['moderator', null, false],
    'the owner, with a token that reads the community' => ['owner', ['programs:write', 'communities:read'], true],
    'the owner, with a token that does not' => ['owner', ['programs:write'], false],
    'a moderator, with a token that reads the community' => ['moderator', ['programs:write', 'communities:read'], false],
]);

test('the right of the person comes first: who may not do it gets the answer of today', function () {
    $this->community->update(['moderator_permissions' => ['manage_spaces' => false]]);
    // Each member sees an archived program: the address answers, and the act itself refuses
    $archived = Program::factory()->published()->create(['community_id' => $this->community->id, 'state' => 'archived']);
    $calls = [['POST', '', ['title' => 'A new one']], ['POST', '/from-course/abcdefghijklmnopqrstuvwx', []]];
    foreach ([$this->program, $archived] as $program) {
        array_push($calls, ['POST', "/{$program->cuid}/publish", []], ['PUT', "/{$program->cuid}/path", ['stages' => gatePath(1)]], ['PATCH', "/{$program->cuid}", ['title' => 'Another title', 'stages' => gatePath(1)]]);
    }
    $answers = fn (): array => array_map(static fn (string $role): array => array_map(static fn (array $call): array => [($answer = gateCall($role, ...$call))->status(), $answer->getContent()], $calls), ['member', 'moderator', 'outsider']);

    $refused = $answers();
    config()->set('plans', null);
    expect($refused)->toBe($answers())
        ->and(array_unique(array_merge(...array_map(static fn (array $of): array => array_column($of, 0), $refused))))->each->toBeIn([403, 404]);
});

test('without a plan that has programs, the words say who can help, and no page can', function (string $role, string $words) {
    config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));

    gateCall($role, 'PUT', '/'.$this->program->cuid.'/path', ['stages' => gatePath(1)])->assertForbidden()
        ->assertJsonPath('message', $role === 'moderator' ? 'This community cannot have new steps at the moment. Take out what you added to save the rest, or ask the owner or an admin.'
            : 'No plan of this site has programs, so there are no new steps. Take out what you added to save the rest.');
    gateCall($role, 'POST', '', ['title' => 'A new one'])->assertForbidden()
        ->assertJsonPath('message', $words)
        ->assertJsonPath('metadata', $role === 'moderator' ? ['reason' => 'not_available'] : ['reason' => 'plan_required', 'feature' => 'programs', 'plan' => null]);
})->with([
    'the owner' => ['owner', 'No plan of this site has programs. Write to the team of this site.'],
    'an admin' => ['admin', 'No plan of this site has programs. The owner can write to the team of this site.'],
    'a moderator' => ['moderator', 'This community cannot have new programs at the moment. Ask the owner or an admin.'],
]);

test('the direction of a name of a plan does not change the sentence around it', function () {
    config()->set('plans.plans.1.name', 'البتولا');

    gateCall('owner', 'POST', '', ['title' => 'A new one'])->assertForbidden()->assertJsonPath('message', "Programs are in the plan \u{2068}البتولا\u{2069}.");
});

test('the stored plan counts, and not the one that the request read before', function () {
    $loaded = $this->community->fresh();
    $loaded->forceFill(['plan_key' => 'birch'])->syncOriginal();

    expect(fn () => app(CreatesPrograms::class)->create($this->c['owner'], $loaded, ['title' => 'A new one']))->toThrow(PlanRefusalException::class);
    planOf('birch');
    $loaded->forceFill(['plan_key' => 'acorn'])->syncOriginal();
    expect(app(CreatesPrograms::class)->create($this->c['owner'], $loaded, ['title' => 'A new one'])->exists)->toBeTrue();
});

test('what the plan of before had stays, and a community that nobody settled has everything', function (?string $plan, ?string $kept) {
    planOf($plan, $kept);

    gateCall('owner', 'POST', '', ['title' => 'A new one'])->assertCreated();
    gateCall('moderator', 'PUT', '/'.$this->program->cuid.'/path', ['stages' => gatePath(2)])->assertOk();
    gateCall('owner', 'POST', '/'.$this->program->cuid.'/publish')->assertOk();
})->with(['its plan has it' => ['birch', null], 'the plan of before had it' => ['acorn', 'birch'], 'an exemption' => ['all', null], 'nobody settled it yet' => [null, null]]);

test('the number of programs that a community can have answers first, with its own words', function () {
    Program::factory()->count(Constants::MAX_PROGRAMS_PER_COMMUNITY - 1)->create(['community_id' => $this->community->id]);

    gateCall('owner', 'POST', '', ['title' => 'A new one'])->assertUnprocessable()->assertJsonPath('metadata', null);
});

/**
 * What the action locks, in its order, and the first row that it writes
 *
 * @return list<string>
 */
function gateLocks(Closure $action): array
{
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps): void {
        $sql = strtolower($query->sql);
        if (preg_match('/ from "(communities|programs)" where .* for (update|no key update|key share)$/', $sql, $match) === 1) {
            $steps[] = $match[1].' '.$match[2];
        } elseif (preg_match('/^(insert into|update|delete from) "program/', $sql) === 1) {
            $steps[] = 'write';
        }
    });
    $action();

    return array_slice($steps, 0, (int) array_search('write', $steps, true) + 1);
}

test('the community is locked once, with its full strength, and before the program', function (string $act, array $withPlans, array $without) {
    $next = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $owner = $this->c['owner'];
    if ($act === 'publish again') {
        $this->program->update(['state' => 'archived', 'published_at' => now()]);
    }
    planOf('birch');
    $do = fn () => match ($act) {
        'create' => app(CreatesPrograms::class)->create($owner, $this->community, ['title' => 'A new one', 'stages' => [['steps' => array_slice(gatePath(1)[0]['steps'], 1)]]]),
        'publish', 'publish again' => app(PublishesPrograms::class)->publish($owner, $this->program->fresh()),
        'path' => app(SavesProgramPaths::class)->save($owner, $this->program->fresh(), ['stages' => gatePath(1)]),
        'words and path' => app(UpdatesPrograms::class)->update($owner, $this->program->fresh(), ['title' => 'Another title', 'stages' => gatePath(1)]),
        'words, path and what comes next' => app(UpdatesPrograms::class)->update($owner, $this->program->fresh(), ['next_programs' => [['program' => $next->cuid, 'for_whom' => 'You want more']], 'stages' => gatePath(1)]),
        'words and what comes next' => app(UpdatesPrograms::class)->update($owner, $this->program->fresh(), ['title' => 'Another title', 'next_programs' => [['program' => $next->cuid, 'for_whom' => 'You want more']]]),
        'words' => app(UpdatesPrograms::class)->update($owner, $this->program->fresh(), ['title' => 'Another title']),
    };

    $locks = null;
    DB::transaction(function () use (&$locks, $do): void {
        $locks = gateLocks($do);
        DB::rollBack();
        DB::beginTransaction();
    });
    expect($locks)->toBe([...$withPlans, 'write']);

    config()->set('plans', null);
    expect(gateLocks($do))->toBe([...$without, 'write']);
})->with([
    'a new program' => ['create', ['communities update'], ['communities update']],
    'a publication' => ['publish', ['communities no key update', 'programs update'], ['communities key share', 'programs update']],
    'a publication of an archived program' => ['publish again', ['communities update', 'programs update'], ['communities update', 'programs update']],
    'a path' => ['path', ['communities no key update', 'programs update'], ['communities key share', 'programs update']],
    'words with a path' => ['words and path', ['communities no key update', 'programs update'], ['communities key share', 'programs update']],
    'words, a path and what comes next' => ['words, path and what comes next', ['communities update', 'programs update'], ['communities update', 'programs update']],
    // A correction asks nothing, so it waits for no plan
    'words alone' => ['words', ['communities key share', 'programs update'], ['communities key share', 'programs update']],
    'words and what comes next' => ['words and what comes next', ['communities update', 'programs update'], ['communities update', 'programs update']],
]);

test('a publication that waits for the end of a plan reads the plan of after it', function () {
    withoutTestTransaction(function (): void {
        plansConfigured();
        $owner = User::factory()->withUserProfile()->create();
        $community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Private]);
        DB::table('communities')->update(['plan_key' => 'birch']);
        $program = Program::factory()->create(['community_id' => $community->id, 'outcome' => 'Ten notes']);
        ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->create();

        $refusal = changesAtTheSameMoment(
            // The operator took the feature out of the plan, and nothing is kept
            fn () => DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn']),
            function () use ($owner, $program): string {
                try {
                    app(PublishesPrograms::class)->publish($owner->fresh(), Program::query()->findOrFail($program->id));
                } catch (PlanRefusalException $e) {
                    return (string) $e->getMetadata()['reason'];
                }

                return 'published';
            },
            '/from "communities" .* for no key update$/',
        );

        expect($refusal)->toBe('plan_required')->and($program->fresh()->isDraft())->toBeTrue();
    });
});

test('a page gets what is closed before a press: only for a person who can do the act, and nothing without plans', function () {
    $props = fn (string $role): array => PlanGate::closed($this->community->fresh(), User::query()->findOrFail($this->c[$role]->id), KnowiiPlanGate::Programs, KnowiiPlanGate::Steps);
    $closed = fn (string $role): ?array => value($props($role)['closed_gates']);
    $url = route('communities.plan', ['communitySlug' => $this->community->slug]);

    // Read only when a page or a reload asks for it by its name
    expect($props('owner')['closed_gates'])->toBeInstanceOf(Closure::class);
    foreach (['owner', 'admin'] as $role) {
        expect($closed($role))->toBe([
            'programs' => ['message' => 'Programs are in the plan '.GATE_BIRCH.'. The programs that you have stay as they are.', 'plan_url' => $url],
            'steps' => ['message' => 'You can correct this program. New steps and a new publication are in the plan '.GATE_BIRCH.'.', 'plan_url' => $url],
        ], $role);
    }
    expect($closed('moderator'))->toBe([
        'programs' => ['message' => 'This community cannot have new programs at the moment. Ask the owner or an admin.'],
        'steps' => ['message' => 'You can correct this program. New steps and a new publication are not possible at the moment. Ask the owner or an admin.'],
    ])
        // No prop, also not an empty one: it would say that this instance has plans
        ->and($props('member'))->toBe([])->and($props('outsider'))->toBe([]);

    // Nothing to keep
    Program::query()->delete();
    expect($closed('owner')['programs']['message'])->toBe('Programs are in the plan '.GATE_BIRCH.'.');
    planOf('birch');
    expect($closed('owner'))->toBeNull();

    config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));
    expect($closed('owner'))->toBe([
        'programs' => ['message' => 'No plan of this site has programs. Write to the team of this site.'],
        'steps' => ['message' => 'You can correct this program. No plan of this site has programs, so new steps and a new publication are not possible. Write to the team of this site.'],
    ])
        ->and($closed('admin')['steps']['message'])->toEndWith('The owner can write to the team of this site.');

    foreach (['no file' => ['plans' => null], 'the switch' => ['features.off' => ['plans']]] as $case => $setting) {
        plansConfigured();
        planOf('acorn');
        config()->set($setting);
        expect(PlanGate::closed($this->community->fresh(), $this->c['owner'], KnowiiPlanGate::Programs))->toBe([], $case);
        config()->set('features.off', []);
    }
    plansConfigured();
    expect(PlanGate::closed($this->community->fresh(), null, KnowiiPlanGate::Programs))->toBe([]);
});

test('a refusal is a normal answer: the log has no error for it', function () {
    Exceptions::fake();
    gateCall('owner', 'POST', '', ['title' => 'A new one'])->assertForbidden();
    gateCall('moderator', 'POST', '/'.$this->program->cuid.'/publish')->assertForbidden();
    Exceptions::assertNothingReported();
});

test('a refusal leaves nothing behind', function () {
    $before = [Program::query()->count(), ProgramStage::query()->count(), ProgramStep::query()->count(), $this->program->fresh()->getAttributes()];

    gateCall('owner', 'POST', '', ['title' => 'A new one', 'stages' => [['steps' => [['target' => ['type' => 'link', 'url' => 'https://example.com/1'], 'title' => 'One']]]]])->assertForbidden();
    gateCall('owner', 'PATCH', '/'.$this->program->cuid, ['title' => 'Another title', 'stages' => gatePath(1)])->assertForbidden();
    gateCall('owner', 'POST', '/'.$this->program->cuid.'/publish')->assertForbidden();

    expect([Program::query()->count(), ProgramStage::query()->count(), ProgramStep::query()->count(), $this->program->fresh()->getAttributes()])->toBe($before)
        ->and(CommunityPlan::current($this->community->fresh())->has(KnowiiFeature::Programs))->toBeFalse();
});
