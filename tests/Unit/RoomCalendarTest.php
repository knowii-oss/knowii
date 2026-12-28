<?php

use App\Support\Rooms\RoomCalendar;
use App\Support\Rooms\RoomSlot;
use Carbon\CarbonImmutable;

/*
 * When the live rooms are free (#1932, ADR 0092, point 8). All moments are on 10 and 11 November 2026, in UTC
 */

function roomMoment(string $time): CarbonImmutable
{
    return CarbonImmutable::parse((str_contains($time, ' ') ? '2026-11-' : '2026-11-10 ').$time, 'UTC');
}

/**
 * The slot of an event: "17:00-18:00" keeps the rooms from 16:50 to 18:10
 */
function roomEventSlot(string $event): RoomSlot
{
    return RoomSlot::around(...array_map(roomMoment(...), explode('-', $event)));
}

function roomCalendar(int $most, string ...$events): RoomCalendar
{
    return new RoomCalendar(array_map(roomEventSlot(...), array_values($events)), $most);
}

test('an event keeps the rooms from ten minutes before its start to ten minutes after its end', function () {
    $slot = roomEventSlot('17:00-18:00');

    expect($slot->start->format('H:i'))->toBe('16:50')->and($slot->end->format('H:i'))->toBe('18:10')->and($slot->minutes())->toBe(80)
        ->and($slot->holds(roomMoment('16:49:59')))->toBeFalse()
        ->and($slot->holds(roomMoment('16:50')))->toBeTrue()
        ->and($slot->holds(roomMoment('18:09:59')))->toBeTrue()
        ->and($slot->holds(roomMoment('18:10')))->toBeFalse()
        ->and(roomEventSlot('17:10-17:50')->isWithin($slot))->toBeTrue()
        ->and($slot->isWithin($slot))->toBeTrue()
        ->and(roomEventSlot('16:59-17:50')->isWithin($slot))->toBeFalse()
        ->and(roomEventSlot('17:10-18:01')->isWithin($slot))->toBeFalse();
});

test('a slot is free when fewer others than the setting are there at each minute of it', function (int $most, array $events, string $wished, bool $isFree) {
    expect(roomCalendar($most, ...$events)->isFree(roomEventSlot($wished)))->toBe($isFree);
})->with([
    'nothing is booked' => [1, [], '17:00-18:00', true],
    'it ends where the other one starts' => [1, ['17:00-18:00'], '16:00-16:40', true],
    'one minute more' => [1, ['17:00-18:00'], '16:00-16:41', false],
    'it starts at the end of the event' => [1, ['17:00-18:00'], '18:00-19:00', false],
    'it starts where the other slot ends' => [1, ['17:00-18:00'], '18:20-19:00', true],
    'one minute earlier' => [1, ['17:00-18:00'], '18:19-19:00', false],
    'it is around the other one' => [1, ['17:00-18:00'], '15:00-20:00', false],
    'it is inside the other one' => [1, ['17:00-18:00'], '17:15-17:30', false],
    'a second one of two' => [2, ['17:00-18:00'], '17:15-17:30', true],
    'a third one of two' => [2, ['17:00-18:00', '17:00-18:00'], '17:15-17:30', false],
    'three that overlap only two by two' => [2, ['17:00-18:00', '18:30-19:00'], '17:30-18:40', true],
    'three that meet at one minute' => [2, ['17:00-18:00', '18:19-19:00'], '17:30-18:40', false],
    'the end of one is the start of the next' => [2, ['17:00-18:00', '17:30-18:00', '18:20-19:00', '18:20-19:00'], '18:20-18:30', false],
]);

test('the first moment when the rooms are full', function (int $most, array $events, string $from, ?string $expected) {
    expect(roomCalendar($most, ...$events)->fullFrom(roomMoment($from))?->format('H:i'))->toBe($expected);
})->with([
    'nothing is booked' => [1, [], '17:00', null],
    'later' => [1, ['18:30-19:00'], '18:10', '18:20'],
    'now' => [1, ['18:30-19:00'], '18:40', '18:40'],
    'over' => [1, ['18:30-19:00'], '19:10', null],
    'one of two' => [2, ['18:30-19:00'], '18:10', null],
    'two of two, for the part that both have' => [2, ['18:30-19:30', '19:00-20:00'], '18:10', '18:50'],
    'one after the other without a pause' => [1, ['18:30-19:00', '19:20-20:00'], '18:40', '18:40'],
]);

test('the next start is on a quarter of an hour, and the whole event fits', function (int $most, array $events, string $from, int $minutes, string $now, ?string $expected) {
    $start = roomCalendar($most, ...$events)->nextStart($minutes * 60, roomMoment($from), roomMoment('11 23:00'), roomMoment($now));

    expect($start?->format('d H:i'))->toBe($expected);
})->with([
    'after the slot' => [1, ['17:00-18:00'], '17:30', 60, '09:00', '10 18:30'],
    'the gap is too short' => [1, ['17:00-18:00', '19:00-20:00'], '17:30', 60, '09:00', '10 20:30'],
    'the gap fits a short one' => [1, ['17:00-18:00', '19:15-20:00'], '17:30', 15, '09:00', '10 18:30'],
    'over midnight' => [1, ['23:00-11 00:30'], '23:00', 60, '09:00', '11 01:00'],
    'an event that starts now' => [1, [], '09:07', 60, '09:07', '10 09:15'],
    'what is before now needs no room' => [1, ['08:00-08:58'], '09:07', 60, '09:08', '10 09:15'],
    'never' => [1, ['17:00-11 23:30'], '17:30', 60, '09:00', null],
]);

test('from when on the rooms are free until a moment', function (array $events, string $from, string $expected) {
    expect(roomCalendar(1, ...$events)->freeUntil(roomMoment('16:50'), roomMoment($from))->format('H:i'))->toBe($expected);
})->with([
    'now' => [[], '16:07', '16:07'],
    'after another event' => [['15:20-16:20'], '16:00', '16:30'],
    'on a quarter of an hour' => [['15:20-16:12'], '16:00', '16:30'],
    'after the last of two' => [['15:00-15:55', '16:20-16:21'], '16:00', '16:45'],
    'never before' => [['15:20-16:40'], '16:00', '16:50'],
    'the quarter would be too late' => [['15:20-16:37'], '16:00', '16:50'],
]);

test('the first moment when the rooms are free for some minutes', function (array $events, string $from, ?string $expected) {
    expect(roomCalendar(1, ...$events)->freeFor(15, roomMoment($from), roomMoment('20:00'))?->format('H:i'))->toBe($expected);
})->with([
    'now' => [[], '19:07', '19:07'],
    'after another event' => [['18:30-19:30'], '19:00', '19:45'],
    'the pause is too short' => [['18:30-19:00', '19:24-19:30'], '19:00', '19:45'],
    'after the last moment' => [['18:30-19:51'], '19:00', null],
]);
