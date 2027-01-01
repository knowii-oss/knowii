<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\User;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * The words about what the plan of a community does not give (#1910). The owner and the admins read the name of the smallest plan that
 * has it, and the way to the page "Plan". Everybody else reads what to do, without a word about a plan.
 *
 * PlanGate asks whether it is closed. This class only says it.
 */
final class PlanRefusals
{
    // The name of a plan or of a community: the marks keep the direction of the sentence, whatever its letters are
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
     * A new cohort of a program (#2062)
     */
    public static function cohorts(Community $community, User $reader): PlanRefusalException
    {
        return self::refusal($community, $reader, static fn (string $plan): string => "Cohorts are in the plan {$plan}.", 'No plan of this site has cohorts. '.self::whoWrites($community, $reader),
            'This community cannot have new cohorts at the moment. Ask the owner or an admin.', KnowiiFeature::Cohorts);
    }

    /**
     * A cohort that is there and opens
     */
    public static function openCohort(Community $community, User $reader): PlanRefusalException
    {
        return self::cohort($community, $reader, 'This cohort cannot open:');
    }

    /**
     * A cohort that was opened and gets longer
     */
    public static function longerCohort(Community $community, User $reader): PlanRefusalException
    {
        return self::cohort($community, $reader, 'This cohort cannot get longer:');
    }

    private static function cohort(Community $community, User $reader, string $what): PlanRefusalException
    {
        return self::refusal($community, $reader, static fn (string $plan): string => "{$what} cohorts are in the plan {$plan}.", "{$what} no plan of this site has cohorts. ".self::whoWrites($community, $reader),
            "{$what} this community has no cohorts at the moment. Ask the owner or an admin.", KnowiiFeature::Cohorts);
    }

    /**
     * An event that gets a live room, or a place in the calendar of the rooms: a publication, or an event that is over and moves to a new
     * day. The field of the choice has the words too
     */
    public static function room(Community $community, User $reader): PlanRefusalException
    {
        $repair = 'Choose an address or a place';

        return self::refusal($community, $reader, static fn (string $plan): string => "Live rooms are in the plan {$plan}. {$repair}, or see the plans.",
            "No plan of this site has live rooms. {$repair}, or ".($community->owner_id === $reader->id ? 'write' : 'ask the owner to write').' to the team of this site.',
            self::isPersonal($community) ? "A personal community has no live rooms on this site. {$repair}." : "This community has no live rooms at the moment. {$repair}, or ask the owner or an admin.",
            KnowiiFeature::Rooms, 'has_room');
    }

    /**
     * The room of an event that has one, for a person who could open it
     *
     * @param  bool  $isOver  The event is over: another place helps nobody any more
     */
    public static function opening(Community $community, User $reader, bool $isOver): PlanRefusalException
    {
        $what = 'The room of this event cannot open:';
        $repair = 'Choose an address or a place';
        $forManagers = $isOver ? '' : " {$repair}, so that people know where to go.";
        $forHosts = $isOver ? ' Ask the owner or an admin.' : " {$repair}, or ask the owner or an admin.";

        return self::refusal($community, $reader, static fn (string $plan): string => "{$what} live rooms are in the plan {$plan}.{$forManagers}",
            "{$what} no plan of this site has live rooms.{$forManagers}",
            self::isPersonal($community) ? "{$what} a personal community has no live rooms on this site.".($isOver ? '' : " {$repair}.") : "{$what} this community has no live rooms at the moment.{$forHosts}",
            KnowiiFeature::Rooms);
    }

    /**
     * The recording of a live room (#1939), for a person who runs it
     */
    public static function recording(Community $community, User $reader): PlanRefusalException
    {
        $what = 'This session cannot be recorded:';

        return self::refusal($community, $reader, static fn (string $plan): string => "{$what} recordings are in the plan {$plan}.",
            "{$what} no plan of this site has recordings.",
            self::isPersonal($community) ? "{$what} a personal community has no recordings on this site." : "{$what} this community has no recordings at the moment. Ask the owner or an admin.",
            KnowiiFeature::Recordings);
    }

    /**
     * The same room, for a person who can only join it. It says nothing about the community
     *
     * @param  bool  $isOver  The event is over: another place helps nobody any more
     * @return array{message: string}
     */
    public static function closedRoom(bool $isOver): array
    {
        return ['message' => 'The room cannot open at the moment.'.($isOver ? '' : ' The host can choose another place for this event.')];
    }

    /**
     * A community that becomes private. Only the owner can do it, so nobody has an owner to ask
     */
    public static function private(Community $community, User $reader): PlanRefusalException
    {
        return self::noPrivacy($community, $reader, static fn (string $plan): string => "A private community is in the plan {$plan}.", 'private communities', 'This community cannot become private at the moment.', 'visibility');
    }

    /**
     * A community that people join by invitation only from now on, for its owner and its admins
     */
    public static function byInvitation(Community $community, User $reader): PlanRefusalException
    {
        return self::noPrivacy($community, $reader, static fn (string $plan): string => "A community by invitation only is in the plan {$plan}.", 'communities by invitation only', 'This community cannot be by invitation only at the moment.', 'join_policy');
    }

    /**
     * A new shared community that is private, by invitation, or whose request does not say that everybody can join it. Every account can ask
     * for one, so it names no plan. The form of the application asks for the right one, so these words are for a client of the API
     *
     * @param  'visibility'|'join_policy'  $field
     */
    public static function newCommunity(string $field): PlanRefusalException
    {
        return new PlanRefusalException('A new community here is open to everybody with an account. Send `visibility: public` and `join_policy: open`.', PlanRefusalException::NOT_AVAILABLE, field: $field);
    }

    /**
     * One more space, when the number of the plan is reached. Every space that is there stays
     */
    public static function spaces(Community $community, User $reader, int $used, int $most): PlanRefusalException
    {
        if (! self::readsThePlan($community, $reader)) {
            return new PlanRefusalException('This community cannot have more spaces at the moment. Ask the owner or an admin.', PlanRefusalException::LIMIT_REACHED);
        }
        $plan = self::planWithMore(KnowiiLimit::Spaces, $used);
        $message = match (true) {
            $most === 0 => ($plan === null ? 'No plan of this site has a place for one more space. '.self::whoWrites($community, $reader) : 'New spaces are in the plan '.sprintf(self::ISOLATED, $plan->name).'.')
                .($used === 0 ? '' : ' Every space that you have stays as it is.'),
            $used > $most => "You have {$used} spaces. The most is {$most} now. They stay as they are. For a new one, ".self::whatHelps($community, $reader, $plan),
            $most === 1 => 'The one space is in use. It stays as it is. For one more, '.self::whatHelps($community, $reader, $plan),
            default => "All {$most} spaces are in use. They stay as they are. For one more, ".self::whatHelps($community, $reader, $plan),
        };

        return new PlanRefusalException($message, PlanRefusalException::LIMIT_REACHED, ['limit' => KnowiiLimit::Spaces->value, 'used' => $used, 'most' => $most, ...self::planOf($community, $plan)]);
    }

    /**
     * A full community, for a person who wants to join it: no number and no plan. WARNING: the same words as fullInWords() of
     * membership-texts.ts
     *
     * @param  bool  $hasLink  The person has an invite link, so there is somebody to ask
     */
    public static function full(Community $community, bool $hasLink): PlanRefusalException
    {
        return new PlanRefusalException(self::isFull($community).'. You can join when there is a place.'.($hasLink ? ' Ask the person who sent you this link.' : ''), PlanRefusalException::LIMIT_REACHED);
    }

    /**
     * The same for a person with an invitation, who keeps it
     *
     * @param  CarbonInterface  $until  The end of the invitation. An invitation ends at an hour, and not at the end of a day
     */
    public static function fullForInvited(Community $community, User $person, CarbonInterface $until): PlanRefusalException
    {
        $end = AccessLength::inWords($until, NotificationMailChoices::zoneOf($person), true);

        return new PlanRefusalException(self::isFull($community).". Your invitation works until {$end}. Open its link again when there is a place, or ask the person who invited you.", PlanRefusalException::LIMIT_REACHED);
    }

    /**
     * A full community, for the people who can invite somebody. Everybody who is in stays
     */
    public static function members(Community $community, User $reader, int $used, int $most): PlanRefusalException
    {
        if (! self::readsThePlan($community, $reader)) {
            return new PlanRefusalException(self::isFull($community).': nobody new can join. Ask the owner or an admin.', PlanRefusalException::LIMIT_REACHED);
        }
        $plan = self::planWithMore(KnowiiLimit::Members, $used);
        [$people, $places] = [number_format($used), number_format($most)];
        $message = match (true) {
            $used > $most => "You have {$people} members. The most is {$places} now. Nobody new can join, and everybody who is in stays.",
            // The owner alone
            $most === 1 => 'The one place for members is in use. Nobody new can join.',
            default => "All {$places} places for members are in use. Nobody new can join, and everybody who is in stays.",
        };

        return new PlanRefusalException("{$message} For more, ".self::whatHelps($community, $reader, $plan), PlanRefusalException::LIMIT_REACHED, ['limit' => KnowiiLimit::Members->value, 'used' => $used, 'most' => $most, ...self::planOf($community, $plan)]);
    }

    /**
     * One more admin or moderator, when the number of the plan is reached. Everybody who has a role keeps it
     */
    public static function team(Community $community, User $reader, int $used, int $most): PlanRefusalException
    {
        if (! self::readsThePlan($community, $reader)) {
            return new PlanRefusalException('This community cannot have more admins and moderators at the moment. Ask the owner or an admin.', PlanRefusalException::LIMIT_REACHED, field: 'role');
        }
        $plan = self::planWithMore(KnowiiLimit::Team, $used);
        $message = match (true) {
            $most === 0 => ($plan === null ? 'No plan of this site has a place for one more admin or moderator. '.self::whoWrites($community, $reader) : 'New admins and moderators are in the plan '.sprintf(self::ISOLATED, $plan->name).'.')
                .($used === 0 ? '' : ' Everybody who has a role keeps it.'),
            $used > $most => "You have {$used} admins and moderators. The most is {$most} now. Everybody keeps the role. For more, ".self::whatHelps($community, $reader, $plan),
            $most === 1 => 'The one place for admins and moderators is in use. That person keeps the role. For more, '.self::whatHelps($community, $reader, $plan),
            default => "All {$most} places for admins and moderators are in use. Everybody keeps the role. For more, ".self::whatHelps($community, $reader, $plan),
        };

        return new PlanRefusalException($message, PlanRefusalException::LIMIT_REACHED, ['limit' => KnowiiLimit::Team->value, 'used' => $used, 'most' => $most, ...self::planOf($community, $plan)], 'role');
    }

    /**
     * The words of a refusal on a page, before a press, with the way to the plans when one helps
     *
     * @return array{message: string, plan_url?: string}
     */
    public static function noticeOf(PlanRefusalException $refusal, string $more = ''): array
    {
        $url = $refusal->getMetadata()['plan_url'] ?? null;

        return ['message' => $refusal->getMessage().$more, ...is_string($url) ? ['plan_url' => $url] : []];
    }

    /**
     * The programs on a page, before a press: what does not work, and what still does
     *
     * @param  KnowiiPlanGate::Programs|KnowiiPlanGate::Steps  $gate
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
        $keeps = $gate === KnowiiPlanGate::Programs && isset($refusal->getMetadata()['plan_url']) && $community->programs()->exists();

        return self::noticeOf($refusal, $keeps ? ' The programs that you have stay as they are.' : '');
    }

    private static function noPrograms(Community $community, User $reader, string $withoutAPlan): PlanRefusalException
    {
        return self::refusal($community, $reader, static fn (string $plan): string => "Programs are in the plan {$plan}.", 'No plan of this site has programs. '.self::whoWrites($community, $reader), $withoutAPlan);
    }

    /**
     * @param  callable(string): string  $inAPlan  With the name of the plan
     * @param  string  $what  After "No plan of this site has"
     */
    private static function noPrivacy(Community $community, User $reader, callable $inAPlan, string $what, string $withoutAPlan, string $field): PlanRefusalException
    {
        return self::refusal($community, $reader, $inAPlan, "No plan of this site has {$what}. ".self::whoWrites($community, $reader), $withoutAPlan, null, $field);
    }

    /**
     * @param  callable(string): string  $inAPlan  With the name of the plan
     * @param  KnowiiFeature|null  $feature  Null: the rule `private` of a plan, which is no feature of the instance
     */
    private static function refusal(Community $community, User $reader, callable $inAPlan, string $inNoPlan, string $withoutAPlan, ?KnowiiFeature $feature = KnowiiFeature::Programs, ?string $field = null): PlanRefusalException
    {
        if (! self::readsThePlan($community, $reader)) {
            return new PlanRefusalException($withoutAPlan, PlanRefusalException::NOT_AVAILABLE, field: $field);
        }
        $plan = $feature === null ? Plans::smallestPrivate() : Plans::smallestWith($feature);

        return new PlanRefusalException($plan === null ? $inNoPlan : $inAPlan(sprintf(self::ISOLATED, $plan->name)), PlanRefusalException::PLAN_REQUIRED, ['feature' => $feature->value ?? 'private', ...self::planOf($community, $plan)], $field);
    }

    /**
     * Nobody reads the plan of a personal community, and there is no owner to ask: it has the features of the first plan
     */
    private static function isPersonal(Community $community): bool
    {
        return $community->visibility === KnowiiCommunityVisibility::Personal;
    }

    /**
     * The smallest plan that helps, with the way to the page "Plan". Without one, no page helps
     *
     * @return array{plan: string|null, plan_url?: string}
     */
    private static function planOf(Community $community, ?Plan $plan): array
    {
        return $plan === null ? ['plan' => null] : ['plan' => $plan->key, 'plan_url' => route('communities.plan', ['communitySlug' => $community->slug])];
    }

    /**
     * The smallest plan with a place for one more. A plan whose number is too small helps nobody
     */
    private static function planWithMore(KnowiiLimit $limit, int $used): ?Plan
    {
        return array_find(Plans::all(), static fn (Plan $one): bool => (Features::limitOfPlan($one, $limit) ?? PHP_INT_MAX) > $used);
    }

    private static function isFull(Community $community): string
    {
        return sprintf(self::ISOLATED, $community->name).' is full at the moment';
    }

    /**
     * Whether this person, with this token, can read the page "Plan": then a refusal can name one
     */
    private static function readsThePlan(Community $community, User $reader): bool
    {
        return InvitationGrants::tokenAllows($reader, 'communities:read') && Gate::forUser($reader)->allows('viewPlan', $community);
    }

    /**
     * The end of a sentence about one more of something. WARNING: the same words as limitHelp() of plan-words.ts
     */
    private static function whatHelps(Community $community, User $reader, ?Plan $plan): string
    {
        return $plan === null ? lcfirst(self::whoWrites($community, $reader)) : 'you need a larger plan.';
    }

    private static function whoWrites(Community $community, User $reader): string
    {
        return $community->owner_id === $reader->id ? 'Write to the team of this site.' : 'The owner can write to the team of this site.';
    }
}
