<?php

namespace App\Support\Plans;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use App\Support\ByteSizes;
use App\Support\CommunityPlan;
use App\Support\CommunityUse;
use App\Support\Features;
use Closure;

/**
 * What a file of plans closes, and for which communities (#1910, ADR 0090): the list of `plans:check`. An operator reads it before the
 * instance reads the file, and writes to the owners that it names.
 *
 * Before the first plans it says what each shared community gets. Later it names the communities for which the new file closes
 * something that is open today. A community is at a number when it uses all of it, as the gates count (PlanGate, StorageUse). One that
 * is at the number of today already is not named for a lower one: nothing closes for it.
 *
 * It names a shared community by its short name and its cuid, so its text is for the terminal of an operator only: the health check
 * never prints it. It counts the personal communities and names none, because their short names can hold the name of a person.
 *
 * It asks the rule of the run itself (CommunityPlan), with the new file, and it writes nothing. Each table is read a fixed number of
 * times, however many communities there are.
 *
 * @phpstan-import-type PlansRow from PlansFile
 *
 * @phpstan-type Uses array{programs: array<int, int>, rooms: array<int, int>}
 * @phpstan-type Row array{community: Community, plan: Plan, isKept: bool, features: list<string>, numbers: list<string>}
 */
final class PlansPreview
{
    private const int MOST_NAMES = 50;

    private int $names = 0;

    /**
     * @param  Uses  $uses
     */
    private function __construct(private readonly bool $withAllNames, private readonly array $uses) {}

    /**
     * @param  PlansRow  $read  The new file
     * @return list<string>
     */
    public static function lines(array $read, bool $withAllNames): array
    {
        $preview = new self($withAllNames, CommunityPlan::usesOfEach());
        [$personal, $shared] = Community::query()->orderBy('slug')->get(['id', 'cuid', 'slug', 'visibility', 'join_policy', 'plan_key', 'kept_plan_key', 'plan_lost_on'])
            ->partition(static fn (Community $one): bool => $one->visibility === KnowiiCommunityVisibility::Personal)->map(static fn ($part): array => array_values($part->all()))->all();
        $isFirst = ! Features::exists(KnowiiFeature::Plans);
        $rows = $preview->rows($read, $shared, $isFirst);

        return [
            ...$isFirst ? $preview->firstList($read, $rows) : $preview->laterList($rows),
            ...$preview->ofPersonal($personal, Plan::of($read['plans'][0], 0), $isFirst),
        ];
    }

    /**
     * Each shared community with the plan that counts after the next run, and what this closes
     *
     * @param  PlansRow  $read
     * @param  list<Community>  $shared
     * @return list<Row>
     */
    private function rows(array $read, array $shared, bool $isFirst): array
    {
        $after = Plans::during($read, fn (): array => CommunityPlan::afterTheNextRun($shared, $this->uses));
        $use = CommunityUse::ofEach();
        $rows = [];
        foreach ($shared as $community) {
            $plan = $after[$community->id]['plan'];
            $now = $isFirst ? Plan::everything() : CommunityPlan::current($community);
            $rows[] = ['community' => $community, ...$after[$community->id], 'features' => $this->featuresClosed($community, $now, $plan), 'numbers' => self::numbersClosed($use[$community->id] ?? [], $now, $plan)];
        }

        return $rows;
    }

    /**
     * What the community uses, has today and does not have after the run
     *
     * @return list<string>
     */
    private function featuresClosed(Community $community, Plan $now, Plan $next): array
    {
        $closed = [];
        if ($now->private && ! $next->private && ($community->visibility === KnowiiCommunityVisibility::Private || ! $community->isOpen())) {
            $closed[] = $community->visibility === KnowiiCommunityVisibility::Private ? 'private' : 'by invitation';
        }
        $loses = static fn (KnowiiFeature $feature): bool => Features::exists($feature) && $now->has($feature) && ! $next->has($feature);
        $programs = $this->uses['programs'][$community->id] ?? 0;
        if ($programs > 0 && $loses(KnowiiFeature::Programs)) {
            $closed[] = self::count($programs, 'program', 'programs');
        }
        $rooms = $this->uses['rooms'][$community->id] ?? 0;
        if ($rooms > 0 && $loses(KnowiiFeature::Rooms)) {
            $closed[] = self::count($rooms, 'coming live room', 'coming live rooms').', which will not open';
        }

        return $closed;
    }

