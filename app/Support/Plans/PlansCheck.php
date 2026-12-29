<?php

namespace App\Support\Plans;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiLimit;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Support\ByteSizes;
use App\Support\CommunityPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * The file of the plans beside the communities of the instance (#1910, ADR 0090): which plan is missing (`plans:settle` stops the
 * start for it), what a new file changes (`plans:check`), and the check `plans` of `app:health`. A text names a community by its
 * cuid only. The list of `plans:check` with short names is the work of PlansPreview.
 *
 * @phpstan-import-type PlansRow from PlansFile
 * @phpstan-import-type ExemptRow from PlansFile
 */
final class PlansCheck
{
    public const string NOT_COMPARED = 'The communities were not compared with the file, because the database does not answer';

    /**
     * An exemption whose last day is nearer than this is a warning: the owner needs the time to choose
     */
    private const int EXEMPTION_ENDS_SOON_DAYS = 30;

    private const string CACHE_KEY = 'plans:last-run-ended-at';

    /**
     * `plans:settle` runs each night. The check waits a little longer than a day for it
     */
    private const int LATEST_RUN_HOURS = 26;

    private const int RUN_KEPT_SECONDS = 604800;

    /**
     * A problem for each plan that communities need and that is not in the list
     *
     * @param  list<string>  $keys  The keys of the plans
     * @return list<string>
     */
    public static function missing(array $keys): array
    {
        $problems = [];
        foreach (array_diff_key(CommunityPlan::keysInUse(), array_flip([...$keys, PlansFile::EVERYTHING])) as $key => $communities) {
            $problems[] = "The plan \"{$key}\" is not there, and ".self::have($communities).' it. Put it back: a plan without prices is not for sale, and a community keeps its plan also after the end of it';
        }

        return $problems;
    }

    /**
     * No act while the file of the instance does not have a plan that communities need: nobody could say what counts after it
     *
     * @throws BusinessException
     */
    public static function refuseWhenMissing(): void
    {
        $missing = self::missing(self::keysOf(Plans::all()));
        if ($missing !== []) {
            throw new BusinessException($missing[0]);
        }
    }

    /**
     * What the operator wants to know about a file that is right
     *
     * @param  PlansRow  $read
     * @param  bool  $withPlans  Whether to compare it with the plans of now. Not while the plans are off: no community has one then
     * @return list<string>
     */
    public static function warnings(array $read, bool $withPlans): array
    {
        $warnings = self::ofLastDays($read['exempt']);
        try {
            // An exemption with a wrong id gives nobody anything, and the list of the communities would not say why
            return [...$warnings, ...self::ofCommunities(array_column($read['exempt'], 'community')), ...$withPlans ? self::ofPlans(array_map(Plan::of(...), $read['plans'], array_keys($read['plans']))) : []];
        } catch (QueryException) {
            return [...$warnings, self::NOT_COMPARED];
        }
    }

    /**
     * The end of a run of `plans:settle`, for the check of the health
     */
    public static function recordRun(): void
    {
        Cache::put(self::CACHE_KEY, CarbonImmutable::now()->getTimestamp(), self::RUN_KEPT_SECONDS);
    }

    /**
     * The check `plans` of `app:health`: the first problem, or null
     */
    public static function problem(): ?string
    {
        $missing = self::missing(self::keysOf(Plans::all()));
        if ($missing !== []) {
            return $missing[0];
        }
        $last = Cache::get(self::CACHE_KEY);
        // A cache store can give a number back as text
        if (! is_numeric($last) || CarbonImmutable::createFromTimestampUTC((int) $last)->isBefore(CarbonImmutable::now()->subHours(self::LATEST_RUN_HOURS))) {
            return 'plans:settle did not end for '.self::LATEST_RUN_HOURS.' hours, so a plan whose last day is over still runs. Run it by hand, and look at the scheduler';
        }

        return null;
    }

    /**
     * @param  list<Plan>  $plans
     * @return list<string>
     */
    public static function keysOf(array $plans): array
    {
        return array_map(static fn (Plan $plan): string => $plan->key, $plans);
    }

    /**
     * @param  list<ExemptRow>  $rows
     * @return list<string>
     */
    private static function ofLastDays(array $rows): array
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

