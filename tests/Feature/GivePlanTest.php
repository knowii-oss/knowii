<?php

use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiPlanEndKind;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Mail\PlanNotice;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\MailDelivery;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\InstanceAdministrators;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/*
 * An administrator of the instance gives a plan by hand, or an exemption, and ends it (#1910, ADR 0090): by an action, and by a command
 * of the server. The plans are the ones of plansConfigured(): acorn, birch (programs), oak (programs, rooms, private), forest
 * (everything).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    plansConfigured();
    Mail::fake();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Garden Club', 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->administrator = User::factory()->withUserProfile()->create(['email' => 'Operator@example.com']);
    config()->set(['communities.reserved_names_owners' => ['operator@example.com'], 'app.name' => 'Example Site']);
    CommunityPlan::settle($this->community);
});

/**
 * @param  array<string, mixed>  $more
 */
function givePlan(string $plan, array $more = [], ?User $by = null, ?Community $community = null): CommunityPlanGrant
{
    return app(GivesCommunityPlans::class)->give($by ?? test()->administrator, $community ?? test()->community, ['plan' => $plan, 'reason' => 'Pilot of the writing course', ...$more]);
}

function endPlan(CommunityPlanGrant $grant, string $reason = 'The pilot is over', ?User $by = null): CommunityPlanGrant
{
    return app(EndsCommunityPlans::class)->end($by ?? test()->administrator, $grant, ['reason' => $reason]);
}

/**
 * @return array{string|null, string|null, string|null}
 */
function givenPlanStored(): array
{
    return array_values((array) DB::table('communities')->where('id', test()->community->id)->first(['plan_key', 'kept_plan_key', 'plan_lost_on']));
}

/**
 * The text of the last email, one sentence for each line, without the frame of the email
 *
 * @return list<string>
 */
function planMailText(): array
{
    /** @var PlanNotice $mail */
    $mail = Mail::queued(PlanNotice::class)->last();
    $mail = (new PlanNotice($mail->reader->fresh(), $mail->grant->fresh(), $mail->isEnd))->build();

    return [$mail->subject, ...$mail->viewData['sentences']];
}

// ---------------------------------------------------------------------------------------------------------------------
// To give
// ---------------------------------------------------------------------------------------------------------------------

test('an administrator gives a plan with a reason and a last day, and the owner reads both in an email', function () {
    $grant = givePlan('oak', ['until' => '2027-06-30', 'reason' => "  Pilot of\nthe writing course "]);

    expect(givenPlanStored())->toBe(['oak', null, null])
        // The caller holds the plan too
        ->and($this->community->plan_key)->toBe('oak')
        ->and($grant->only(['plan_key', 'reason', 'given_by_id', 'ended_at']))->toBe(['plan_key' => 'oak', 'reason' => 'Pilot of the writing course', 'given_by_id' => $this->administrator->id, 'ended_at' => null])
        ->and([$grant->starts_on->toDateString(), $grant->ends_on?->toDateString()])->toBe(['2027-03-10', '2027-06-30']);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(PlanNotice::class, fn (PlanNotice $mail): bool => $mail->reader->is($this->c['owner']) && ! $mail->isEnd);
    expect(planMailText())->toBe([
        'Garden Club has the plan Oak until 30 June 2027',
        'Garden Club has the plan Oak until 30 June 2027.',
        'The team of Example Site gave it. The reason: Pilot of the writing course.',
        'You can use it from now on. The page "Plan" says what it has.',
        'The last day of what it got is 30 June 2027.',
    ])->and(MailDelivery::query()->sole()->only(['user_id', 'kind']))->toBe(['user_id' => $this->c['owner']->id, 'kind' => KnowiiMailKind::Account]);
});

test('an exemption by hand gives everything, and the email never says that it has no end', function () {
    givePlan('all', ['reason' => 'Run by a friend of the site!']);

    expect(givenPlanStored())->toBe(['all', null, null])->and(planMailText())->toBe([
        'Garden Club has everything that this site has',
        'Garden Club has everything that this site has.',
        'The team of Example Site gave it. The reason: Run by a friend of the site!',
        'You can use it from now on. The page "Plan" says what it has.',
        'It has no last day.',
    ]);
});

