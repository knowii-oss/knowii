<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanEndKind;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\Event;
use App\Models\Program;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which plan a community has (#1910, ADR 0090), and the only class that writes it: `plan_key`, `kept_plan_key` and `plan_lost_on` of
 * the community.
 *
 * `settle` computes the plan from its reasons: an exemption, and the plans that were given by hand. The largest one counts, and
 * without a reason it is the first plan of the file. When the plan gets smaller, the one of before is kept with the day of it: what
 * worked until now goes on. A smaller number alone is no loss, because a community that is over a number keeps what it has.
 *
 * A second run changes nothing. A run that comes late gives the same plans, and the day of a loss is the day of the run that found
 * it: the time of the community starts when somebody can tell it. It takes the lock of the community, so two acts come one after
 * the other. `current` is what counts: Features asks it, and nothing else decides with a plan.
 * It tells nobody, and `updated_at` stays. Without plans it reads and writes nothing: what is stored counts again when the file is
 * back. A personal community has no plan of its own.
 */
final class CommunityPlan
{
    private const int CHUNK = 200;

    private const array COLUMNS = ['plan_key', 'kept_plan_key', 'plan_lost_on'];

    /**
     * What counts for this community now: the larger one of its plan and of the kept one. The order of the file makes the larger one
     * hold at least what both hold. Ask only where there are plans.
     *
     * A plan that nobody settled yet, or that the file does not have, takes nothing away: the community has everything until the next
     * run. A personal community has what the first plan has.
     */
    public static function current(Community $community): Plan
    {
        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            return Plans::first();
        }
        if (! array_key_exists('plan_key', $community->getAttributes()) || ! array_key_exists('kept_plan_key', $community->getAttributes())) {
            // It was read without these columns, or it was made in memory
            $stored = Community::query()->whereKey($community->id)->first(self::COLUMNS);
            $community->forceFill($stored?->getAttributes() ?? array_fill_keys(self::COLUMNS, null))->syncOriginalAttributes(self::COLUMNS);
        }
        $plan = Plans::find($community->plan_key) ?? Plan::everything();

        return $community->kept_plan_key === null ? $plan : $plan->orLarger(Plans::find($community->kept_plan_key) ?? Plan::everything());
    }

    /**
     * The plan that a new community starts with. It had nothing before, so it keeps nothing
     */
    public static function start(Community $community): void
    {
        self::write($community, isNew: true);
    }

    /**
     * Gives the community the plan of its reasons of today
     *
     * @return bool Whether something changed
     */
    public static function settle(Community $community): bool
    {
        return self::write($community, isNew: false);
    }

    /**
     * Each shared community. It reads only the ones that a run can change: most communities are on the first plan without a reason
     * for another one, and the start of the instance does not wait for them
     *
     * @return array{communities: int, changed: int}
     */
    public static function settleAll(): array
    {
        $result = ['communities' => 0, 'changed' => 0];
        if (! Features::exists(KnowiiFeature::Plans)) {
            return $result;
        }
        $shared = Community::query()->where('visibility', '!=', KnowiiCommunityVisibility::Personal);
        $result['communities'] = $shared->count();
        $first = Plans::first();
        // A kept plan goes when the first plan has all of it
        $back = array_map(static fn (Plan $plan): string => $plan->key, array_filter([...Plans::all(), Plan::everything()], static fn (Plan $plan): bool => $first->hasAllOf($plan)));
        $shared->where(static fn (Builder $one) => $one->whereNull('plan_key')->orWhere('plan_key', '!=', $first->key)->orWhereIn('kept_plan_key', $back)
            ->orWhereIn('cuid', array_column(Plans::exemptions(), 'community'))->orWhereIn('id', CommunityPlanGrant::query()->whereNull('ended_at')->select('community_id')));
        foreach ($shared->select(['id', 'visibility'])->lazyById(self::CHUNK) as $community) {
            $result['changed'] += (int) self::settle($community);
        }

        return $result;
    }

    /**
     * Whether the export of a community tells about plans: the instance has them, or something is stored about a plan of this
     * community. A feature that is off still has its data in the exports (ADR 0087)
     */
    public static function isInTheExportOf(Community $community): bool
    {
        return Features::exists(KnowiiFeature::Plans) || $community->plan_key !== null || CommunityPlanGrant::query()->where('community_id', $community->id)->exists();
    }

    /**
     * The key of each plan that a community needs in the file, with the number of its communities: a plan that runs, the plan of a
     * community that got it by hand, and a kept one. The key of a community that never got a plan by hand is not here: it has the
     * first plan, whatever the name of it
     *
     * @return array<string, int>
     */
    public static function keysInUse(): array
    {
        /** @var list<object{plan: string, communities: int}> $rows */
        $rows = DB::select(
            'SELECT plan, count(DISTINCT community_id) AS communities FROM ('
            .'SELECT plan_key AS plan, community_id FROM community_plan_grants WHERE ended_at IS NULL AND (ends_on IS NULL OR ends_on >= ?) '
            .'UNION ALL SELECT kept_plan_key, id FROM communities WHERE kept_plan_key IS NOT NULL '
            .'UNION ALL SELECT communities.plan_key, communities.id FROM communities JOIN community_plan_grants ON community_plan_grants.community_id = communities.id AND community_plan_grants.plan_key = communities.plan_key'
            .') AS needed GROUP BY plan ORDER BY plan',
            [self::today()],
        );
        $keys = [];
        foreach ($rows as $row) {
            $keys[$row->plan] = $row->communities;
        }

        return $keys;
    }

    private static function write(Community $community, bool $isNew): bool
    {
        if (! Features::exists(KnowiiFeature::Plans) || $community->visibility === KnowiiCommunityVisibility::Personal) {
            return false;
        }

        return DB::transaction(static function () use ($community, $isNew): bool {
            // Two acts wait for each other. A post, a file or a new member does not wait for them
            $row = Community::query()->whereKey($community->id)->lock('for no key update')->first();
            if ($row === null) {
                return false;
            }
            self::endPassed($row);
            $next = self::next($row, $isNew);
            if ($next === null) {
                return false;
            }
            $isChanged = array_intersect_key($row->getAttributes(), $next) != $next;
            if ($isChanged) {
                // Not through the model: no live event, and the community did not change for its people
                Community::query()->whereKey($row->id)->toBase()->update($next);
            }
            $community->forceFill($next)->syncOriginalAttributes(array_keys($next));

            return $isChanged;
        });
    }

    /**
     * The end of each plan by hand whose last day is over: the end of that day, also when the run comes later
     */
    private static function endPassed(Community $community): void
    {
        CommunityPlanGrant::query()->where('community_id', $community->id)->whereNull('ended_at')->where('ends_on', '<', self::today())
            ->update(['ended_at' => DB::raw('(ends_on + 1)::timestamp'), 'end_kind' => KnowiiPlanEndKind::LastDay]);
    }

    /**
     * The three columns, or null when the file does not have a plan that the community needs: then nothing changes until it is
     * back (`plans:settle` stops the start for it)
     *
     * @return array{plan_key: string, kept_plan_key: string|null, plan_lost_on: string|null}|null
     */
    private static function next(Community $community, bool $isNew): ?array
    {
        /** @var list<string> $given */
        $given = CommunityPlanGrant::query()->where('community_id', $community->id)->running()->pluck('plan_key')->all();
        [$plan, $kept, $lostOn] = [Plans::exemptionOf($community) === null ? Plans::first() : Plan::everything(), null, null];
        foreach ($given as $key) {
            $one = Plans::find($key);
            if ($one === null) {
                return null;
            }
            $plan = $plan->orLarger($one);
        }
        if ($isNew) {
            return ['plan_key' => $plan->key, 'kept_plan_key' => null, 'plan_lost_on' => null];
        }

        if ($community->kept_plan_key !== null) {
            [$kept, $lostOn] = [Plans::find($community->kept_plan_key), $community->plan_lost_on?->toDateString()];
            if ($kept === null) {
                return null;
            }
        }
        $before = self::before($community);
        if ($before === false) {
            return null;
        }
        if ($before !== null && ! $plan->hasAllOf($before)) {
            [$kept, $lostOn] = [$before->orLarger($kept), self::today()];
        }
        if ($kept !== null && $plan->hasAllOf($kept)) {
            [$kept, $lostOn] = [null, null];
        }

        return ['plan_key' => $plan->key, 'kept_plan_key' => $kept?->key, 'plan_lost_on' => $lostOn];
    }

    /**
     * What the community had before this run. Null: nothing that a plan could take away. False: the file does not have it
     */
    private static function before(Community $community): Plan|false|null
    {
        // The first plans of the instance: until now it had everything
        if ($community->plan_key === null) {
            return self::usesMoreThanAPlanGives($community) ? Plan::everything() : null;
        }
        $plan = Plans::find($community->plan_key);
        if ($plan !== null) {
            return $plan;
        }

        // The file has another key for its first plan now. A plan that was given by hand is another case
        return CommunityPlanGrant::query()->where('community_id', $community->id)->where('plan_key', $community->plan_key)->exists() ? false : Plans::first();
    }

    /**
     * Whether a community from before the plans uses something that needs a plan. It then keeps everything that it had, from the day
     * of its first plan. Asked at this moment only: a community that has a plan already gets nothing for what it uses, or one copy
     * of an old event with its room would give it everything
     */
    private static function usesMoreThanAPlanGives(Community $community): bool
    {
        return $community->visibility === KnowiiCommunityVisibility::Private
            || ! $community->isOpen()
            || Program::query()->where('community_id', $community->id)->exists()
            || Event::query()->where('community_id', $community->id)->where('has_room', true)->where('state', '!=', KnowiiEventState::Cancelled)->where('ends_at', '>=', now())->exists();
    }

    private static function today(): string
    {
        return CarbonImmutable::now('UTC')->toDateString();
    }
}
