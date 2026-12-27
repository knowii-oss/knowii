<?php

use App\Models\User;
use App\Support\AccessLength;
use Carbon\CarbonImmutable;

/*
 * The end of a day and of a number of days (#1452, ADR 0088): the last second of the last day, in a time zone, also on the
 * days when the clocks change.
 */

test('a day ends one second before the first moment of the next day', function (string $zone, string $day, string $end) {
    expect(AccessLength::endOfDay(CarbonImmutable::parse($day, $zone), $zone)->toIso8601ZuluString())->toBe($end);
})->with([
    'UTC' => ['UTC', '2027-01-28 00:00:00', '2027-01-28T23:59:59Z'],
    'the last second of the day is in it' => ['UTC', '2027-01-28 23:59:59', '2027-01-28T23:59:59Z'],
    'Brussels in winter' => ['Europe/Brussels', '2027-01-28 09:00:00', '2027-01-28T22:59:59Z'],
    'Brussels, the day of 23 hours' => ['Europe/Brussels', '2027-03-28 01:00:00', '2027-03-28T21:59:59Z'],
    'Brussels, the day of 25 hours' => ['Europe/Brussels', '2027-10-31 01:00:00', '2027-10-31T22:59:59Z'],
    // The clocks go back at 01:00 of 7 November: midnight comes twice, and the day of 6 November ends at the first one
    'Havana, before a midnight that comes twice' => ['America/Havana', '2027-11-06 09:00:00', '2027-11-07T03:59:59Z'],
    'Havana, the day of 25 hours' => ['America/Havana', '2027-11-07 09:00:00', '2027-11-08T04:59:59Z'],
    // The clocks go forward at midnight of 28 March: that day starts at 01:00
    'Beirut, before a midnight that does not come' => ['Asia/Beirut', '2027-03-27 09:00:00', '2027-03-27T21:59:59Z'],
    'Beirut, the day of 23 hours' => ['Asia/Beirut', '2027-03-28 09:00:00', '2027-03-28T20:59:59Z'],
    'Kolkata' => ['Asia/Kolkata', '2027-01-28 09:00:00', '2027-01-28T18:29:59Z'],
]);

test('a number of days ends at the end of the last day, in the time zone of the account', function (?string $zone, string $now, int $days, string $end) {
    $this->travelTo(CarbonImmutable::parse($now));
    $person = User::factory()->create();
    $person->forceFill(['time_zone' => $zone])->save();

    expect(AccessLength::endOf($days, $person)->toIso8601ZuluString())->toBe($end);
})->with([
    'no time zone' => [null, '2027-01-01T10:00:00Z', 30, '2027-01-31T23:59:59Z'],
    // It is 2 January there
    'the day of the account counts' => ['Pacific/Auckland', '2027-01-01T12:00:00Z', 1, '2027-01-03T10:59:59Z'],
    'over the end of summer time' => ['Europe/Brussels', '2027-10-30T10:00:00Z', 7, '2027-11-06T22:59:59Z'],
    'over the start of summer time' => ['Europe/Brussels', '2027-03-27T10:00:00Z', 1, '2027-03-28T21:59:59Z'],
    // 00:30 on a day of 25 hours: 24 hours later, it is the same day still
    'at the start of a day of 25 hours' => ['Europe/Brussels', '2027-10-30T22:30:00Z', 1, '2027-11-01T22:59:59Z'],
    // 23:30 before a day of 23 hours: 24 hours later, it is two days of the calendar later
    'late in the evening before a day of 23 hours' => ['Europe/Brussels', '2027-03-27T22:30:00Z', 1, '2027-03-28T21:59:59Z'],
    'a leap day' => ['UTC', '2028-02-28T10:00:00Z', 1, '2028-02-29T23:59:59Z'],
    'the longest length' => ['UTC', '2027-02-28T10:00:00Z', 365, '2028-02-28T23:59:59Z'],
]);
