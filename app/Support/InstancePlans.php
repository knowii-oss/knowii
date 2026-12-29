<?php

namespace App\Support;

use App\Contracts\Mail\ChecksMailBudgets;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPlanEndKind;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;

/**
 * What an administrator of the instance reads and names on the command line (#1910): a community by its short name or its cuid, an
 * administrator by the address of the account, and a plan in words. One line of text each, without a style of the terminal.
 */
final class InstancePlans
{
    public static function community(string $name): ?Community
    {
        // The cuid first: it is the name of one community for ever, and a short name can change
        return Community::query()->where('cuid', $name)->first() ?? Community::query()->where('slug', $name)->first();
    }

    public static function administrator(string $address): ?User
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($address))])->first();

        return InstanceAdministrators::has($user) ? $user : null;
    }

    /**
     * Whether the owner gets the email about an act, so that the operator can tell the owner in another way
     */
    public static function mail(Community $community): string
    {
        return match (true) {
            ModerationNotices::mailRefusal($community->owner) !== null => 'The owner gets no email: the address is not verified, or it refuses emails. Tell the owner yourself.',
            app(ChecksMailBudgets::class)->isHeld() => 'The owner gets no email while the budget of the emails is used up. Tell the owner yourself.',
            default => 'The owner gets an email with the reason.',
        };
    }

    /**
     * "Oak", or "Oak (oak), and Forest (forest) of before, since 2027-03-10"
     */
    public static function inWords(Community $community): string
    {
        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            return 'none: a personal community has the features of '.self::name(Plans::first()->key);
        }
        if ($community->plan_key === null) {
            return 'none yet: it has everything until the next run of plans:settle';
        }

        return self::name($community->plan_key).($community->kept_plan_key === null ? '' : ', and '.self::name($community->kept_plan_key).' of before, since '.$community->plan_lost_on?->toDateString());
    }

    public static function name(string $key): string
    {
        $plan = Plans::find($key);

        return match (true) {
            $plan === null => "{$key} (not in the file)",
            $plan->isEverything() => "everything ({$key})",
            default => "{$plan->name} ({$key})",
        };
    }

    /**
     * One plan that was given by hand, on one line
     */
    public static function line(CommunityPlanGrant $grant): string
    {
        $by = static fn (?User $user): string => $user === null ? 'the server, or an account that is gone' : $user->email;

        return "{$grant->cuid}: ".self::name($grant->plan_key).", from {$grant->starts_on->toDateString()} ".($grant->ends_on === null ? 'without a last day' : "to {$grant->ends_on->toDateString()}")
            .'. Given by '.$by($grant->givenBy).": \"{$grant->reason}\"."
            .($grant->ended_at === null ? '' : " Ended on {$grant->ended_at->toDateString()} ".match ($grant->end_kind) {
                KnowiiPlanEndKind::ByHand => 'by '.$by($grant->endedBy).": \"{$grant->end_reason}\".",
                KnowiiPlanEndKind::Replaced => 'because the same plan was given again.',
                default => 'after its last day.',
            });
    }
}