        return $warnings;
    }

    /**
     * @param  list<string>  $cuids
     * @return list<string>
     */
    private static function ofCommunities(array $cuids): array
    {
        $known = $cuids === [] ? [] : Community::query()->whereIn('cuid', $cuids)->get(['cuid', 'visibility'])->keyBy('cuid')->all();
        $warnings = [];
        foreach ($cuids as $index => $cuid) {
            if (! isset($known[$cuid])) {
                $warnings[] = "exempt[{$index}]: this instance has no community {$cuid}";
            } elseif ($known[$cuid]->visibility === KnowiiCommunityVisibility::Personal) {
                $warnings[] = "exempt[{$index}]: {$cuid} is a personal community, which has no plan of its own, so it gives nothing";
            }
        }

        return $warnings;
    }

    /**
     * What the plans of now lose with the file. A plan that stays under its key takes the feature away at once, and nothing is kept.
     * It counts for the communities that have the plan and for the ones that keep it from before. Another key for the first plan is
     * the same case: its communities get the first plan of the file.
     *
     * @param  list<Plan>  $plans
     * @return list<string>
     */
    private static function ofPlans(array $plans): array
    {
        $warnings = self::ofAnotherFirstPlan($plans);
        foreach (Plans::all() as $index => $now) {
            // A plan that communities need and that is not in the file is a mistake, and no warning
            $next = array_find($plans, static fn (Plan $plan): bool => $plan->key === $now->key) ?? (array_key_exists($now->key, CommunityPlan::keysInUse()) ? null : $plans[0]);
            if ($next === null) {
                continue;
            }
            $lost = [...array_diff($now->features, $next->features), ...$now->private && ! $next->private ? ['private'] : []];
            $lower = self::lowerLimits($now, $next);
            $communities = $lost === [] && $lower === [] ? 0 : Community::query()->where(static fn (Builder $one) => $one->where('plan_key', $now->key)->orWhere('kept_plan_key', $now->key))->count();
            // They have the features of the first plan, and no limit of a plan
            $personal = $index > 0 || $next !== $plans[0] || array_diff($now->features, $next->features) === [] ? 0 : Community::query()->where('visibility', KnowiiCommunityVisibility::Personal)->count();
            $plan = "The plan \"{$now->key}\"".($next->key === $now->key ? '' : " is not in the file, and its communities get \"{$next->key}\". This");
            if ($lost !== [] && $communities + $personal > 0) {
                $warnings[] = "{$plan} loses: ".implode(', ', $lost).'. It counts for '.self::number($communities + $personal).': nothing new with this from the next start';
            }
            if ($lower !== [] && $communities > 0) {
                $warnings[] = "{$plan} has lower limits: ".implode(', ', $lower).'. It counts for '.self::number($communities).': who has more keeps it, and gets nothing new';
            }
        }

        return $warnings;
    }

    /**
     * The first plan of now is still in the file, and it is not the first one any more: the communities that have nothing else get
     * another plan. A shared one that loses a feature keeps the plan of now. A personal one, and a lower number, change at once.
     *
     * @param  list<Plan>  $plans
     * @return list<string>
     */
    private static function ofAnotherFirstPlan(array $plans): array
    {
        $now = Plans::all()[0] ?? null;
        $first = $plans[0];
        if ($now === null || $now->key === $first->key || ! in_array($now->key, self::keysOf($plans), true)) {
            return [];
        }
        $lost = [...array_diff($now->features, $first->features), ...$now->private && ! $first->private ? ['private'] : []];
        $lower = self::lowerLimits($now, $first);
        $shared = Community::query()->where('plan_key', $now->key)->count();
        $personal = array_diff($now->features, $first->features) === [] ? 0 : Community::query()->where('visibility', KnowiiCommunityVisibility::Personal)->count();
        $text = "The first plan is \"{$first->key}\" in place of \"{$now->key}\", with less: ".implode(', ', [...$lost, ...$lower]).'. ';

        return [
            ...$lost !== [] && $shared > 0 ? [$text.self::number($shared).($shared === 1 ? ' keeps' : ' keep')." \"{$now->key}\" as the plan of before"] : [],
            ...$lost === [] && $lower !== [] && $shared > 0 ? [$text.'It counts for '.self::number($shared).': who has more keeps it, and gets nothing new'] : [],
            ...$personal > 0 ? [$text.'It counts for '.self::number($personal).' of one person: nothing new with this from the next start'] : [],
        ];
    }

    /**
     * @return list<string>
     */
    private static function lowerLimits(Plan $now, Plan $next): array
    {
        $lower = [];
        foreach (KnowiiLimit::cases() as $limit) {
            [$before, $after] = [$now->limit($limit), $next->limit($limit)];
            if ($after !== null && ($before === null || $after < $before)) {
                $words = static fn (?int $number): string => $number === null ? 'no limit' : ($limit === KnowiiLimit::Storage ? ByteSizes::limitInWords($number) : (string) $number);
                $lower[] = "{$limit->value} from {$words($before)} to {$words($after)}";
            }
        }

        return $lower;
    }

    private static function number(int $communities): string
    {
        return $communities === 1 ? '1 community' : "{$communities} communities";
    }

    private static function have(int $communities): string
    {
        return self::number($communities).($communities === 1 ? ' has' : ' have');
    }
}
