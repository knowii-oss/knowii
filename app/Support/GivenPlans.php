<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Support\Plans\Plans;
use Illuminate\Database\Eloquent\Collection;

/**
 * What an administrator of the instance reads about the plan of a community (#1910, ADR 0090): what counts now, and each plan that was
 * given by hand, with who did it. The managers of the community read their own page (CommunityPlanPage).
 */
final readonly class GivenPlans
{
    /**
     * @param  string|null  $plan  The key of the plan. Null: a personal community, or no plan was settled yet
     * @param  string|null  $keptPlan  The key of the larger plan of before, which still counts
     * @param  array{reason: string, until: string|null}|null  $exemption  The line of the file of the instance
     * @param  Collection<int, CommunityPlanGrant>  $grants  The newest one first
     */
    private function __construct(
        public ?string $plan,
        public ?string $keptPlan,
        public ?string $keptSince,
        public ?array $exemption,
        public Collection $grants,
    ) {}

    public static function of(Community $community): self
    {
        $exemption = Plans::exemptionOf($community);

        return new self(
            plan: $community->plan_key,
            keptPlan: $community->kept_plan_key,
            keptSince: $community->plan_lost_on?->toDateString(),
            exemption: $exemption === null ? null : ['reason' => $exemption['reason'], 'until' => $exemption['until']],
            grants: $community->planGrants()->with(['givenBy', 'endedBy'])->orderByDesc('id')->get(),
        );
    }

    /**
     * A plan by its key and its name. The name is null for everything (`all`), and for a plan that the file does not have any more
     *
     * @return array{key: string, name: string|null}
     */
    public static function plan(string $key): array
    {
        $plan = Plans::find($key);

        return ['key' => $key, 'name' => $plan === null || $plan->isEverything() ? null : $plan->name];
    }
}
