<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiPlanEndKind;
use App\Enums\KnowiiStorageState;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;
use App\Support\Plans\PlansFile;
use Illuminate\Support\Collection;

/**
 * What the owner and the admins read about the plan of their community (#1910, ADR 0090): the page "Plan" and the API give the same.
 *
 * What the community can do is the answer of Features, so a plan of before that it keeps counts too. Only the features that this
 * instance has are here. Who gave a plan is not: for the community it is the team of the site (GivenPlans has the names).
 *
 * @phpstan-import-type Prices from PlansFile
 *
 * @phpstan-type PlanName array{key: string, name: string|null}
 * @phpstan-type PlanAct array{kind: 'given'|'changed'|'ended'|'last_day', plan: PlanName, on: string, ends_on: string|null, reason: string|null}
 */
final readonly class CommunityPlanPage
{
    /**
     * @param  PlanName|null  $plan  The name is null for everything (`all`). Null: no plan was settled yet
     * @param  'first'|'given'|'exemption'|null  $source  Why the community has it
     * @param  array{key: string, name: string|null, since: string|null, private: bool, features: list<string>}|null  $keptPlan  The plan of before, with what the plan of now does not have
     * @param  list<array{feature: string, allowed: bool}>  $features
     * @param  list<array{limit: KnowiiLimit, used: int, most: int|null, of_the_plan: int|null, state: KnowiiStorageState|null}>  $limits
     * @param  list<array{key: string, name: string, private: bool, features: list<string>, limits: array<string, int|null>, prices: Prices|null}>  $plans  From small to large
     * @param  list<PlanAct>  $acts  What the administrators of the instance did, the newest one first
     */
    private function __construct(
        public ?array $plan,
        public ?string $source,
        public ?string $reason,
        public ?string $endsOn,
        public ?array $keptPlan,
        public bool $canBePrivate,
        public array $features,
        public array $limits,
        public array $plans,
        public array $acts,
    ) {}

    public static function of(Community $community): self
    {
        $plan = Plans::find($community->plan_key);
        $grants = $community->planGrants()->orderBy('id')->get();
        [$source, $reason, $endsOn] = self::reason($community, $plan, $grants);

        return new self(
            plan: $plan === null ? null : GivenPlans::plan($plan->key),
            source: $source,
            reason: $reason,
            endsOn: $endsOn,
            keptPlan: self::kept($community, $plan),
            canBePrivate: Features::canBePrivate($community),
            features: array_map(static fn (KnowiiFeature $feature): array => ['feature' => $feature->value, 'allowed' => Features::allows($community, $feature)], self::features()),
            limits: self::limits($community, $plan),
            plans: array_map(self::row(...), Plans::all()),
            acts: self::acts($grants),
        );
    }

    /**
     * The features that a plan can have and that this instance has
     *
     * @return list<KnowiiFeature>
     */
    private static function features(): array
    {
        return array_values(array_filter(KnowiiFeature::cases(), static fn (KnowiiFeature $feature): bool => $feature->canBeInAPlan() && Features::exists($feature)));
    }

    /**
     * @return list<string>
     */
    private static function featuresOf(Plan $plan): array
    {
        return array_column(array_filter(self::features(), $plan->has(...)), 'value');
    }

    /**
     * Where the plan of now comes from, why, and its last day. An exemption can have two reasons, in the file and by hand: the one
     * that lasts longer counts. A day that is over still counts until the run of the night
     *
     * @param  Collection<int, CommunityPlanGrant>  $grants
     * @return array{'first'|'given'|'exemption'|null, string|null, string|null}
     */
    private static function reason(Community $community, ?Plan $plan, Collection $grants): array
    {
        if ($plan === null || $plan->key === Plans::first()->key) {
            return [$plan === null ? null : 'first', null, null];
        }
        $reasons = [];
        foreach ($grants as $grant) {
            if ($grant->ended_at === null && $grant->plan_key === $plan->key) {
                $reasons[] = ['reason' => $grant->reason, 'until' => $grant->ends_on?->toDateString()];
            }
        }
        foreach ($plan->isEverything() ? Plans::exemptions() : [] as $row) {
            if ($row['community'] === $community->cuid) {
                $reasons[] = ['reason' => $row['reason'], 'until' => $row['until']];
            }
        }
        // No last day is the longest
        usort($reasons, static fn (array $one, array $other): int => $one['until'] === $other['until'] ? 0 : ($one['until'] === null || ($other['until'] !== null && $one['until'] > $other['until']) ? -1 : 1));

        return [$plan->isEverything() ? 'exemption' : 'given', $reasons[0]['reason'] ?? null, $reasons[0]['until'] ?? null];
    }

    /**
     * What the community keeps of before and its plan does not have, or null: nothing that this instance has
     *
     * @return array{key: string, name: string|null, since: string|null, private: bool, features: list<string>}|null
     */
    private static function kept(Community $community, ?Plan $plan): ?array
    {
        $kept = Plans::find($community->kept_plan_key);
        if ($plan === null || $kept === null) {
            return null;
        }
        $private = $kept->private && ! $plan->private;
        $features = array_values(array_diff(self::featuresOf($kept), self::featuresOf($plan)));

        return ! $private && $features === [] ? null
            : [...GivenPlans::plan($kept->key), 'since' => $community->plan_lost_on?->toDateString(), 'private' => $private, 'features' => $features];
    }

    /**
     * What counts for the community (`most`), and the number of its plan, which is lower while it keeps a larger one
     *
     * @return list<array{limit: KnowiiLimit, used: int, most: int|null, of_the_plan: int|null, state: KnowiiStorageState|null}>
     */
    private static function limits(Community $community, ?Plan $plan): array
    {
        $use = CommunityUse::of($community);

        return array_map(static function (KnowiiLimit $limit) use ($community, $plan, $use): array {
            $used = $use[$limit->value];
            $most = self::most($limit, Features::limit($community, $limit));

            return ['limit' => $limit, 'used' => $used, 'most' => $most, 'of_the_plan' => $plan === null ? null : self::most($limit, Features::limitOfPlan($plan, $limit)), 'state' => $most === null ? null : self::state($limit, $used, $most)];
        }, KnowiiLimit::cases());
    }

    /**
     * The platform holds at most this many spaces of a community, whatever its plan (CreateSpace)
     */
    private static function most(KnowiiLimit $limit, ?int $most): ?int
    {
        return $most ?? ($limit === KnowiiLimit::Spaces ? Constants::MAX_SPACES_PER_COMMUNITY : null);
    }

    /**
     * The page "Storage" says the same about the storage: it is full before the last byte
     */
    private static function state(KnowiiLimit $limit, int $used, int $most): KnowiiStorageState
    {
        return match (true) {
            $limit === KnowiiLimit::Storage => KnowiiStorageState::of($used, $most),
            $used >= $most => KnowiiStorageState::Full,
            $used * 100 >= $most * Constants::STORAGE_NEARLY_FULL_PERCENT => KnowiiStorageState::NearlyFull,
            default => KnowiiStorageState::Room,
        };
    }

    /**
     * @return array{key: string, name: string, private: bool, features: list<string>, limits: array<string, int|null>, prices: Prices|null}
     */
    private static function row(Plan $plan): array
    {
        $limits = [];
        foreach (KnowiiLimit::cases() as $limit) {
            $limits[$limit->value] = self::most($limit, Features::limitOfPlan($plan, $limit));
        }

        return ['key' => $plan->key, 'name' => $plan->name, 'private' => $plan->private, 'features' => self::featuresOf($plan), 'limits' => $limits, 'prices' => $plan->prices];
    }

    /**
     * A plan that was given again is one act: the last day changed. Without another last day, it was given again with another reason
     *
     * @param  Collection<int, CommunityPlanGrant>  $grants  The oldest one first
     * @return list<PlanAct>
     */
    private static function acts(Collection $grants): array
    {
        $acts = [];
        /** @var array<string, CommunityPlanGrant> $replaced */
        $replaced = [];
        foreach ($grants as $grant) {
            $plan = GivenPlans::plan($grant->plan_key);
            $endsOn = $grant->ends_on?->toDateString();
            $before = $replaced[$grant->plan_key] ?? null;
            unset($replaced[$grant->plan_key]);
            $kind = $before !== null && $before->ends_on?->toDateString() !== $endsOn ? 'changed' : 'given';
            $acts[] = [$grant->created_at->getTimestamp(), ['kind' => $kind, 'plan' => $plan, 'on' => $grant->starts_on->toDateString(), 'ends_on' => $endsOn, 'reason' => $grant->reason]];
            if ($grant->ended_at === null) {
                continue;
            }
            if ($grant->end_kind === KnowiiPlanEndKind::Replaced) {
                $replaced[$grant->plan_key] = $grant;

                continue;
            }
            $acts[] = [$grant->ended_at->getTimestamp(), $grant->end_kind === KnowiiPlanEndKind::LastDay
                ? ['kind' => 'last_day', 'plan' => $plan, 'on' => $endsOn ?? $grant->ended_at->toDateString(), 'ends_on' => $endsOn, 'reason' => null]
                : ['kind' => 'ended', 'plan' => $plan, 'on' => $grant->ended_at->toDateString(), 'ends_on' => $endsOn, 'reason' => $grant->end_reason]];
        }
        // The sort keeps the order of two acts of the same second. For two plans in one second, nothing says which act came first
        usort($acts, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_reverse(array_column($acts, 1));
    }
}