test('a plan that is smaller than the one of now changes nothing, and the email says it', function () {
    givePlan('forest');
    givePlan('birch', ['until' => '2027-04-01']);

    expect(givenPlanStored())->toBe(['forest', null, null])->and(planMailText())->toBe([
        'Garden Club got the plan Birch until 1 April 2027',
        'Garden Club got the plan Birch until 1 April 2027.',
        'The team of Example Site gave it. The reason: Pilot of the writing course.',
        'Now it has the plan Forest, which is more. You can use all of it. The page "Plan" says what it has.',
        'The last day of what it got is 1 April 2027.',
    ]);
});

test('the same plan again takes the place of the one that runs, without a loss for a moment', function () {
    $first = givePlan('oak', ['until' => '2027-03-20']);
    $second = givePlan('oak', ['until' => '2027-12-31', 'reason' => 'It goes well']);

    expect(givenPlanStored())->toBe(['oak', null, null])
        ->and($first->refresh()->end_kind)->toBe(KnowiiPlanEndKind::Replaced)->and($first->ended_at)->not->toBeNull()->and($first->ended_by_id)->toBe($this->administrator->id)->and($first->end_reason)->toBeNull()
        ->and(CommunityPlanGrant::query()->running()->sole()->is($second))->toBeTrue();
    // The first email says nothing any more
    $mail = Mail::queued(PlanNotice::class, static fn (PlanNotice $mail): bool => $mail->grant->is($first))->sole();
    expect($mail->grant->refresh() && $mail->refusal($this->c['owner']) === PlanNotice::OVER)->toBeTrue();
});

test('the same plan again keeps the day of a loss that came before', function () {
    endPlan(givePlan('forest'));
    givePlan('oak');
    expect(givenPlanStored())->toBe(['oak', 'forest', '2027-03-10']);
    $this->travel(3)->days();
    givePlan('oak');

    expect(givenPlanStored())->toBe(['oak', 'forest', '2027-03-10']);
});

test('the same plan again after its last day, before the run of the night: the old one ended by itself', function () {
    $first = givePlan('oak', ['until' => '2027-03-10']);
    $this->travelTo(CarbonImmutable::parse('2027-03-11T00:05:00Z'));
    givePlan('oak');

    expect($first->refresh()->end_kind)->toBe(KnowiiPlanEndKind::LastDay)->and(givenPlanStored())->toBe(['oak', null, null]);
});

test('nobody but an administrator of the instance gives or ends a plan, and nothing is written, logged or sent', function (Closure $person) {
    $grant = givePlan('birch');
    $rows = CommunityPlanGrant::query()->get()->toArray();
    Mail::fake();
    $log = Log::spy();

    $by = $person();
    expect(InstanceAdministrators::has($by))->toBeFalse();
    expect(static fn () => givePlan('forest', by: $by))->toThrow(AuthorizationException::class);
    // Also with an input that is wrong: the answer says nothing about it
    expect(static fn () => givePlan('nothing', ['reason' => ''], $by))->toThrow(AuthorizationException::class);
    expect(static fn () => endPlan($grant, by: $by))->toThrow(AuthorizationException::class);
    expect(static fn () => endPlan($grant, '', $by))->toThrow(AuthorizationException::class);

    expect(givenPlanStored())->toBe(['birch', null, null])->and(CommunityPlanGrant::query()->get()->toArray())->toBe($rows);
    Mail::assertNothingQueued();
    $log->shouldNotHaveReceived('info');
})->with([
    'the owner' => [fn () => test()->c['owner']],
    'an admin of the community' => [fn () => test()->c['admin']],
    'a moderator' => [fn () => test()->c['moderator']],
    'a member' => [fn () => test()->c['member']],
    'another person' => [fn () => test()->c['outsider']],
    'an administrator whose address is not verified' => [function () {
        test()->administrator->forceFill(['email_verified_at' => null])->save();

        return test()->administrator;
    }],
    'an administrator who is out of the setting' => [function () {
        config()->set('communities.reserved_names_owners', []);

        return test()->administrator;
    }],
]);