    /**
     * The numbers that are lower than today, that the community has reached, and that leave it a place today.
     *
     * A plan can have no place at all for something. Who has none of it is not named, or the list would hold every community.
     *
     * @param  array<string, int>  $use
     * @return list<string>
     */
    private static function numbersClosed(array $use, Plan $now, Plan $next): array
    {
        $closed = [];
        foreach (KnowiiLimit::cases() as $limit) {
            [$before, $most, $used] = [Features::limitOfPlan($now, $limit), Features::limitOfPlan($next, $limit), $use[$limit->value] ?? 0];
            if ($most === null || ($before !== null && ($most >= $before || $used >= $before)) || $used < max($most, 1)) {
                continue;
            }
            $closed[] = match ($limit) {
                KnowiiLimit::Members => "{$used} of {$most} members",
                KnowiiLimit::Team => "{$used} of {$most} admins and moderators",
                KnowiiLimit::Spaces => "{$used} of {$most} spaces",
                KnowiiLimit::Storage => ByteSizes::inWords($used).' of '.ByteSizes::limitInWords($most),
            };
        }

        return $closed;
    }

    /**
     * Before the first plans: every shared community is in one line of this list
     *
     * @param  PlansRow  $read
     * @param  list<Row>  $rows
     * @return list<string>
     */
    private function firstList(array $read, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $width = strlen((string) count($rows)) + 2;
        $line = static fn (int $communities, string $one, string $many): string => str_pad((string) $communities, $width, ' ', STR_PAD_LEFT).' '.($communities === 1 ? $one : $many);
        $of = static fn (string $plan, bool $isKept): array => array_values(array_filter($rows, static fn (array $row): bool => $row['plan']->key === $plan && $row['isKept'] === $isKept));

        $lines = [(Features::isSwitchedOff(KnowiiFeature::Plans) ? 'With this file and with the plans on, of ' : 'This instance has no plans now. With this file, of ').self::count(count($rows), 'shared community', 'shared communities').':'];
        $exempt = count($of(PlansFile::EVERYTHING, false));
        if ($exempt > 0) {
            $lines[] = $line($exempt, 'is exempt: it has everything.', 'are exempt: they have everything.');
        }
        $everything = $of(PlansFile::EVERYTHING, true);
        if ($everything !== []) {
            // Who was exempt before can use nothing of a plan today
            $uses = $this->usesOf($everything);
            $lines[] = $line(count($everything), 'keeps', 'keep').' everything, without a limit of a plan, until the end of a plan is built.'
                .($uses === '' ? '' : (count($everything) === 1 ? ' What it uses of a plan: ' : ' What they use of a plan: ').$uses.'.');
        }
        // Who had a plan before gets nothing for what it uses, so the file closes it. An operator helps these with a plan by hand.
        // So they come first, for every plan: with many names, the last ones are not shown
        $keys = array_column($read['plans'], 'key');
        foreach ($keys as $key) {
            $more = array_values(array_filter([...$of($key, false), ...$of($key, true)], static fn (array $row): bool => $row['features'] !== []));
            if ($more !== []) {
                $lines[] = $line(count($more), 'had a plan before, and uses', 'had a plan before, and use')." something that \"{$key}\" does not give. ".(count($more) === 1 ? 'It keeps it, and gets nothing new of it.' : 'They keep it, and get nothing new of it.');
                array_push($lines, ...$this->names($more, $width));
            }
        }
        foreach ($keys as $key) {
            foreach ([false, true] as $isKept) {
                $others = array_values(array_filter($of($key, $isKept), static fn (array $row): bool => $row['features'] === []));
                if ($others !== []) {
                    $full = array_values(array_filter($others, static fn (array $row): bool => $row['numbers'] !== []));
                    $lines[] = $line(count($others), $isKept ? 'keeps' : 'gets', $isKept ? 'keep' : 'get')." the plan \"{$key}\"".($isKept ? ' from before' : '').'.'.self::atANumber(count($full), count($others));
                    array_push($lines, ...$this->names($full, $width));
                }
            }
        }

        return $lines;
    }

