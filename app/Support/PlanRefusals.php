<?php

namespace App\Support;

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\User;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;
use Illuminate\Support\Facades\Gate;

/**
 * The words about what the plan of a community does not give (#1910). The owner and the admins read the name of the smallest plan that
 * has it, and the way to the page "Plan". Everybody else reads what to do, without a word about a plan.
 *
 * PlanGate asks whether it is closed. This class only says it.
 */
final class PlanRefusals
{
    // "Programs are in the plan Oak": the marks keep the direction of the sentence, whatever the letters of the name are
    private const string ISOLATED = "\u{2068}%s\u{2069}";

    /**
     * A new program
     */
    public static function programs(Community $community, User $reader): PlanRefusalException
    {
        return self::noPrograms($community, $reader, 'This community cannot have new programs at the moment. Ask the owner or an admin.');
    }

    /**
     * A program that becomes public
     */
    public static function publication(Community $community, User $reader): PlanRefusalException
    {
        return self::noPrograms($community, $reader, 'This community cannot publish programs at the moment. Ask the owner or an admin.');
    }

    /**
     * More steps in a program than before
     */
    public static function steps(Community $community, User $reader): PlanRefusalException
    {
        $repair = 'Take out what you added to save the rest';

        return self::refusal($community, $reader, static fn (string $plan): string => "New steps are in the plan {$plan}. {$repair}.", "No plan of this site has programs, so there are no new steps. {$repair}.",
            "This community cannot have new steps at the moment. {$repair}, or ask the owner or an admin.");
    }

    /**
     * The same on a page, before a press: what does not work, and what still does
     *
     * @return array{message: string, plan_url?: string}
     */
    public static function notice(Community $community, User $reader, KnowiiPlanGate $gate): array
    {
        $canCorrect = 'You can correct this program.';
        $refusal = match ($gate) {
            KnowiiPlanGate::Programs => self::programs($community, $reader),
            KnowiiPlanGate::Steps => self::refusal($community, $reader, static fn (string $plan): string => "{$canCorrect} New steps and a new publication are in the plan {$plan}.",
                "{$canCorrect} No plan of this site has programs, so new steps and a new publication are not possible. ".self::whoWrites($community, $reader),
                "{$canCorrect} New steps and a new publication are not possible at the moment. Ask the owner or an admin."),
        };
        $url = $refusal->getMetadata()['plan_url'] ?? null;
        $keeps = $gate === KnowiiPlanGate::Programs && $url !== null && $community->programs()->exists() ? ' The programs that you have stay as they are.' : '';

        return ['message' => $refusal->getMessage().$keeps, ...is_string($url) ? ['plan_url' => $url] : []];
    }

    private static function noPrograms(Community $community, User $reader, string $withoutAPlan): PlanRefusalException
    {
        return self::refusal($community, $reader, static fn (string $plan): string => "Programs are in the plan {$plan}.", 'No plan of this site has programs. '.self::whoWrites($community, $reader), $withoutAPlan);
    }

    /**
     * @param  callable(string): string  $inAPlan  With the name of the plan
     */
    private static function refusal(Community $community, User $reader, callable $inAPlan, string $inNoPlan, string $withoutAPlan): PlanRefusalException
    {
        if (! self::readsThePlan($community, $reader)) {
            return new PlanRefusalException($withoutAPlan);
        }
        $feature = KnowiiFeature::Programs;
        $plan = Plans::smallestWith($feature);

        return $plan instanceof Plan
            ? new PlanRefusalException($inAPlan(sprintf(self::ISOLATED, $plan->name)), ['feature' => $feature->value, 'plan' => $plan->key, 'plan_url' => route('communities.plan', ['communitySlug' => $community->slug])])
            : new PlanRefusalException($inNoPlan, ['feature' => $feature->value, 'plan' => null]);
    }

    /**
     * Whether this person, with this token, can read the page "Plan": then a refusal can name one
     */
    private static function readsThePlan(Community $community, User $reader): bool
    {
        return InvitationGrants::tokenAllows($reader, 'communities:read') && Gate::forUser($reader)->allows('viewPlan', $community);
    }

    private static function whoWrites(Community $community, User $reader): string
    {
        return $community->owner_id === $reader->id ? 'Write to the team of this site.' : 'The owner can write to the team of this site.';
    }
}
