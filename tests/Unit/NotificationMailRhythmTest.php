<?php

use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailRhythm;
use Carbon\CarbonImmutable;

/*
 * When the email about replies, mentions and direct messages goes (#1393, ADR 0084, design 6.2 and 6.7). The class has no
 * clock and no database: each case gives the moments. The local times of a case are in the zone of the case.
 */

/**
 * @param  list<KnowiiNotificationEmailGroup>  $stoppedGroups
 */
function nmrChoices(string $zone = 'Europe/Brussels', KnowiiNotificationEmailRhythm $rhythm = KnowiiNotificationEmailRhythm::Soon, string $from = '22:00', string $until = '08:00', ?string $pausedUntil = null, array $stoppedGroups = []): NotificationMailChoices
{
    return new NotificationMailChoices($zone, $rhythm, $from, $until, $pausedUntil === null ? null : CarbonImmutable::parse($pausedUntil, $zone), $stoppedGroups);
}

/**
 * The next moment as a local time with its offset. `$now` null: the moment of the item
 *
 * @param  list<string>  $sent
 */
function nmrNext(NotificationMailChoices $choices, string $waitingSince, array $sent = [], ?string $now = null): ?string
{
    $at = static fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, $choices->zone)->utc();

    return NotificationMailRhythm::next($at($waitingSince), $at($now ?? $waitingSince), $choices, array_map($at, $sent))
        ?->setTimezone($choices->zone)->format('Y-m-d H:i:s P');
}

const NMR_TWICE = KnowiiNotificationEmailRhythm::TwiceADay;

// "Soon, then together"

test('soon: the first item of a day goes after 10 minutes, a later one at 17:00, one after 17:00 the next morning (#1393)', function () {
    $soon = nmrChoices();

    expect(nmrNext($soon, '2026-12-25 10:00'))->toBe('2026-12-25 10:10:00 +01:00')
        ->and(nmrNext($soon, '2026-12-25 11:00', ['2026-12-25 10:10']))->toBe('2026-12-25 17:00:00 +01:00')
        ->and(nmrNext($soon, '2026-12-25 18:00', ['2026-12-25 10:10']))->toBe('2026-12-26 08:00:00 +01:00')
        // The mail of yesterday does not count today
        ->and(nmrNext($soon, '2026-12-25 11:00', ['2026-12-24 17:00']))->toBe('2026-12-25 11:10:00 +01:00');
});

test('soon: an item of the night waits for 08:00, and that mail is the first one of the day (#1393)', function () {
    $soon = nmrChoices();

    expect(nmrNext($soon, '2026-12-25 23:30'))->toBe('2026-12-26 08:00:00 +01:00')
        ->and(nmrNext($soon, '2026-12-26 03:00'))->toBe('2026-12-26 08:00:00 +01:00')
        // 21:55 plus 10 minutes is inside the quiet hours, 21:49 is not
        ->and(nmrNext($soon, '2026-12-25 21:55'))->toBe('2026-12-26 08:00:00 +01:00')
        ->and(nmrNext($soon, '2026-12-25 21:49'))->toBe('2026-12-25 21:59:00 +01:00')
        ->and(nmrNext($soon, '2026-12-26 09:00', ['2026-12-26 08:00']))->toBe('2026-12-26 17:00:00 +01:00')
        // Quiet hours that end at 06:00: the first email of the new day goes then, also after an email of the day before
        ->and(nmrNext(nmrChoices(until: '06:00'), '2026-12-25 21:55', ['2026-12-25 10:10']))->toBe('2026-12-26 06:00:00 +01:00');
});

test('soon: a wake-up after midnight finds the same moment as the one before it (#1393)', function () {
    $soon = nmrChoices(from: '00:00', until: '00:00');

    foreach (['2026-12-25 23:00', '2026-12-25 23:59', '2026-12-26 00:01', '2026-12-26 07:59'] as $now) {
        expect(nmrNext($soon, '2026-12-25 23:00', ['2026-12-25 10:10'], $now))->toBe('2026-12-26 08:00:00 +01:00');
    }
});

test('after a full day, a wake-up after midnight finds the same moment as the one before it (#1393)', function (KnowiiNotificationEmailRhythm $rhythm) {
    $choices = nmrChoices('UTC', $rhythm, '00:00', '00:00');
    $sent = ['2026-12-25 00:20', '2026-12-25 08:00'];

    foreach (['2026-12-25 10:00', '2026-12-25 23:59', '2026-12-26 00:01', '2026-12-26 07:59'] as $now) {
        expect(nmrNext($choices, '2026-12-25 10:00', $sent, $now))->toBe('2026-12-26 08:00:00 +00:00');
    }
    expect(nmrNext($choices, '2026-12-25 10:00', $sent, '2026-12-26 08:03'))->toBe('2026-12-26 08:03:00 +00:00');
})->with([KnowiiNotificationEmailRhythm::Soon, NMR_TWICE]);