    /**
     * With plans already: only the communities for which the new file closes something
     *
     * @param  list<Row>  $rows
     * @return list<string>
     */
    private function laterList(array $rows): array
    {
        $closed = array_values(array_filter($rows, static fn (array $row): bool => $row['features'] !== [] || $row['numbers'] !== []));

        return $closed === [] ? ($rows === [] ? [] : ['This file closes nothing that a shared community uses today.']) : [
            'This file closes something for '.self::count(count($closed), 'shared community. It keeps what it has, and gets nothing new of it:', 'shared communities. They keep what they have, and get nothing new of it:'),
            ...$this->names($closed, 0, withPlan: true),
        ];
    }

    /**
     * A personal community has the features of the first plan. It has no programs, so a live room is all that it can lose
     *
     * @param  list<Community>  $personal
     * @return list<string>
     */
    private function ofPersonal(array $personal, Plan $first, bool $isFirst): array
    {
        $had = Features::exists(KnowiiFeature::Rooms) && ($isFirst || Plans::first()->has(KnowiiFeature::Rooms));
        if ($personal === [] || ! $had || $first->has(KnowiiFeature::Rooms)) {
            return [];
        }
        $coming = count(array_filter($personal, fn (Community $one): bool => isset($this->uses['rooms'][$one->id])));
        $all = self::count(count($personal), 'personal community can have no new live room.', 'personal communities can have no new live room.');

        return match (true) {
            $coming === 0 => $isFirst ? [$all] : [],
            $isFirst => [$all.' '.(count($personal) === 1 ? 'It has' : self::count($coming, 'of them has', 'of them have')).' a coming event in one: '.($coming === 1 ? 'this room' : 'these rooms').' will not open.'],
            default => [self::count($coming, 'personal community has a coming event in a live room. This room', 'personal communities have a coming event in a live room. These rooms').' will not open.'],
        };
    }

    /**
     * @param  list<Row>  $rows
     */
    private function usesOf(array $rows): string
    {
        $communities = array_column($rows, 'community');
        $number = /** @param Closure(Community): bool $has */ static fn (Closure $has): int => count(array_filter($communities, $has));
        $said = [
            [$number(static fn (Community $one): bool => $one->visibility === KnowiiCommunityVisibility::Private), 'is private', 'are private'],
            [$number(static fn (Community $one): bool => ! $one->isOpen()), 'is by invitation', 'are by invitation'],
            [$number(fn (Community $one): bool => isset($this->uses['programs'][$one->id])), 'has a program', 'have a program'],
            [$number(fn (Community $one): bool => isset($this->uses['rooms'][$one->id])), 'has a coming live room', 'have a coming live room'],
        ];

        return implode(', ', array_map(static fn (array $one): string => self::count(...$one), array_filter($said, static fn (array $one): bool => $one[0] > 0)));
    }

    /**
     * A line for each community, up to the most that a person reads in a terminal
     *
     * @param  list<Row>  $rows
     * @return list<string>
     */
    private function names(array $rows, int $width, bool $withPlan = false): array
    {
        $space = str_repeat(' ', $width + 4);
        $shown = $this->withAllNames ? $rows : array_slice($rows, 0, max(0, self::MOST_NAMES - $this->names));
        $this->names += count($shown);
        $lines = array_map(static fn (array $row): string => "{$space}{$row['community']->slug} ({$row['community']->cuid})".($withPlan ? ", plan \"{$row['plan']->key}\"" : '').': '.implode(', ', [...$row['features'], ...$row['numbers']]), $shown);
        $others = count($rows) - count($shown);

        return $others === 0 ? $lines : [...$lines, $space.self::count($others, $shown === [] ? 'name is' : 'more name is', $shown === [] ? 'names are' : 'more names are').' not shown. With --all, the check prints every name.'];
    }

    /**
     * WARNING: a community that is full today already is not in this number, so the words are about what the file changes
     */
    private static function atANumber(int $full, int $all): string
    {
        return match (true) {
            $full === 0 => '',
            $all === 1 => ' It reaches a number with this file: it keeps what it has, and gets nothing new of it.',
            $full === 1 => ' 1 of these reaches a number with this file: it keeps what it has, and gets nothing new of it.',
            default => " {$full} of these reach a number with this file: they keep what they have, and get nothing new of it.",
        };
    }

    private static function count(int $number, string $one, string $many): string
    {
        return $number.' '.($number === 1 ? $one : $many);
    }
}
