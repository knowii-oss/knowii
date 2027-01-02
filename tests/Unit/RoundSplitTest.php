<?php

use App\Support\Rooms\RoundSplit;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The rounds of small groups of one session (#2048), each of them with what the rounds before it say
 *
 * @param  array<int, array<int, int>>  $apart
 * @param  array{int, int}|null  $together
 * @return array{list<list<list<int>>>, array<int, array<int, int>>} The groups of each round, and how often two people met
 */
function splitRounds(int $people, int $size, int $rounds, array $apart = [], ?array $together = null, int $session = 1): array
{
    $ids = range(1, $people);
    $met = $all = [];
    foreach (range(1, $rounds) as $round) {
        $all[] = $groups = new RoundSplit($ids, $met, $apart, $together, "session {$session}", new Randomizer(new Mt19937($session * 1000 + $round)))->into(RoundSplit::countFor($people, $size, null, 10));
        foreach (array_merge(...array_map(static fn (array $group): array => collect($group)->crossJoin($group)->all(), $groups)) as [$a, $b]) {
            $met[$a][$b] = ($met[$a][$b] ?? 0) + ($a === $b ? 0 : 1);
        }
    }

    return [$all, $met];
}

test('there are two groups at least, nobody is alone, and the sizes differ by one at most', function () {
    expect(array_map(static fn (array $of): int => RoundSplit::countFor(...$of), [[4, 4, null, 10], [5, 2, null, 10], [30, 4, null, 10], [30, 2, null, 10], [5, null, 5, 10], [100, 8, null, 10], [12, null, 3, 10]]))->toBe([2, 2, 8, 10, 2, 10, 3]);
    foreach (range(4, 40) as $people) {
        foreach ([2, 3, 4, 8] as $size) {
            [[$groups]] = splitRounds($people, $size, 1);
            $sizes = array_map(count(...), $groups);
            $everybody = array_merge(...$groups);
            sort($everybody);
            expect($everybody)->toBe(range(1, $people))->and(min($sizes))->toBeGreaterThan(1)->and(max($sizes) - min($sizes))->toBeLessThan(2);
        }
    }
});

test('people who were in a group together are not again while it can be otherwise', function (int $people, int $size, int $rounds) {
    foreach (range(1, 10) as $session) {
        [, $met] = splitRounds($people, $size, $rounds, session: $session);
        expect(max(array_map(max(...), $met)))->toBe(1);
    }
})->with([[8, 2, 4], [10, 2, 6], [12, 3, 3], [20, 4, 3], [30, 3, 8], [30, 5, 3]]);

test('it is no schedule in which everybody meets everybody: each person has somebody whom they do not meet', function (int $people, int $size) {
    foreach (range(1, 5) as $session) {
        [, $met] = splitRounds($people, $size, 3 * $people, session: $session);
        foreach (range(1, $people) as $person) {
            expect(count(array_filter($met[$person])))->toBeLessThan($people - 1);
        }
    }
})->with([[6, 2], [7, 2], [8, 2], [9, 3], [12, 3], [16, 4]]);

test('in groups of three and more, most people have two whom they do not meet, also when many had to meet again', function (int $people, int $size) {
    foreach (range(1, 3) as $session) {
        [, $met] = splitRounds($people, $size, 12, session: $session);
        $strangers = array_map(static fn (array $others): int => $people - 1 - count(array_filter($others)), $met);
        expect(max(array_map(max(...), $met)))->toBeGreaterThan(1)->and(min($strangers))->toBeGreaterThan(0)
            ->and(count(array_filter($strangers, static fn (int $of): bool => $of > 1)) * 3)->toBeGreaterThan($people * 2);
    }
})->with([[12, 3], [20, 4]]);

test('a second person whom nobody meets is no reason to meet somebody again', function () {
    foreach (range(1, 10) as $session) {
        [, $met] = splitRounds(8, 2, 6, session: $session);
        $repeats[] = array_sum(array_map(static fn (array $others): int => array_sum($others) - count(array_filter($others)), $met));
    }
    // Six rounds of pairs leave one of the seven others: most sessions need no repeat at all
    expect(count(array_filter($repeats)))->toBeLessThan(3);
});

test('four people in pairs are with two others in turn', function () {
    foreach (range(1, 5) as $session) {
        [, $met] = splitRounds(4, 2, 10, session: $session);
        foreach ($met as $others) {
            expect(array_values(array_filter($others)))->toBe([5, 5]);
        }
    }
});

test('two people stay apart in 200 splits when the sizes allow it, and two stay together in each one', function (int $people, int $size) {
    foreach (range(1, 200) as $session) {
        [[$groups]] = splitRounds($people, $size, 1, [1 => [2 => 1], 2 => [1 => 1]], [3, 4], $session);
        foreach ($groups as $group) {
            expect(array_diff([1, 2], $group))->not->toBe([])->and(count(array_intersect([3, 4], $group)))->not->toBe(1);
        }
    }
    // The wish of the host decides
    [[$groups]] = splitRounds($people, $size, 1, [1 => [2 => 1], 2 => [1 => 1]], [1, 2]);
    expect(array_filter($groups, static fn (array $group): bool => array_diff([1, 2], $group) === []))->toHaveCount(1);
})->with([[6, 3], [7, 2], [12, 4]]);
