<?php

use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/*
 * The operator holds a moderation case while a complaint or a request of an authority is open (#1394, section 4.1 point 4
 * of the reports design): `retention:prune` keeps it until the operator releases it.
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
