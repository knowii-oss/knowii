<?php

namespace App\Support\Plans;

use App\Models\Community;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * What an operator wants to know about a file of plans that is right (#1910, ADR 0090), for `plans:check`: what changes for the
 * communities when the instance starts with it. A text names a community of the file by its cuid only.
 *
 * @phpstan-import-type PlansRow from PlansFile
 * @phpstan-import-type ExemptRow from PlansFile
 */
final class PlansCheck
{
    /**
     * An exemption whose last day is nearer than this is a warning: the owner needs the time to choose
     */
    private const int EXEMPTION_ENDS_SOON_DAYS = 30;

    /**
     * @param  PlansRow  $read
     * @return list<string>
     */
    public static function warnings(array $read): array
    {
        return [...self::ofExemptions($read['exempt']), ...self::ofPlans(array_map(Plan::of(...), $read['plans'], array_keys($read['plans'])))];
    }

    /**
     * @param  list<ExemptRow>  $rows
     * @return list<string>
     */
    private static function ofExemptions(array $rows): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $warnings = [];
        foreach ($rows as $index => $row) {
            $days = $row['until'] === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($row['until'], 'UTC'));
            if ($days !== null && $days < 0) {
                $warnings[] = "exempt[{$index}]: its last day is over, so it gives nothing";
            } elseif ($days !== null && $days < self::EXEMPTION_ENDS_SOON_DAYS) {
                $warnings[] = "exempt[{$index}]: its last day is in less than ".self::EXEMPTION_ENDS_SOON_DAYS.' days. Does the owner know?';
            }
        }

        $cuids = array_column($rows, 'community');
        try {
            /** @var list<string> $known */
            $known = $cuids === [] ? [] : Community::query()->whereIn('cuid', $cuids)->pluck('cuid')->all();
        } catch (QueryException) {
            return [...$warnings, 'exempt: the communities were not compared, because the database does not answer'];
        }
        foreach (array_diff($cuids, $known) as $index => $cuid) {
            $warnings[] = "exempt[{$index}]: this instance has no community {$cuid}";
        }

        return $warnings;
    }

    /**
     * What a plan of now does not have any more
     *
     * @param  list<Plan>  $plans
     * @return list<string>
     */
    private static function ofPlans(array $plans): array
    {
        $warnings = [];
        foreach (Plans::all() as $now) {
            $next = array_find($plans, static fn (Plan $plan): bool => $plan->key === $now->key);
            if ($next === null) {
                $warnings[] = "The plan \"{$now->key}\" of this instance is not in the file";

                continue;
            }
            $lost = [...array_diff($now->features, $next->features), ...$now->private && ! $next->private ? ['private'] : []];
            if ($lost !== []) {
                $warnings[] = "The plan \"{$now->key}\" loses: ".implode(', ', $lost).'. Its communities can make nothing new with it from the next start';
            }
        }

        return $warnings;
    }
}
