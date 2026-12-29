<?php

namespace App\Support;

use App\Models\CommunityPlanGrant;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;

/**
 * The words of the email about a plan that was given by hand (#1910, ADR 0090), in one place: another language changes this file. They
 * say what counts for the community now, so an act that changes nothing does not promise something. The first sentence is the
 * subject too.
 */
final class PlanMailWords
{
    /**
     * Only when something of before is kept (`kept_plan_key`)
     */
    private const string KEPT = 'What it has stays as it is, and you can go on with it. Before anything stops, you get an email, at least 14 days before.';

    /**
     * @return non-empty-list<string>
     */
    public static function given(CommunityPlanGrant $grant): array
    {
        $community = $grant->community;
        $given = Plans::find($grant->plan_key);
        $now = Plans::find($community->plan_key) ?? $given;
        // Another plan by hand, or an exemption, can be larger: this one counts when the other one ends
        $isLarger = $given !== null && $now !== null && $now->size > $given->size;
        $until = $grant->ends_on?->format('j F Y');

        return [
            "{$community->name} ".($isLarger ? 'got ' : 'has ').self::what($given, $grant).($until === null ? '' : ' until '.$until),
            'The team of '.config()->string('app.name').' gave it. '.self::reason($grant->reason),
            ($isLarger ? 'Now it has '.self::what($now, $grant).', which is more. You can use all of it.' : 'You can use it from now on.').' The page "Plan" says what it has.',
            $until === null ? 'It has no last day.' : "The last day of what it got is {$until}.",
            ...$community->kept_plan_key === null ? [] : [self::KEPT],
        ];
    }

    /**
     * @return non-empty-list<string>
     */
    public static function ended(CommunityPlanGrant $grant): array
    {
        $community = $grant->community;
        $ended = Plans::find($grant->plan_key);
        $now = Plans::find($community->plan_key);

        return [
            $ended !== null && $ended->isEverything() ? "The exemption of {$community->name} ended" : 'The plan '.($ended->name ?? $grant->plan_key)." of {$community->name} ended",
            'The team of '.config()->string('app.name').' ended it. '.self::reason((string) $grant->end_reason),
            ...$now === null ? [] : [$now->isEverything() ? "{$community->name} still has everything that this site has." : "{$community->name} is on {$now->name} now."],
            ...$community->kept_plan_key === null ? [] : [self::KEPT],
        ];
    }

    private static function what(?Plan $plan, CommunityPlanGrant $grant): string
    {
        return $plan !== null && $plan->isEverything() ? 'everything that this site has' : 'the plan '.($plan->name ?? $grant->plan_key);
    }

    /**
     * The reason ends as a sentence
     */
    private static function reason(string $reason): string
    {
        return "The reason: {$reason}".(preg_match('/[.!?…]$/u', $reason) === 1 ? '' : '.');
    }
}