test('soon: an item that no email of today carried waits for the next slot (#1393)', function () {
    // Its group was off when the email of 08:00 went
    expect(nmrNext(nmrChoices(), '2026-12-24 12:00', ['2026-12-25 08:00'], '2026-12-25 09:00'))->toBe('2026-12-25 17:00:00 +01:00');
});

// "Twice a day" and "Never"

test('twice a day: the next 08:00 or 17:00 (#1393)', function () {
    $twice = nmrChoices(rhythm: NMR_TWICE);

    expect(nmrNext($twice, '2026-12-25 07:00'))->toBe('2026-12-25 08:00:00 +01:00')
        ->and(nmrNext($twice, '2026-12-25 08:00'))->toBe('2026-12-25 08:00:00 +01:00')
        ->and(nmrNext($twice, '2026-12-25 08:00:01'))->toBe('2026-12-25 17:00:00 +01:00')
        ->and(nmrNext($twice, '2026-12-25 16:59'))->toBe('2026-12-25 17:00:00 +01:00')
        ->and(nmrNext($twice, '2026-12-25 17:01'))->toBe('2026-12-26 08:00:00 +01:00');
});

test('never: no moment (#1393)', function () {
    expect(nmrNext(nmrChoices(rhythm: KnowiiNotificationEmailRhythm::Never), '2026-12-25 10:00'))->toBeNull();
});

// A planner that runs a bit after the slot

test('a slot that is over some seconds or minutes ago still counts: the answer is now (#1393)', function () {
    $twice = nmrChoices(rhythm: NMR_TWICE);

    expect(nmrNext($twice, '2026-12-25 10:00', [], '2026-12-25 17:00:07'))->toBe('2026-12-25 17:00:07 +01:00')
        ->and(nmrNext($twice, '2026-12-25 10:00', [], '2026-12-25 17:25'))->toBe('2026-12-25 17:25:00 +01:00')
        ->and(nmrNext(nmrChoices(), '2026-12-25 10:00', [], '2026-12-25 10:12'))->toBe('2026-12-25 10:12:00 +01:00')
        // Then the quiet hours count for now, not for the slot
        ->and(nmrNext($twice, '2026-12-25 10:00', [], '2026-12-25 22:30'))->toBe('2026-12-26 08:00:00 +01:00');
});

test('the slot of an email that went is used, also when the email went at its first second (#1393)', function () {
    expect(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2026-12-25 08:00', ['2026-12-25 08:00'], '2026-12-25 08:01'))->toBe('2026-12-25 17:00:00 +01:00');
});

// Two a day

test('2 emails in a local day: the next one is the 08:00 of the day after (#1393)', function () {
    $two = ['2026-12-25 08:00', '2026-12-25 12:30'];

    expect(nmrNext(nmrChoices(), '2026-12-25 13:00', $two))->toBe('2026-12-26 08:00:00 +01:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2026-12-25 13:00', $two))->toBe('2026-12-26 08:00:00 +01:00')
        ->and(nmrNext(nmrChoices(from: '22:00', until: '09:30'), '2026-12-25 13:00', $two))->toBe('2026-12-26 09:30:00 +01:00')
        ->and(nmrNext(nmrChoices(), '2026-12-25 13:00', ['2026-12-25 12:30']))->toBe('2026-12-25 17:00:00 +01:00');
});

// The quiet hours

test('a slot inside the quiet hours moves to their end (#1393)', function () {
    expect(nmrNext(nmrChoices(rhythm: NMR_TWICE, from: '23:00', until: '09:15'), '2026-12-25 07:00'))->toBe('2026-12-25 09:15:00 +01:00')
        // 08:00 is over, its end is not
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE, from: '23:00', until: '09:15'), '2026-12-25 08:30'))->toBe('2026-12-25 09:15:00 +01:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE, from: '16:00', until: '19:00'), '2026-12-25 12:00'))->toBe('2026-12-25 19:00:00 +01:00')
        // The evening slot of the day before moved into this day
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE, from: '16:00', until: '07:00'), '2026-12-25 06:00'))->toBe('2026-12-25 07:00:00 +01:00')
        ->and(nmrNext(nmrChoices(from: '12:00', until: '14:00'), '2026-12-25 11:55'))->toBe('2026-12-25 14:00:00 +01:00');
});

