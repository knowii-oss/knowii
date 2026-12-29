<?php

use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Mail\PlanNotice;
use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\CommunityPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

/*
 * The commands of an operator for the plans (#1910, ADR 0090): plans:give, plans:end and plans:show
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    plansConfigured();
    Mail::fake();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Garden <b>Club</b>', 'slug' => 'garden-club', 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->administrator = User::factory()->create(['email' => 'operator@example.com']);
    config()->set('communities.reserved_names_owners', ['operator@example.com']);
    CommunityPlan::settle($this->community);
});

/**
 * @param  array<string, string>  $arguments
 * @return array{int, string}
 */
function planCommand(string $command, array $arguments = []): array
{
    return [$code = Artisan::call($command, $arguments), trim(Artisan::output())];
}

test('an operator gives a plan, reads what counts, and ends it', function () {
    [$code, $text] = planCommand('plans:give', ['community' => 'garden-club', 'plan' => 'oak', '--reason' => 'Pilot', '--until' => '2027-06-30', '--as' => 'Operator@example.com']);
    $grant = CommunityPlanGrant::query()->sole();
    expect($code)->toBe(0)->and($grant->given_by_id)->toBe($this->administrator->id)
        ->and($text)->toBe("Garden <b>Club</b> got {$grant->cuid}: Oak (oak), from 2027-03-10 to 2027-06-30. Given by operator@example.com: \"Pilot\".\nWhat counts now: Oak (oak).");
    Mail::assertQueued(PlanNotice::class, 1);

    // By the cuid too, and without a person
    [$code, $text] = planCommand('plans:give', ['community' => $this->community->cuid, 'plan' => 'birch', '--reason' => 'Beside it']);
    $birch = CommunityPlanGrant::query()->where('plan_key', 'birch')->sole();
    expect($code)->toBe(0)->and($birch->given_by_id)->toBeNull()
        ->and($text)->toContain('Birch (birch), from 2027-03-10 without a last day. Given by the server, or an account that is gone: "Beside it".')->toEndWith('What counts now: Oak (oak).');

    [$code, $text] = planCommand('plans:end', ['grant' => $grant->cuid, '--reason' => 'It is over']);
    expect($code)->toBe(0)->and($text)->toContain('Ended on 2027-03-10 by the server, or an account that is gone: "It is over".')
        ->toEndWith('What counts now: Birch (birch), and Oak (oak) of before, since 2027-03-10.');
    expect(planCommand('plans:end', ['grant' => $grant->cuid, '--reason' => 'Again']))->toBe([1, 'This plan ended already.']);
});

test('a wrong word is refused with a text that helps, and nothing changes', function (string $command, array $arguments, string $text) {
    $grant = CommunityPlanGrant::query()->create(['community_id' => $this->community->id, 'plan_key' => 'birch', 'reason' => 'A test', 'starts_on' => '2027-03-10']);
    $arguments = array_map(static fn (string $value): string => $value === 'GRANT' ? $grant->cuid : $value, $arguments);

    [$code, $answer] = planCommand($command, $arguments);
    expect($code)->toBe(1)->and($answer)->toContain($text)->and(CommunityPlanGrant::query()->sole()->ended_at)->toBeNull();
    Mail::assertNothingQueued();
})->with([
    'an unknown community' => ['plans:give', ['community' => 'nobody', 'plan' => 'oak', '--reason' => 'A test'], 'No community has this short name or this cuid.'],
    'an unknown plan' => ['plans:give', ['community' => 'garden-club', 'plan' => 'elm', '--reason' => 'A test'], 'This instance has no such plan. It can be: birch, oak, forest, all'],
    'no reason' => ['plans:give', ['community' => 'garden-club', 'plan' => 'oak'], 'Write a reason. The owner of the community reads it'],
    'a day that is over' => ['plans:give', ['community' => 'garden-club', 'plan' => 'oak', '--reason' => 'A test', '--until' => '2027-03-09'], 'The last day is today or later, in UTC'],
    'a person who is no administrator' => ['plans:give', ['community' => 'garden-club', 'plan' => 'oak', '--reason' => 'A test', '--as' => 'nobody@example.com'], 'This is not the address of an administrator of the instance.'],
    'an end by a person who is no administrator' => ['plans:end', ['grant' => 'GRANT', '--reason' => 'A test', '--as' => 'nobody@example.com'], 'This is not the address of an administrator of the instance.'],
    'an unknown plan by hand' => ['plans:end', ['grant' => 'abcdefghij', '--reason' => 'A test'], 'No plan that was given by hand has this id.'],
    'an end without a reason' => ['plans:end', ['grant' => 'GRANT'], 'Write a reason. The owner of the community reads it'],
    'a community that is not there' => ['plans:show', ['community' => 'nobody'], 'No community has this short name or this cuid.'],
]);

test('an operator reads which community has more than the first plan', function () {
    expect(planCommand('plans:show'))->toBe([0, 'Every community has Acorn (acorn).']);

    planCommand('plans:give', ['community' => 'garden-club', 'plan' => 'oak', '--reason' => 'Pilot']);
    $new = communityWithMembers()['community'];
    [$code, $text] = planCommand('plans:show');
    expect($code)->toBe(0)->and(explode("\n", $text))->toBe([
        "garden-club ({$this->community->cuid}): Oak (oak)",
        "{$new->slug} ({$new->cuid}): none yet: it has everything until the next run of plans:settle",
        'Every other community has Acorn (acorn).',
    ]);
});

test('an operator reads one community: what it can use, how much it uses and every plan by hand', function () {
    config()->set('plans.exempt', [['community' => $this->community->cuid, 'reason' => 'Our own <i>community</i>', 'until' => '2027-05-01']]);
    planCommand('plans:give', ['community' => 'garden-club', 'plan' => 'birch', '--reason' => 'Pilot', '--as' => 'operator@example.com']);
    $grant = CommunityPlanGrant::query()->sole();
    expect(planCommand('plans:show', ['community' => 'garden-club']))->toBe([0, implode("\n", [
        "Garden <b>Club</b>, garden-club ({$this->community->cuid})",
        'What counts now: everything (all)',
        'Exempt in the file to 2027-05-01: "Our own <i>community</i>"',
        'Features: programs',
        'Can be private or by invitation: yes',
        'Members: 4, no limit',
        'Team: 2, no limit',
        'Spaces: 0, no limit',
        'Storage: 0 GB, no limit',
        'Given by hand, the last one first:',
        "- {$grant->cuid}: Birch (birch), from 2027-03-10 without a last day. Given by operator@example.com: \"Pilot\".",
    ])]);

    config()->set('plans.exempt', []);
    CommunityPlan::settle($this->community);
    planCommand('plans:end', ['grant' => $grant->cuid, '--reason' => 'Over']);
    $this->community->forceFill(['kept_plan_key' => null, 'plan_lost_on' => null])->saveQuietly();
    [, $text] = planCommand('plans:show', ['community' => 'garden-club']);
    expect($text)->toContain('What counts now: Acorn (acorn)')->toContain('Features: none that a plan holds')->toContain('Can be private or by invitation: no')
        ->toContain('Members: 4 of 40')->toContain('Storage: 0 GB of 512 MB');
});

test('an operator who writes the first file reads the cuid of a community, on an instance without plans', function () {
    config()->set('plans', null);
    expect(planCommand('plans:show', ['community' => 'garden-club']))->toBe([0, "This instance has no plans.\nGarden <b>Club</b>, garden-club ({$this->community->cuid})"])
        ->and(planCommand('plans:show', ['community' => 'nobody'])[0])->toBe(1);
});
