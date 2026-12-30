<?php

namespace App\Support\Plans;

use App\Enums\KnowiiFeature;
use App\Models\Community;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The plans of this instance (#1910, ADR 0090), from its file: the only reader of config/plans.php. Which plan a community has is
 * the question of CommunityPlan, and what it may do is the one of Features.
 *
 * An instance that has no file, or whose cached configuration is older than the plans, has none.
 *
 * @phpstan-import-type PlanRow from PlansFile
 * @phpstan-import-type ExemptRow from PlansFile
 * @phpstan-import-type PlansRow from PlansFile
 */
final class Plans
{
    /**
     * Whether the instance has a file of plans
     */
    public static function exist(): bool
    {
        return self::rows() !== [];
    }

    /**
     * From small to large
     *
     * @return list<Plan>
     */
    public static function all(): array
    {
        return array_map(Plan::of(...), self::rows(), array_keys(self::rows()));
    }

    /**
     * The plan of a community that has nothing else. Ask only where there are plans
     */
    public static function first(): Plan
    {
        return self::all()[0];
    }

    /**
     * The plan with this key, or everything for the key of an exemption. Null: the file has no such plan
     */
    public static function find(?string $key): ?Plan
    {
        return $key === PlansFile::EVERYTHING ? Plan::everything() : array_find(self::all(), static fn (Plan $plan): bool => $plan->key === $key);
    }

    /**
     * The smallest plan that has the feature, or null
     */
    public static function smallestWith(KnowiiFeature $feature): ?Plan
    {
        return array_find(self::all(), static fn (Plan $plan): bool => $plan->has($feature));
    }

    /**
     * The smallest plan whose communities can be private, or null
     */
    public static function smallestPrivate(): ?Plan
    {
        return array_find(self::all(), static fn (Plan $plan): bool => $plan->private);
    }

    /**
     * The line of the file that exempts this community today, or null. The last day counts in full, in UTC
     *
     * @return ExemptRow|null
     */
    public static function exemptionOf(Community $community): ?array
    {
        $today = CarbonImmutable::now('UTC')->toDateString();

        return array_find(self::exemptions(), static fn (array $row): bool => $row['community'] === $community->cuid && ($row['until'] === null || $row['until'] >= $today));
    }

    /**
     * @return list<ExemptRow>
     */
    public static function exemptions(): array
    {
        /** @var list<ExemptRow>|null $rows */
        $rows = config('plans.exempt');

        return $rows ?? [];
    }

    /**
     * Where the file is, or would be. Null: the cached configuration is older than the plans
     */
    public static function file(): ?string
    {
        $file = config('plans.file');

        return is_string($file) ? $file : null;
    }

    /**
     * Reads a file as the start does, with the setting of the storage as the ceiling
     *
     * @return PlansRow
     *
     * @throws PlansFileRefused
     */
    public static function readFile(string $file): array
    {
        $ceiling = config('communities.storage_bytes');

        return PlansFile::read($file, is_int($ceiling) ? $ceiling : null);
    }

    /**
     * Asks with another file in the place of the one of the instance, for `plans:check`: what `$ask` reads here comes from that file.
     * After it, the instance has its own plans again
     *
     * @template TKey of array-key
     * @template TAnswer
     *
     * @param  PlansRow  $read
     * @param  Closure(): array<TKey, TAnswer>  $ask
     * @return array<TKey, TAnswer>
     */
    public static function during(array $read, Closure $ask): array
    {
        $own = config('plans');
        config()->set('plans', $read);
        try {
            return $ask();
        } finally {
            config()->set('plans', $own);
        }
    }

    /**
     * @return list<PlanRow>
     */
    private static function rows(): array
    {
        /** @var list<PlanRow>|null $rows */
        $rows = config('plans.plans');

        return $rows ?? [];
    }
}