test('the start is quiet, the end is not, and the same time twice means no quiet hours (#1393)', function () {
    expect(nmrNext(nmrChoices(), '2026-12-25 21:50'))->toBe('2026-12-26 08:00:00 +01:00')
        ->and(nmrNext(nmrChoices(), '2026-12-25 07:50'))->toBe('2026-12-25 08:00:00 +01:00')
        ->and(nmrNext(nmrChoices(from: '09:00', until: '09:00'), '2026-12-25 23:30'))->toBe('2026-12-25 23:40:00 +01:00')
        ->and(nmrNext(nmrChoices(from: '09:00', until: '09:00'), '2026-12-25 08:50'))->toBe('2026-12-25 09:00:00 +01:00');
});

// The pause

test('the end of a pause gives the first moment of the items that wait (#1393)', function () {
    expect(nmrNext(nmrChoices(pausedUntil: '2026-12-25 14:00'), '2026-12-25 10:00'))->toBe('2026-12-25 14:00:00 +01:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE, pausedUntil: '2026-12-25 14:00'), '2026-12-25 07:00'))->toBe('2026-12-25 17:00:00 +01:00')
        ->and(nmrNext(nmrChoices(pausedUntil: '2026-12-25 23:00'), '2026-12-25 10:00'))->toBe('2026-12-26 08:00:00 +01:00');
});

// The change of the clock

test('Brussels, 28 March 2027: the 10 minutes are real time, the slots and the quiet hours are wall time (#1393)', function () {
    $noQuiet = nmrChoices(from: '00:00', until: '00:00');

    // 01:55 plus 10 minutes: the clock goes from 02:00 to 03:00
    expect(nmrNext($noQuiet, '2027-03-28 01:55'))->toBe('2027-03-28 03:05:00 +02:00')
        ->and(nmrNext(nmrChoices(), '2027-03-27 21:55'))->toBe('2027-03-28 08:00:00 +02:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2027-03-27 12:00'))->toBe('2027-03-27 17:00:00 +01:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2027-03-27 18:00'))->toBe('2027-03-28 08:00:00 +02:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2027-03-28 12:00'))->toBe('2027-03-28 17:00:00 +02:00')
        // Quiet until 02:30, a time that this day does not have: until the change of the clock, as the check at the send says
        ->and(nmrNext(nmrChoices(until: '02:30'), '2027-03-28 01:00'))->toBe('2027-03-28 03:00:00 +02:00')
        ->and(nmrNext(nmrChoices(until: '02:30'), '2027-03-28 01:00', [], '2027-03-28 03:00'))->toBe('2027-03-28 03:00:00 +02:00')
        // The next quiet hours start inside the same hour: until the end of the day after
        ->and(nmrNext(nmrChoices(from: '02:45', until: '02:30'), '2027-03-28 01:00'))->toBe('2027-03-29 02:30:00 +02:00');
});

test('Brussels, 31 October 2027: an hour that exists twice (#1393)', function () {
    $noQuiet = nmrChoices(from: '00:00', until: '00:00');

    // 02:55 in summer time plus 10 minutes: 02:05 in winter time
    expect(nmrNext($noQuiet, '2027-10-31T02:55:00+02:00'))->toBe('2027-10-31 02:05:00 +01:00')
        ->and(nmrNext(nmrChoices(), '2027-10-30 21:55'))->toBe('2027-10-31 08:00:00 +01:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2027-10-30 12:00'))->toBe('2027-10-30 17:00:00 +02:00')
        ->and(nmrNext(nmrChoices(rhythm: NMR_TWICE), '2027-10-31 12:00'))->toBe('2027-10-31 17:00:00 +01:00')
        // Quiet until 02:30: the first 02:30 of the day, and for a moment of the second hour the second one
        ->and(nmrNext(nmrChoices(until: '02:30'), '2027-10-31 01:00'))->toBe('2027-10-31 02:30:00 +02:00')
        ->and(nmrNext(nmrChoices(until: '02:30'), '2027-10-31T02:00:20+01:00'))->toBe('2027-10-31 02:30:00 +01:00')
        // The same rule in a zone west of Greenwich
        ->and(nmrNext(nmrChoices('America/New_York', until: '01:30'), '2027-11-07 00:10'))->toBe('2027-11-07 01:30:00 -04:00');
});

