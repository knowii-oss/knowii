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
use Closure;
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
     * What the next run gives each of these communities, by its id: the plan that counts after it, and whether it is a kept one. It
     * writes nothing. `plans:check` asks it with the file that comes next, so the list and the run have one rule. A personal
     * community is not in the answer: it has no plan of its own.
     *
     * @param  list<Community>  $communities  With the columns of the plan, the visibility and who can join
     * @param  array{programs: array<int, int>, rooms: array<int, int>}  $uses  The answer of `usesOfEach`
     * @return array<int, array{plan: Plan, isKept: bool}>
     */
    public static function afterTheNextRun(array $communities, array $uses): array
    {
        $given = CommunityPlanGrant::query()->running()->get(['community_id', 'plan_key'])->groupBy('community_id');
        $wasGiven = CommunityPlanGrant::query()->distinct()->get(['community_id', 'plan_key'])->groupBy('community_id');
        $after = [];
        foreach ($communities as $community) {
            if ($community->visibility === KnowiiCommunityVisibility::Personal) {
                continue;
            }
            $id = $community->id;
            $next = self::decide($community, false, array_values($given->get($id)?->map(static fn (CommunityPlanGrant $one): string => $one->plan_key)->all() ?? []),
                static fn (string $key): bool => $wasGiven->get($id)?->contains('plan_key', $key) ?? false,
                static fn (): bool => isset($uses['programs'][$id]) || isset($uses['rooms'][$id]));
            // No answer: the file lacks a plan that the community needs, and the run changes nothing
            $row = (clone $community)->forceFill($next ?? []);
            $plan = self::current($row);
            $after[$id] = ['plan' => $plan, 'isKept' => $plan->key !== $row->plan_key];
        }

        return $after;
    }

    /**
     * How much the communities use of the features that a plan can hold, by their id: the programs, and the coming events in a live
     * room. A community that uses nothing has no line
     *
     * @return array{programs: array<int, int>, rooms: array<int, int>}
     */
    public static function usesOfEach(): array
    {
        $count = static function (Builder $rows): array {
            /** @var array<int, int> $numbers */
            $numbers = $rows->toBase()->groupBy('community_id')->selectRaw('community_id, count(*) AS number')->pluck('number', 'community_id')->all();

            return $numbers;
        };

        return ['programs' => $count(Program::query()), 'rooms' => $count(self::comingRooms())];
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
        $grants = CommunityPlanGrant::query()->where('community_id', $community->id);
        /** @var list<string> $given */
        $given = $grants->clone()->running()->pluck('plan_key')->all();

        return self::decide($community, $isNew, $given,
            static fn (string $key): bool => $grants->clone()->where('plan_key', $key)->exists(),
            static fn (): bool => Program::query()->where('community_id', $community->id)->exists() || self::comingRooms()->where('community_id', $community->id)->exists());
    }

    /**
     * The one rule: from what is stored about the community and from the plans that it got by hand, to the three columns
     *
     * @param  list<string>  $given  The keys of its plans by hand that run today
     * @param  Closure(string): bool  $wasGiven  Whether it got the plan with this key by hand, today or before
     * @param  Closure(): bool  $usesFeatures  Whether it has a program, or a coming event in a live room
     * @return array{plan_key: string, kept_plan_key: string|null, plan_lost_on: string|null}|null
     */
    private static function decide(Community $community, bool $isNew, array $given, Closure $wasGiven, Closure $usesFeatures): ?array
    {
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
        $before = self::before($community, $wasGiven, $usesFeatures);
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
     *
     * @param  Closure(string): bool  $wasGiven
     * @param  Closure(): bool  $usesFeatures
     */
    private static function before(Community $community, Closure $wasGiven, Closure $usesFeatures): Plan|false|null
    {
        // The first plans of the instance: until now it had everything
        if ($community->plan_key === null) {
            return self::usesMoreThanAPlanGives($community, $usesFeatures) ? Plan::everything() : null;
        }
        $plan = Plans::find($community->plan_key);
        if ($plan !== null) {
            return $plan;
        }

        // The file has another key for its first plan now. A plan that was given by hand is another case
        return $wasGiven($community->plan_key) ? false : Plans::first();
    }

    /**
     * Whether a community from before the plans uses something that needs a plan. It then keeps everything that it had, from the day
     * of its first plan. Asked at this moment only: a community that has a plan already gets nothing for what it uses, or one copy
     * of an old event with its room would give it everything
     *
     * @param  Closure(): bool  $usesFeatures
     */
    private static function usesMoreThanAPlanGives(Community $community, Closure $usesFeatures): bool
    {
        return $community->visibility === KnowiiCommunityVisibility::Private || ! $community->isOpen() || $usesFeatures();
    }

    /**
     * The events in a live room that people still wait for
     *
     * @return Builder<Event>
     */
    private static function comingRooms(): Builder
    {
        return Event::query()->where('has_room', true)->where('state', '!=', KnowiiEventState::Cancelled)->where('ends_at', '>=', now());
    }

    private static function today(): string
    {
        return CarbonImmutable::now('UTC')->toDateString();
    }
}
