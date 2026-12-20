<?php

use App\ApiRoutes;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Users\DeletesAccounts;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
 * The operator holds a moderation case while a complaint or a request of an authority is open (#1394, section 4.1 point 4
 * of the reports design): the case stays whole until the operator releases it. `retention:prune` keeps it, a withdrawn
 * report stays with it, and the deletion of the account of a reporter keeps the text of the report. The release then does
 * what the withdraw and the deletion do.
 */

/**
 * A decided case, closed long before the end of its period
 */
function mchClosedCase(): ModerationCase
{
    $case = ModerationCase::factory()->onPost(Post::factory()->create())->kept()->create();
    $case->forceFill(['decided_at' => now()->subDays(400), 'closed_at' => now()->subDays(400)])->save();
    Report::factory()->on($case)->create();

    return $case;
}

/**
 * An open case that the operator holds
 */
function mchHeldOpenCase(): ModerationCase
{
    return ModerationCase::factory()->onPost(Post::factory()->create())->held()->create();
}

function mchWithdraw(Report $report): void
{
    $report->refresh();
    app(WithdrawsReports::class)->withdraw($report->reporter ?? throw new RuntimeException('no reporter'), $report->community, $report);
}

/**
 * The report as the database holds it, also when it is withdrawn
 */
function mchStored(Report $report): ?Report
{
    return Report::withoutGlobalScope(Report::NOT_WITHDRAWN)->whereKey($report->id)->first();
}

test('the last reporter of a held case withdraws: the report leaves their list, and the case keeps its copy and the report', function () {
    $case = mchHeldOpenCase();
    $reporter = User::factory()->create();
    $report = Report::factory()->on($case)->by($reporter)->create(['text' => 'Qxhold words of the reporter']);

    mchWithdraw($report);

    Sanctum::actingAs($reporter, ['reports:read']);
    expect($this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk()->json('data'))->toBe([])
        ->and(Report::query()->where('reporter_id', $reporter->id)->exists())->toBeFalse()
        ->and($case->fresh()?->content_copy)->not->toBeNull()
        ->and($case->fresh()?->reports()->count())->toBe(0)
        ->and(mchStored($report)?->text)->toBe('Qxhold words of the reporter')
        ->and(mchStored($report)?->reporter_id)->toBe($reporter->id)
        ->and(mchStored($report)?->withdrawn_at)->not->toBeNull();

    // A withdrawn report is withdrawn once; the person can report the case again
    expect(fn () => mchWithdraw(mchStored($report) ?? $report))->toThrow(ModelNotFoundException::class);
    expect(Report::factory()->on($case)->by($reporter)->create()->exists)->toBeTrue();
});

test('the deletion of the account of a reporter keeps the text of their report on a held case, and clears it on another case', function () {
    $reporter = User::factory()->create();
    $held = Report::factory()->on(mchHeldOpenCase())->by($reporter)->create(['text' => 'Qxhold kept text']);
    $other = Report::factory()->on(ModerationCase::factory()->onPost(Post::factory()->create())->create())->by($reporter)->create(['text' => 'Qxhold cleared text']);

    app(DeletesAccounts::class)->delete($reporter->fresh() ?? $reporter, ['password' => 'password']);

    expect($held->fresh()?->reporter_id)->toBeNull()
        ->and($held->fresh()?->text)->toBe('Qxhold kept text')
        ->and($other->fresh()?->reporter_id)->toBeNull()
        ->and($other->fresh()?->text)->toBeNull();
});

test('the release does what the withdraw and the deletion would have done', function () {
    // A case whose only report was withdrawn while it was held
    $empty = mchHeldOpenCase();
    mchWithdraw(Report::factory()->on($empty)->by(User::factory()->create())->create());
    // A case with a withdrawn report, a report of a deleted account, and a report that stays
    $kept = mchHeldOpenCase();
    $withdrawn = Report::factory()->on($kept)->by(User::factory()->create())->create(['text' => 'Qxhold withdrawn']);
    mchWithdraw($withdrawn);
    $gone = User::factory()->create();
    $ofGone = Report::factory()->on($kept)->by($gone)->create(['text' => 'Qxhold of a deleted account']);
    app(DeletesAccounts::class)->delete($gone->fresh() ?? $gone, ['password' => 'password']);
    $stays = Report::factory()->on($kept)->create(['text' => 'Qxhold stays']);

    $this->artisan('moderation-cases:hold', ['case' => $empty->cuid, '--release' => true])->assertSuccessful();
    $this->artisan('moderation-cases:hold', ['case' => $kept->cuid, '--release' => true])->assertSuccessful();

    expect(ModerationCase::query()->whereKey($empty->id)->exists())->toBeFalse()
        ->and(Report::withoutGlobalScope(Report::NOT_WITHDRAWN)->where('moderation_case_id', $empty->id)->exists())->toBeFalse()
        ->and($kept->fresh()?->held_at)->toBeNull()
        ->and($kept->fresh()?->content_copy)->not->toBeNull()
        ->and(mchStored($withdrawn))->toBeNull()
        ->and($ofGone->fresh()?->text)->toBeNull()
        ->and($ofGone->fresh()?->reason)->not->toBeNull()
        ->and($stays->fresh()?->text)->toBe('Qxhold stays');
});

test('the operator holds a case: the prune keeps it until the operator releases it', function () {
    $case = mchClosedCase();
    $other = mchClosedCase();

    $this->artisan('moderation-cases:hold', ['case' => $case->cuid])->assertSuccessful();
    expect($case->fresh()?->held_at)->not->toBeNull()
        ->and($other->fresh()?->held_at)->toBeNull();

    $this->artisan('retention:prune')->assertSuccessful();
    expect(ModerationCase::query()->whereKey($case->id)->exists())->toBeTrue()
        ->and(Report::query()->where('moderation_case_id', $case->id)->exists())->toBeTrue()
        ->and(ModerationCase::query()->whereKey($other->id)->exists())->toBeFalse();

    $this->artisan('moderation-cases:hold', ['case' => $case->cuid, '--release' => true])->assertSuccessful();
    expect($case->fresh()?->held_at)->toBeNull();

    $this->artisan('retention:prune')->assertSuccessful();
    expect(ModerationCase::query()->whereKey($case->id)->exists())->toBeFalse();
});

test('a hold keeps its first time, and a cuid that names no case fails', function () {
    $case = mchClosedCase();
    $case->forceFill(['held_at' => now()->subDays(3)])->save();
    $first = $case->fresh()?->held_at?->toIso8601String();

    $this->artisan('moderation-cases:hold', ['case' => $case->cuid])->assertSuccessful();
    expect($case->fresh()?->held_at?->toIso8601String())->toBe($first);

    $this->artisan('moderation-cases:hold', ['case' => 'nothing-has-this-cuid'])->assertFailed();
    $this->artisan('moderation-cases:hold', ['case' => 'nothing-has-this-cuid', '--release' => true])->assertFailed();
});

test('the log line of a hold and of a release names the case only', function () {
    $case = mchClosedCase();
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$lines): void {
        $lines[] = [$logged->message, $logged->context];
    });

    $this->artisan('moderation-cases:hold', ['case' => $case->cuid])->assertSuccessful();
    $this->artisan('moderation-cases:hold', ['case' => $case->cuid, '--release' => true])->assertSuccessful();

    expect(array_values(array_filter($lines, static fn (array $line): bool => str_starts_with($line[0], 'Moderation case'))))->toBe([
        ['Moderation case held', ['case' => $case->cuid]],
        ['Moderation case released', ['case' => $case->cuid]],
    ]);
});