test('a zone with half an hour, a change of 30 minutes, and a day without midnight (#1393)', function () {
    expect(nmrNext(nmrChoices('Asia/Kolkata'), '2026-12-25 21:55'))->toBe('2026-12-26 08:00:00 +05:30')
        ->and(nmrNext(nmrChoices('Asia/Kolkata'), '2026-12-25 10:00'))->toBe('2026-12-25 10:10:00 +05:30')
        // Lord Howe, 3 October 2027: 02:00 becomes 02:30
        ->and(nmrNext(nmrChoices('Australia/Lord_Howe', from: '00:00', until: '00:00'), '2027-10-03 01:55'))->toBe('2027-10-03 02:35:00 +11:00')
        ->and(nmrNext(nmrChoices('Australia/Lord_Howe'), '2027-10-02 23:00'))->toBe('2027-10-03 08:00:00 +11:00')
        ->and(nmrNext(nmrChoices('Australia/Lord_Howe', until: '02:15'), '2027-10-03 01:00'))->toBe('2027-10-03 02:30:00 +11:00')
        // Santiago, 5 September 2027: 00:00 becomes 01:00
        ->and(nmrNext(nmrChoices('America/Santiago'), '2027-09-04 22:30'))->toBe('2027-09-05 08:00:00 -03:00')
        ->and(nmrNext(nmrChoices('America/Santiago', until: '00:00'), '2027-09-04 22:30'))->toBe('2027-09-05 01:00:00 -03:00')
        ->and(nmrNext(nmrChoices('America/Santiago'), '2027-09-05 12:00', ['2027-09-05 08:00', '2027-09-05 11:00']))->toBe('2027-09-06 08:00:00 -03:00')
        ->and(nmrNext(nmrChoices('America/Santiago'), '2027-09-04 13:00', ['2027-09-04 08:00', '2027-09-04 12:00']))->toBe('2027-09-05 08:00:00 -03:00');
});

test('a change of the zone between two emails: the local day is the one of the zone of now (#1393)', function () {
    // 23:00 in Brussels is 11:00 of the day after in Auckland: the two emails of that Brussels day are another day there
    $sent = ['2026-12-25T09:00:00Z', '2026-12-25T10:00:00Z'];

    expect(nmrNext(nmrChoices(), '2026-12-25T15:00:00Z', $sent))->toBe('2026-12-26 08:00:00 +01:00')
        ->and(nmrNext(nmrChoices('Pacific/Auckland'), '2026-12-25T22:00:00Z', $sent))->toBe('2026-12-26 11:10:00 +13:00');
});

// The other notification email: the quiet hours only

test('outside the quiet hours a moment stays as it is, inside it moves to their end (#1393)', function () {
    $moment = CarbonImmutable::parse('2026-12-25T12:00:00Z');

    expect(NotificationMailRhythm::afterQuietHours($moment, nmrChoices())->equalTo($moment))->toBeTrue()
        ->and(NotificationMailRhythm::afterQuietHours(CarbonImmutable::parse('2026-12-25T21:00:00Z'), nmrChoices())->toIso8601ZuluString())->toBe('2026-12-26T07:00:00Z')
        // An end that the day does not have, inside the next quiet hours: never a moment that is quiet
        ->and(NotificationMailRhythm::afterQuietHours(CarbonImmutable::parse('2027-03-28T00:00:00Z'), nmrChoices(from: '02:45', until: '02:30'))->toIso8601ZuluString())->toBe('2027-03-29T00:30:00Z');
});

// The choices as one value

test('a group sends email when the member did not stop it, and "Never" stops the two groups of the rhythm only (#1393)', function () {
    $stopped = nmrChoices(stoppedGroups: [KnowiiNotificationEmailGroup::Events]);
    expect($stopped->allows(KnowiiNotificationEmailGroup::Events))->toBeFalse()
        ->and($stopped->allows(KnowiiNotificationEmailGroup::DirectMessages))->toBeTrue();

    $never = nmrChoices(rhythm: KnowiiNotificationEmailRhythm::Never);
    $allowed = array_filter(KnowiiNotificationEmailGroup::cases(), static fn (KnowiiNotificationEmailGroup $group): bool => $never->allows($group));
    expect(array_values($allowed))->toBe([KnowiiNotificationEmailGroup::ImportantNews, KnowiiNotificationEmailGroup::WeeklySummary, KnowiiNotificationEmailGroup::Events, KnowiiNotificationEmailGroup::MemberPlaces, KnowiiNotificationEmailGroup::Cohorts]);
});

test('a pause ends at its moment (#1393)', function () {
    $paused = nmrChoices(pausedUntil: '2026-12-25 14:00');

    expect($paused->isPausedAt(CarbonImmutable::parse('2026-12-25 13:59:59', 'Europe/Brussels')))->toBeTrue()
        ->and($paused->isPausedAt(CarbonImmutable::parse('2026-12-25 14:00', 'Europe/Brussels')))->toBeFalse()
        ->and(nmrChoices()->isPausedAt(CarbonImmutable::parse('2026-12-25')))->toBeFalse();
});
