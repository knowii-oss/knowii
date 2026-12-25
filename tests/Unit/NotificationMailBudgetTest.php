<?php

use App\Support\NotificationMailBudget;
use Carbon\CarbonImmutable;

/*
 * The weekly budget of the notification email of one account (#1393, ADR 0084, design 6.5): 7 emails in any 7 x 24 hours,
 * one of them kept for the weekly summary.
 */

/**
 * The first moment with a place, as minutes from now. The emails are given as minutes before now
 *
 * @param  list<int>  $others
 * @param  list<int>  $summaries
 */
function nmbWait(bool $isSummary, array $others, array $summaries = []): int
{
    $now = CarbonImmutable::parse('2026-12-25T12:00:00Z');
    $at = static fn (int $minutes): CarbonImmutable => $now->subMinutes($minutes);

    return (int) $now->diffInMinutes(NotificationMailBudget::next($now, $isSummary, array_map($at, $summaries), array_map($at, $others)));
}

const NMB_WEEK = 7 * 24 * 60;

test('an account without an email has a place now (#1393)', function () {
    expect(nmbWait(false, []))->toBe(0)->and(nmbWait(true, []))->toBe(0);
});

test('the 6th email of 7 days goes; the 7th waits, because its place is kept for the summary; the summary takes it (#1393)', function () {
    $five = [100, 200, 300, 400, 500];
    $six = [...$five, 600];

    expect(nmbWait(false, $five))->toBe(0)
        ->and(nmbWait(false, $six))->toBe(NMB_WEEK - 600)
        ->and(nmbWait(true, $six))->toBe(0)
        // The 8th: no place for either
        ->and(nmbWait(false, $six, [50]))->toBe(NMB_WEEK - 600)
        ->and(nmbWait(true, $six, [50]))->toBe(NMB_WEEK - 600);
});

test('two summaries in 7 days leave 5 places for the other emails (#1393)', function () {
    expect(nmbWait(false, [100, 200, 300, 400], [1000, 2000]))->toBe(0)
        ->and(nmbWait(false, [100, 200, 300, 400, 500], [1000, 2000]))->toBe(NMB_WEEK - 2000)
        ->and(nmbWait(true, [100, 200, 300, 400, 500], [1000, 2000]))->toBe(NMB_WEEK - 2000);
});

test('an email of exactly 7 days ago is out, one of a minute later is in (#1393)', function () {
    $five = [100, 200, 300, 400, 500];

    expect(nmbWait(false, [...$five, NMB_WEEK]))->toBe(0)
        ->and(nmbWait(false, [...$five, NMB_WEEK - 1]))->toBe(1);
});

test('more emails than the budget: the place comes when enough of them are out (#1393)', function () {
    expect(nmbWait(false, [100, 200, 300, 400, 500, 600, 700, 800]))->toBe(NMB_WEEK - 600);
});

test('the 7 days are 168 hours, also over a change of the clock (#1393)', function () {
    $now = CarbonImmutable::parse('2027-03-30 12:00', 'Europe/Brussels');
    $sent = array_fill(0, 6, CarbonImmutable::parse('2027-03-27 12:00', 'Europe/Brussels'));

    expect(NotificationMailBudget::next($now, false, [], $sent)->format('Y-m-d H:i P'))->toBe('2027-04-03 13:00 +02:00')
        ->and(NotificationMailBudget::windowStart($now)->format('Y-m-d H:i P'))->toBe('2027-03-23 11:00 +01:00');
});
