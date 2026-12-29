<?php

namespace App\Support;

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * The gate of the plans (#1910, ADR 0090): the only class that refuses what the plan of a community does not give. Only a storage that is
 * full has its own refusal (StorageUse). Features answers what a community has, and PlanRefusals has the words.
 *
 * An action takes the gate as the lock of its transaction, and asks it before it writes something NEW. The gate holds the row of now: the
 * community that the request read can be older than the end of a plan. The right of the person is asked before, so a person without it
 * learns nothing here.
 *
 * What a person reads, a correction, a report, an export, a delete and what exists already never ask (design 5.3). Without plans, every
 * question answers yes.
 */
final readonly class PlanGate
{
    private function __construct(private Community $community) {}

    /**
     * The community, locked until the end of the transaction: first, before each other row. With plans, the end of a plan and this
     * action come one after the other. Without plans, the lock is the one of every insert, and nobody waits.
     *
     * @param  bool  $isAlone  The action also needs that no other one adds a row to the community meanwhile: `for update`. One lock with
     *                         its full strength, because two actions that make theirs stronger later can wait for each other
     */
    public static function lockForPlan(Community $community, bool $isAlone = false): self
    {
        $strength = match (true) {
            $isAlone => 'for update',
            Features::exists(KnowiiFeature::Plans) => 'for no key update',
            default => 'for key share',
        };

        return new self(Community::query()->whereKey($community->id)->lock($strength)->firstOrFail());
    }

    /**
     * A new program, also from a course
     *
     * @throws PlanRefusalException
     */
    public function programs(User $person): void
    {
        if (self::isClosed($this->community, KnowiiPlanGate::Programs)) {
            throw PlanRefusals::programs($this->community, $person);
        }
    }

    /**
     * A program that becomes public, also one that was public before
     *
     * @throws PlanRefusalException
     */
    public function publication(User $person): void
    {
        if (self::isClosed($this->community, KnowiiPlanGate::Programs)) {
            throw PlanRefusals::publication($this->community, $person);
        }
    }

    /**
     * More steps in a program than before. A step that moves, a correction and a step in the place of another one do not ask
     *
     * @throws PlanRefusalException
     */
    public function steps(User $person): void
    {
        if (self::isClosed($this->community, KnowiiPlanGate::Steps)) {
            throw PlanRefusals::steps($this->community, $person);
        }
    }

    /**
     * The prop `closed_gates` of a page: what the plan does not give, before a person presses something. Without a lock, because the
     * action asks again. Null: nothing is closed for this person now. A person who can do none of the acts has no such prop, as on an
     * instance without plans: the page does not say that the instance has some.
     *
     * @return array{closed_gates?: Closure(): (array<string, array{message: string, plan_url?: string}>|null)}
     */
    public static function closed(Community $community, ?User $reader, KnowiiPlanGate ...$gates): array
    {
        if ($reader === null || ! Features::exists(KnowiiFeature::Plans)) {
            return [];
        }
        $gates = array_filter($gates, static fn (KnowiiPlanGate $gate): bool => self::canPass($reader, $community, $gate));
        if ($gates === []) {
            return [];
        }

        // WARNING: aligned with ClosedGates (libs/common/src/lib/types/plan-refusal.schema.ts)
        return ['closed_gates' => static function () use ($community, $reader, $gates): ?array {
            $closed = [];
            foreach ($gates as $gate) {
                if (self::isClosed($community, $gate)) {
                    $closed[$gate->value] = PlanRefusals::notice($community, $reader, $gate);
                }
            }

            return $closed === [] ? null : $closed;
        }];
    }

    private static function isClosed(Community $community, KnowiiPlanGate $gate): bool
    {
        return match ($gate) {
            KnowiiPlanGate::Programs, KnowiiPlanGate::Steps => self::isOnlyInALargerPlan($community, KnowiiFeature::Programs),
        };
    }

    /**
     * A feature that the instance does not have is no question of a plan: its routes do not exist (#1908)
     */
    private static function isOnlyInALargerPlan(Community $community, KnowiiFeature $feature): bool
    {
        return Features::exists($feature) && ! Features::allows($community, $feature);
    }

    /**
     * Whether this person could do it with a larger plan. Everybody else has no button for it, and no notice
     */
    private static function canPass(User $reader, Community $community, KnowiiPlanGate $gate): bool
    {
        return match ($gate) {
            KnowiiPlanGate::Programs, KnowiiPlanGate::Steps => Gate::forUser($reader)->allows('manage', [Program::class, $community]),
        };
    }
}