test('what cannot be given is refused, with a text that says why, and nothing changes', function (array $input, string $field, string $problem) {
    $errors = [];
    try {
        app(GivesCommunityPlans::class)->give($this->administrator, $this->community, ['plan' => 'oak', 'reason' => 'A test', ...$input]);
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toBe([$field => [$problem]])->and(CommunityPlanGrant::query()->count())->toBe(0)->and(givenPlanStored())->toBe(['acorn', null, null]);
    Mail::assertNothingQueued();
})->with([
    'an unknown plan' => [['plan' => 'elm'], 'plan', 'This instance has no such plan. It can be: birch, oak, forest, all ("all" is everything, as an exemption)'],
    'the plan that everybody has' => [['plan' => 'acorn'], 'plan', 'Every community has the plan "acorn" already'],
    'no plan' => [['plan' => null], 'plan', 'The plan field is required.'],
    'a plan that is no text' => [['plan' => ['oak']], 'plan', 'The plan field must be a string.'],
    'no reason' => [['reason' => null], 'reason', 'Write a reason. The owner of the community reads it'],
    'a reason that shows nothing' => [['reason' => " \u{200B}\n"], 'reason', 'Write a reason. The owner of the community reads it'],
    'a reason that is too long' => [['reason' => str_repeat('a', 501)], 'reason', 'Use at most 500 characters for the reason.'],
    'a last day that is over' => [['until' => '2027-03-09'], 'until', 'The last day is today or later, in UTC'],
    'a last day in another form' => [['until' => '30/06/2027'], 'until', 'Write the last day as 2027-06-30'],
    'a day that is not there' => [['until' => '2027-02-30'], 'until', 'Write the last day as 2027-06-30'],
    'an empty last day' => [['until' => ''], 'until', 'Write the last day as 2027-06-30'],
    'a last day of one space' => [['until' => ' '], 'until', 'Write the last day as 2027-06-30'],
]);

test('a personal community and an instance without plans get none', function () {
    $personal = communityWithMembers(KnowiiCommunityVisibility::Personal)['community'];
    expect(static fn () => givePlan('oak', community: $personal))->toThrow(ValidationException::class, 'A personal community has no plan of its own');
    $grant = givePlan('oak');

    config()->set('features.off', ['plans']);
    expect(static fn () => givePlan('forest'))->toThrow(BusinessException::class, 'This instance has no plans.')
        ->and(static fn () => endPlan($grant))->toThrow(BusinessException::class, 'This instance has no plans.')
        ->and($grant->refresh()->ended_at)->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// To end
// ---------------------------------------------------------------------------------------------------------------------

test('an administrator ends a plan with a reason: what worked is kept, and the owner reads it in an email', function () {
    $grant = givePlan('oak', ['until' => '2027-06-30']);
    $this->travel(5)->days();
    $ended = endPlan($grant);

    expect($ended->is($grant))->toBeTrue()->and($ended->end_kind)->toBe(KnowiiPlanEndKind::ByHand)->and($ended->ended_by_id)->toBe($this->administrator->id)
        ->and($ended->end_reason)->toBe('The pilot is over')->and(givenPlanStored())->toBe(['acorn', 'oak', '2027-03-15'])
        ->and(planMailText())->toBe([
            'The plan Oak of Garden Club ended',
            'The plan Oak of Garden Club ended.',
            'The team of Example Site ended it. The reason: The pilot is over.',
            'Garden Club is on Acorn now.',
            'What it has stays as it is, and you can go on with it. Before anything stops, you get an email, at least 14 days before.',
        ]);
});

test('the email about an end promises time only when something is lost, and says what still counts', function () {
    givePlan('all');
    $forest = givePlan('forest');
    endPlan($forest);
    expect(planMailText())->toBe(['The plan Forest of Garden Club ended', 'The plan Forest of Garden Club ended.', 'The team of Example Site ended it. The reason: The pilot is over.', 'Garden Club still has everything that this site has.']);

    givePlan('forest');
    endPlan(CommunityPlanGrant::query()->running()->where('plan_key', 'all')->sole());
    // Forest has every feature: a smaller number is no loss
    expect(givenPlanStored())->toBe(['forest', null, null])
        ->and(planMailText())->toBe(['The exemption of Garden Club ended', 'The exemption of Garden Club ended.', 'The team of Example Site ended it. The reason: The pilot is over.', 'Garden Club is on Forest now.']);
});

test('a plan that ended already is a conflict: nothing is written and nobody is told', function (Closure $end) {
    $grant = givePlan('oak', ['until' => '2027-03-12']);
    $end($grant);
    $before = $grant->fresh()?->toArray();
    Mail::fake();

    expect(static fn () => endPlan($grant, 'Again'))->toThrow(ConflictException::class, 'This plan ended already.')->and($grant->fresh()?->toArray())->toBe($before);
    Mail::assertNothingQueued();
})->with([
    'by hand' => [fn (CommunityPlanGrant $grant) => endPlan($grant)],
    'the same plan was given again' => [fn () => givePlan('oak')],
    'its last day is over, before the run of the night' => [fn () => test()->travelTo(CarbonImmutable::parse('2027-03-13T00:01:00Z'))],
]);

test('an end needs a reason', function () {
    $grant = givePlan('oak');
    expect(static fn () => endPlan($grant, ' '))->toThrow(ValidationException::class, 'Write a reason. The owner of the community reads it')
        ->and(static fn () => endPlan($grant, str_repeat('a', 501)))->toThrow(ValidationException::class, 'Use at most 500 characters for the reason.')
        ->and($grant->refresh()->ended_at)->toBeNull();
});

test('no act while the file does not have a plan that communities need: nothing is stored and nobody is told', function () {
    $grant = givePlan('forest');
    givePlan('oak');
    Mail::fake();
    config()->set('plans.plans', array_values(array_filter(config('plans.plans'), static fn (array $plan): bool => $plan['key'] !== 'oak')));

    expect(static fn () => endPlan($grant))->toThrow(BusinessException::class, 'The plan "oak" is not there')
        ->and(static fn () => givePlan('birch'))->toThrow(BusinessException::class, 'The plan "oak" is not there')
        ->and($grant->refresh()->ended_at)->toBeNull()->and(CommunityPlanGrant::query()->count())->toBe(2);
    Mail::assertNothingQueued();
});

// ---------------------------------------------------------------------------------------------------------------------
// The email
// ---------------------------------------------------------------------------------------------------------------------

test('the email comes after the transaction of the act: none goes when the act is not stored', function (Closure $act) {
    $birch = givePlan('birch');
    Mail::fake();
    $rows = [CommunityPlanGrant::query()->get()->toArray(), MailDelivery::query()->count()];
    $isStopped = true;
    DB::beforeExecuting(static function (string $query) use (&$isStopped): void {
        if ($isStopped && str_starts_with($query, 'update "communities"')) {
            throw new RuntimeException('The database stopped');
        }
    });
    // The test has a transaction of its own around the act
    $level = DB::transactionLevel();
    $queued = null;
    DB::listen(static function (QueryExecuted $query) use (&$queued, $level): void {
        if (str_contains($query->sql, 'mail_deliveries')) {
            $queued = DB::transactionLevel() - $level;
        }
    });

    expect(static fn () => $act($birch))->toThrow(RuntimeException::class, 'The database stopped');
    Mail::assertNothingQueued();
    expect([CommunityPlanGrant::query()->get()->toArray(), MailDelivery::query()->count()])->toBe($rows);

    // And with a database that works, no transaction of the act is open any more when the email is written
    $isStopped = false;
    $act($birch);
    Mail::assertQueuedCount(1);
    expect($queued)->toBe(0);
})->with([
    'a plan that is given' => [fn () => givePlan('oak')],
    'a plan that ends' => [fn (CommunityPlanGrant $grant) => endPlan($grant)],
]);

test('the email about a given plan promises time when something of before is kept', function () {
    endPlan(givePlan('oak'));
    givePlan('birch');

    expect(givenPlanStored())->toBe(['birch', 'oak', '2027-03-10'])
        ->and(planMailText())->toContain('What it has stays as it is, and you can go on with it. Before anything stops, you get an email, at least 14 days before.');
});

test('the email goes to the owner of the moment, and to nobody without a verified address', function () {
    $this->c['owner']->forceFill(['email_verified_at' => null])->save();
    $grant = givePlan('oak');
    Mail::assertNothingQueued();

    $owner = $this->c['owner']->refresh();
    expect((new PlanNotice($owner, $grant->fresh(), false))->refusal($owner))->not->toBeNull();
    $owner->forceFill(['email_verified_at' => now()])->save();
    $mail = new PlanNotice($owner, $grant->fresh(), false);
    expect($mail->refusal($owner))->toBeNull();
    $this->community->update(['owner_id' => $this->c['admin']->id]);
    expect((new PlanNotice($owner, $grant->fresh(), false))->refusal($owner))->toBe(PlanNotice::NOT_FOR_THEM);
    $this->community->update(['owner_id' => $owner->id]);
    config()->set('features.off', ['plans']);
    expect((new PlanNotice($owner, $grant->fresh(), false))->refusal($owner))->toBe(PlanNotice::NOT_FOR_THEM);
});

test('the owner of after the act gets the email, also when the caller read the community before a transfer', function () {
    $before = Community::query()->findOrFail($this->community->id);
    $this->community->update(['owner_id' => $this->c['admin']->id]);
    givePlan('oak', community: $before);

    Mail::assertQueued(PlanNotice::class, fn (PlanNotice $mail): bool => $mail->reader->is($this->c['admin']));
});

test('the account of an administrator goes, and the act stays without a name', function () {
    $grant = givePlan('oak');
    endPlan($grant);
    $this->administrator->delete();

    expect($grant->refresh()->only(['given_by_id', 'ended_by_id', 'reason', 'end_reason']))
        ->toBe(['given_by_id' => null, 'ended_by_id' => null, 'reason' => 'Pilot of the writing course', 'end_reason' => 'The pilot is over']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Two acts at the same moment
// ---------------------------------------------------------------------------------------------------------------------

test('two acts for one community at the same moment: the second one waits, and starts from what the first one left', function (Closure $first, Closure $second, array $stored, int $running) {
    withoutTestTransaction(function () use ($first, $second, $stored, $running): void {
        $owner = User::factory()->withUserProfile()->create();
        $administrator = User::factory()->create(['email' => 'operator@example.com']);
        $this->community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
        CommunityPlan::settle($this->community);
        $this->administrator = $administrator;
        givePlan('birch', ['until' => '2027-03-20']);
        // Each model is read on the connection of its act
        $act = fn (Closure $do): Closure => function () use ($do, $administrator): mixed {
            $this->administrator = User::query()->findOrFail($administrator->id);
            $this->community = Community::query()->findOrFail($this->community->id);

            return $do();
        };

        changesAtTheSameMoment($act($first), $act($second), '/^select .* from "communities" .* for no key update/');
        expect(givenPlanStored())->toBe($stored)->and(CommunityPlanGrant::query()->running()->count())->toBe($running);
    });
})->with([
    'the same plan two times' => [fn () => givePlan('oak'), fn () => givePlan('oak'), ['oak', null, null], 2],
    'two plans' => [fn () => givePlan('forest'), fn () => givePlan('oak'), ['forest', null, null], 3],
    'an act and the run of the night' => [fn () => givePlan('oak'), fn () => CommunityPlan::settle(test()->community), ['oak', null, null], 2],
    'an end and a new one' => [fn () => endPlan(CommunityPlanGrant::query()->sole()), fn () => givePlan('birch'), ['birch', null, null], 1],
    'two ends' => [fn () => endPlan(CommunityPlanGrant::query()->sole()), function () {
        // It read the row before the first one ended it
        $grant = CommunityPlanGrant::query()->orderBy('id')->firstOrFail();
        try {
            endPlan($grant);
        } catch (ConflictException) {
            return 'conflict';
        }
        throw new RuntimeException('The second end went through');
    }, ['acorn', 'birch', '2027-03-10'], 0],
]);
