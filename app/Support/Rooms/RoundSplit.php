<?php

namespace App\Support\Rooms;

use Random\Randomizer;

/**
 * Who goes in which small group (#2048, ADR 0106). The sizes differ by one at most, and nobody is alone. It avoids repeats: people who were in a
 * group together come together again only when it cannot be otherwise. It is no schedule in which everybody meets everybody: each person of a
 * session has somebody whom they do not meet, also after many rounds, and from six people on often two: a second one only when it costs no
 * repeat. Pairs: for two people, in both orders, a number.
 *
 * @phpstan-type Pairs array<int, array<int, int>>
 */
final readonly class RoundSplit
{
    /** What it costs that two people are in one group: each one more than all the next ones together */
    private const int TOGETHER = -1000 * self::NEVER;

    private const int NEVER = 1_000_000_000;

    private const int APART = 1_000_000;

    /** How many starts a small session gets. A large one gets fewer, and has more ways to a good split */
    private const int STARTS = 240;

    /** In a smaller session, two strangers for each person leave too few others */
    private const int TWO_STRANGERS_FROM = 6;

    /**
     * @param  list<int>  $people
     * @param  Pairs  $met  How often two people were in a group together in this session
     * @param  Pairs  $apart  Who stays apart when it can be
     * @param  array{int, int}|null  $together  Who stays together, whatever the other lists say
     * @param  string  $seed  The same for each round of a session
     */
    public function __construct(private array $people, private array $met, private array $apart, private ?array $together, private string $seed, private Randomizer $random = new Randomizer) {}

    /** How many groups these people make: two at least, and never one with a person alone */
    public static function countFor(int $people, ?int $size, ?int $groups, int $most): int
    {
        return min($most, max(2, $groups ?? (int) ceil($people / max(1, $size ?? 1))), intdiv($people, 2));
    }

    /** @return list<list<int>> As many as asked for, the larger ones first */
    public function into(int $count): array
    {
        $strangers = count($this->people) < self::TWO_STRANGERS_FROM ? 1 : 2;
        [$groups, $isPerfect] = $this->best($count, $strangers);
        if ($isPerfect || $strangers === 1) {
            return $groups;
        }
        [$others, $isPerfect] = $this->best($count, 1);

        return $isPerfect ? $others : $groups;
    }

    /** @return array{list<list<int>>, bool} And whether nobody in them was together before */
    private function best(int $count, int $strangers): array
    {
        $costs = $this->costs($strangers);
        $perfect = $this->together === null ? 0 : self::TOGETHER;
        $best = [];
        $least = PHP_INT_MAX;
        for ($try = 0; $least > $perfect && ($try < 2 || $try < intdiv(self::STARTS, count($this->people))); $try++) {
            [$groups, $cost] = self::better($this->start($count), $costs);
            if ($cost < $least) {
                [$best, $least] = [$groups, $cost];
            }
        }

        return [$best, $least <= $perfect];
    }

    /** @return Pairs */
    private function costs(int $strangers): array
    {
        $costs = array_map(static fn (array $others): array => array_map(static fn (int $times): int => $times ** 2, $others), $this->met);
        foreach ($this->strangers($strangers) as [$a, $b]) {
            $costs[$a][$b] = $costs[$b][$a] = self::APART + ($costs[$a][$b] ?? 0);
        }
        foreach ($this->apart as $a => $others) {
            $costs[$a] = array_map(static fn (): int => self::NEVER, $others) + ($costs[$a] ?? []);
        }
        foreach ($this->together === null ? [] : [$this->together] as [$a, $b]) {
            $costs[$a][$b] = $costs[$b][$a] = self::TOGETHER;
        }

        return $costs;
    }

    /**
     * For each person so many others whom they do not meet in this session: first a pair that is apart already, then one that did not meet
     * yet, in an order that is the same in each round
     *
     * @return list<array{int, int}>
     */
    private function strangers(int $most): array
    {
        $pairs = [];
        foreach ($this->people as $at => $a) {
            foreach (array_slice($this->people, $at + 1) as $b) {
                $pairs[] = [isset($this->apart[$a][$b]) ? 0 : 1, $this->met[$a][$b] ?? 0, hash_hmac('sha256', min($a, $b).':'.max($a, $b), $this->seed), $a, $b];
            }
        }
        sort($pairs);
        $has = array_fill_keys($this->people, 0);
        $strangers = [];
        foreach (range(1, $most) as $wanted) {
            // Two people who have too few yet, then the one who is left over
            foreach ([2, 1] as $without) {
                foreach ($pairs as [, , , $a, $b]) {
                    if (! isset($strangers["{$a}:{$b}"]) && (int) ($has[$a] < $wanted) + (int) ($has[$b] < $wanted) >= $without) {
                        $has[$a]++;
                        $has[$b]++;
                        $strangers["{$a}:{$b}"] = [$a, $b];
                    }
                }
            }
        }

        return array_values($strangers);
    }

    /** @return list<list<int>> */
    private function start(int $count): array
    {
        $people = [...$this->together ?? [], ...array_diff($this->random->shuffleArray($this->people), $this->together ?? [])];
        $groups = [];
        for ($left = $count; $left > 0; $left--) {
            $groups[] = array_splice($people, 0, (int) ceil(count($people) / $left));
        }

        return $groups;
    }

    /**
     * Two people change their places as long as it makes the whole better
     *
     * @param  array<int, array<int, int>>  $groups
     * @param  Pairs  $costs
     * @return array{list<list<int>>, int} And what it costs
     */
    private static function better(array $groups, array $costs): array
    {
        $with = static function (int $person, array $group, int $without) use ($costs): int {
            /** @var array<int, int> $group */
            return array_sum(array_map(static fn (int $one): int => $one === $without ? 0 : $costs[$person][$one] ?? 0, $group));
        };
        do {
            $isBetter = false;
            for ($g = 0; $g < count($groups); $g++) {
                for ($h = $g + 1; $h < count($groups); $h++) {
                    for ($i = 0; $i < count($groups[$g]); $i++) {
                        for ($j = 0; $j < count($groups[$h]); $j++) {
                            [$a, $b] = [$groups[$g][$i], $groups[$h][$j]];
                            if ($with($a, $groups[$h], $b) + $with($b, $groups[$g], $a) < $with($a, $groups[$g], $a) + $with($b, $groups[$h], $b)) {
                                [$groups[$g][$i], $groups[$h][$j]] = [$b, $a];
                                $isBetter = true;
                            }
                        }
                    }
                }
            }
        } while ($isBetter);
        $cost = array_sum(array_map(static fn (array $group): int => array_sum(array_map(static fn (int $one): int => $with($one, $group, $one), $group)), $groups));

        return [array_values(array_map(array_values(...), $groups)), intdiv($cost, 2)];
    }
}
