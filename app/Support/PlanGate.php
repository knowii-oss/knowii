<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiPlanGate;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\Plans\Plans;
use Carbon\CarbonInterface;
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
    /**
     * @param  Community  $community  The row of now, which the lock holds: an action that changes the community changes this one
     */
    private function __construct(public Community $community) {}

    /**
     * The community, locked until the end of the transaction: first, before each other row. With plans, the end of a plan and this
     * action come one after the other. Without plans, the lock is the one of every insert, and nobody waits.
     *
     * @param  bool  $isAlone  The action also needs that no other one adds a row to the community meanwhile: `for update`. One lock with
     *                         its full strength, because two actions that make theirs stronger later can wait for each other
     * @param  bool  $asksRight  The action asks for a right on this row: a change of a right waits, also without plans (RightOfNow::hold)
     */
    public static function lockForPlan(Community $community, bool $isAlone = false, bool $asksRight = false): self
    {
        $strength = match (true) {
            $isAlone => 'for update',
            Features::exists(KnowiiFeature::Plans) => 'for no key update',
            $asksRight => 'for share',
            default => 'for key share',
        };

        return self::lock($community, $strength);
    }

    /**
     * The same for an action that counts what is there: with and without plans, two of them come one after the other, so the second one
     * counts the row of the first one. A post and a comment do not wait. An accepted invitation and an invite link take it, and the
     * removal of a member too: a person who joins at that moment is a member already, or finds the block of the removal
     */
    public static function lockToCount(Community $community): self
    {
        return self::lock($community, 'for no key update');
    }

    /**
     * The same for an action that changes the community itself: its right, its plan and what it was before are the ones of now, also
     * without plans. The change takes this lock anyway
     */
    public static function lockToChange(Community $community): self
    {
        return self::lock($community, 'for no key update');
    }

    /**
     * A new program, also from a course
     *
     * @throws PlanRefusalException
     */
    public function programs(User $person): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Programs)) {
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
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Programs)) {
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
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Programs)) {
            throw PlanRefusals::steps($this->community, $person);
        }
    }

    /**
     * A new cohort of a program (#2062)
     *
     * @throws PlanRefusalException
     */
    public function cohorts(User $person): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Cohorts)) {
            throw PlanRefusals::cohorts($this->community, $person);
        }
    }

    /**
     * A cohort that opens, also one that was closed. One that is open goes on to the last day that it has, also when the plan ends
     *
     * @throws PlanRefusalException
     */
    public function openCohort(User $person): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Cohorts)) {
            throw PlanRefusals::openCohort($this->community, $person);
        }
    }

    /**
     * A cohort that was opened and gets a later last day, or more days in all. Without the plan it goes on to the last day that it had
     *
     * @throws PlanRefusalException
     */
    public function longerCohort(User $person): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Cohorts)) {
            throw PlanRefusals::longerCohort($this->community, $person);
        }
    }

    /**
     * One more space. Take the gate with lockToCount(): two new spaces come one after the other then, and each one counts the one before
     *
     * @throws PlanRefusalException
     */
    public function space(User $person): void
    {
        $full = self::fullSpaces($this->community);
        if ($full !== null) {
            throw PlanRefusals::spaces($this->community, $person, $full['used'], $full['most']);
        }
    }

    /**
     * One more member, who comes by themselves. Every person who is not a member yet asks, after each other rule of the join: a person who
     * could not join does not hear that the community is full.
     *
     * The refusal is a value: the action ends its transaction with it, and throws it after the commit. An exception in the transaction would
     * take back the message to the managers.
     *
     * @param  bool  $hasLink  The person has an invite link, so there is somebody to ask
     */
    #[\NoDiscard('The refusal of the plan ends the join')]
    public function member(bool $hasLink = false): ?PlanRefusalException
    {
        return $this->isFullNow() ? PlanRefusals::full($this->community, $hasLink) : null;
    }

    /**
     * One more member, who has an invitation. It is not used up. The refusal is a value too
     *
     * @param  CarbonInterface  $until  The end of the invitation
     */
    #[\NoDiscard('The refusal of the plan ends the join')]
    public function invited(User $person, CarbonInterface $until): ?PlanRefusalException
    {
        return $this->isFullNow() ? PlanRefusals::fullForInvited($this->community, $person, $until) : null;
    }

    /**
     * After the row of the new member: the managers hear that the community is nearly full, or full (MemberAlerts)
     */
    public function joined(): void
    {
        MemberAlerts::check($this->community);
    }

    /**
     * The managers hear it too when a person finds no place: the plan can have got a smaller number, and nobody joins after that
     */
    private function isFullNow(): bool
    {
        if (! self::isFull($this->community)) {
            return false;
        }
        MemberAlerts::check($this->community);

        return true;
    }

    /**
     * Whether nobody new can join. Without a lock, for a page or an email that asks a person to join: the join asks again. It reads no
     * more members than the plan has places
     */
    public static function isFull(Community $community): bool
    {
        $most = Features::limit($community, KnowiiLimit::Members);

        return $most !== null && CommunityUse::hasMembers($community, $most);
    }

    /**
     * One more admin or moderator: a member who gets the role, or an invitation with it. Take the gate with lockToCount() to give the role:
     * two of them come one after the other then. A person who has a role of the team never asks
     *
     * @throws PlanRefusalException
     */
    public function team(User $person): void
    {
        $full = self::fullTeam($this->community);
        if ($full !== null) {
            throw PlanRefusals::team($this->community, $person, $full['used'], $full['most']);
        }
    }

    /**
     * How many more admins and moderators the plan has a place for, or null: no limit. For an act that goes on without one: an invitation
     * makes a member then, and a file refuses its other rows
     */
    public function freeTeam(): ?int
    {
        return self::freeTeamNow($this->community);
    }

    /**
     * The same without a lock, for the preview of a file: "Send" asks again
     */
    public static function freeTeamNow(Community $community): ?int
    {
        $most = Features::limit($community, KnowiiLimit::Team);

        return $most === null ? null : max(0, $most - CommunityUse::team($community));
    }

    /**
     * Whether the owner has a place in the team after they give the community to a person with this role. An admin or a moderator who
     * becomes the owner leaves their place to them, also in a team over its number. After a member it takes a free one. The transfer goes
     * on without a place: the owner before becomes a member then, and reads it before
     */
    public function keepsTeamPlace(KnowiiCommunityMemberRole $newOwner): bool
    {
        return self::keepsTeamPlaceNow($this->community, $newOwner);
    }

    /**
     * The same without a lock, for the question to a new owner and for the page that shows it: the yes asks again
     */
    public static function keepsTeamPlaceNow(Community $community, KnowiiCommunityMemberRole $newOwner): bool
    {
        return $newOwner !== KnowiiCommunityMemberRole::Member || self::freeTeamNow($community) !== 0;
    }

    /**
     * The community becomes private. One that is private stays private on every plan, so it asks nothing
     *
     * @throws PlanRefusalException
     */
    public function private(User $person): void
    {
        if ($this->community->visibility !== KnowiiCommunityVisibility::Private && ! Features::canBePrivate($this->community)) {
            throw PlanRefusals::private($this->community, $person);
        }
    }

    /**
     * People need an invitation to join from now on. A community where they need one already asks nothing
     *
     * @throws PlanRefusalException
     */
    public function byInvitation(User $person): void
    {
        if ($this->community->joinPolicy() !== KnowiiCommunityJoinPolicy::Invitation && ! Features::canBePrivate($this->community)) {
            throw PlanRefusals::byInvitation($this->community, $person);
        }
    }

    /**
     * What a new shared community is on this instance, or null: the person chooses. A new community starts on the first plan of the file,
     * so this asks no community and needs no lock
     *
     * @return array{visibility: string, join_policy: string}|null
     */
    public static function newCommunity(): ?array
    {
        return ! Features::exists(KnowiiFeature::Plans) || Plans::first()->private ? null
            : ['visibility' => KnowiiCommunityVisibility::Public->value, 'join_policy' => KnowiiCommunityJoinPolicy::Open->value];
    }

    /**
     * A new shared community. The request says itself that everybody can join it: nothing becomes open in silence
     *
     * @param  string|null  $joinPolicy  Null: the request does not say who can join
     *
     * @throws PlanRefusalException
     */
    public static function forNewCommunity(string $visibility, ?string $joinPolicy): void
    {
        $only = self::newCommunity();
        if ($only !== null && ['visibility' => $visibility, 'join_policy' => $joinPolicy] !== $only) {
            throw PlanRefusals::newCommunity($visibility === $only['visibility'] ? 'join_policy' : 'visibility');
        }
    }

    /**
     * An event that gets a live room, or a place in the calendar of the rooms that it did not have: a new event, a publication, or an
     * event that is over and gets a time that is still to come. A copy is a draft and keeps the choice: its publication asks
     *
     * @throws PlanRefusalException
     */
    public function room(User $person): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Rooms)) {
            throw PlanRefusals::room($this->community, $person);
        }
    }

    /**
     * A new session of the live room of an event. A session that is open goes on, also when the plan ends
     *
     * @param  bool  $isOver  The event is over, and its room could still open for some time
     *
     * @throws PlanRefusalException
     */
    public function opening(User $person, bool $isOver): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Rooms)) {
            throw PlanRefusals::opening($this->community, $person, $isOver);
        }
    }

    /**
     * A new recording of a live room (#1939). One that runs goes on, also when the plan ends
     *
     * @throws PlanRefusalException
     */
    public function recording(User $person): void
    {
        if (self::isOnlyInALargerPlan($this->community, KnowiiFeature::Recordings)) {
            throw PlanRefusals::recording($this->community, $person);
        }
    }

    /**
     * Why a person who runs the room cannot record it, or null when the plan does not refuse it. Without a lock, because the start asks again
     *
     * @return array{message: string, plan_url?: string}|null
     */
    public static function cannotRecord(Community $community, User $reader): ?array
    {
        return self::isOnlyInALargerPlan($community, KnowiiFeature::Recordings) ? PlanRefusals::noticeOf(PlanRefusals::recording($community, $reader)) : null;
    }

    /**
     * Why the live room of an event cannot open, in the words for this reader, or null when it can. For a room without an open session.
     * Without a lock, because the opening asks again
     *
     * @param  bool  $canOpen  The reader could open it. Everybody else reads one sentence without the reason
     * @param  bool  $isOver  The event is over
     * @return array{message: string, plan_url?: string}|null
     */
    public static function cannotOpen(Community $community, User $reader, bool $canOpen, bool $isOver): ?array
    {
        if (! self::isOnlyInALargerPlan($community, KnowiiFeature::Rooms)) {
            return null;
        }

        return $canOpen ? PlanRefusals::noticeOf(PlanRefusals::opening($community, $reader, $isOver)) : PlanRefusals::closedRoom($isOver);
    }

    /**
     * The prop `closed_gates` of a page: what the plan does not give, before a person presses something. Without a lock, because the
     * action asks again. Null: nothing is closed for this person now. A person who can do none of the acts has no such prop, as on an
     * instance without plans: the page does not say that the instance has some.
     *
     * @return array{closed_gates?: Closure(): (array<string, array{message: string, plan_url?: string, is_over?: true}>|null)}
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
                $notice = self::notice($community, $reader, $gate);
                if ($notice !== null) {
                    $closed[$gate->value] = $notice;
                }
            }

            return $closed === [] ? null : $closed;
        }];
    }

    /**
     * @param  'for update'|'for no key update'|'for share'|'for key share'  $strength
     */
    private static function lock(Community $community, string $strength): self
    {
        return new self(Community::query()->whereKey($community->id)->lock($strength)->firstOrFail());
    }

    /**
     * @return array{message: string, plan_url?: string, is_over?: true}|null
     */
    private static function notice(Community $community, User $reader, KnowiiPlanGate $gate): ?array
    {
        if ($gate === KnowiiPlanGate::Spaces) {
            $full = self::fullSpaces($community);

            return $full === null ? null : PlanRefusals::noticeOf(PlanRefusals::spaces($community, $reader, $full['used'], $full['most']));
        }
        if ($gate === KnowiiPlanGate::Members) {
            $most = Features::limit($community, KnowiiLimit::Members);
            $used = $most === null ? 0 : CommunityUse::members($community);

            return $most === null || $used < $most ? null : PlanRefusals::noticeOf(PlanRefusals::members($community, $reader, $used, $most));
        }
        if ($gate === KnowiiPlanGate::Team) {
            $full = self::fullTeam($community);

            // Over the number, a role that somebody takes away cannot come back: the page asks before it
            return $full === null ? null : [...PlanRefusals::noticeOf(PlanRefusals::team($community, $reader, $full['used'], $full['most'])), ...$full['used'] > $full['most'] ? ['is_over' => true] : []];
        }
        if ($gate === KnowiiPlanGate::Rooms) {
            return self::isOnlyInALargerPlan($community, KnowiiFeature::Rooms) ? PlanRefusals::noticeOf(PlanRefusals::room($community, $reader)) : null;
        }
        if ($gate === KnowiiPlanGate::Cohorts) {
            return self::isOnlyInALargerPlan($community, KnowiiFeature::Cohorts) ? PlanRefusals::noticeOf(PlanRefusals::cohorts($community, $reader)) : null;
        }
        // Also for a community that is private, or by invitation, already: the question before it opens says that there is no way back
        if ($gate === KnowiiPlanGate::Private || $gate === KnowiiPlanGate::Invitation) {
            return Features::canBePrivate($community) ? null
                : PlanRefusals::noticeOf($gate === KnowiiPlanGate::Private ? PlanRefusals::private($community, $reader) : PlanRefusals::byInvitation($community, $reader));
        }

        return self::isOnlyInALargerPlan($community, KnowiiFeature::Programs) ? PlanRefusals::notice($community, $reader, $gate) : null;
    }

    /**
     * The numbers when the plan gives no more spaces, or null. At the most of the platform, whatever the plan is, no larger one helps:
     * CreateSpace has words of its own for it
     *
     * @return array{used: int, most: int}|null
     */
    private static function fullSpaces(Community $community): ?array
    {
        $most = Features::limit($community, KnowiiLimit::Spaces);
        if ($most === null) {
            return null;
        }
        $used = CommunityUse::spaces($community);

        return $used >= $most && $used < Constants::MAX_SPACES_PER_COMMUNITY ? ['used' => $used, 'most' => $most] : null;
    }

    /**
     * The numbers when the plan gives no more admins and moderators, or null
     *
     * @return array{used: int, most: int}|null
     */
    private static function fullTeam(Community $community): ?array
    {
        $most = Features::limit($community, KnowiiLimit::Team);
        if ($most === null) {
            return null;
        }
        $used = CommunityUse::team($community);

        return $used >= $most ? ['used' => $used, 'most' => $most] : null;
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
            KnowiiPlanGate::Programs, KnowiiPlanGate::Steps, KnowiiPlanGate::Cohorts => Gate::forUser($reader)->allows('manage', [Program::class, $community]),
            // No plan limits a personal community
            KnowiiPlanGate::Spaces => $community->visibility !== KnowiiCommunityVisibility::Personal && Gate::forUser($reader)->allows('manageSpaces', $community),
            // The people who can invite somebody
            KnowiiPlanGate::Members => $community->visibility !== KnowiiCommunityVisibility::Personal && Gate::forUser($reader)->allows('addCommunityMember', $community),
            // The people who can give a role of the team. A moderator can give none
            KnowiiPlanGate::Team => $community->visibility !== KnowiiCommunityVisibility::Personal && CommunityRoles::canGrant($reader, $community, KnowiiCommunityMemberRole::Moderator),
            // A personal community stays personal, and nobody joins it
            KnowiiPlanGate::Private => $community->visibility !== KnowiiCommunityVisibility::Personal && Gate::forUser($reader)->allows('update', $community),
            KnowiiPlanGate::Invitation => $community->visibility !== KnowiiCommunityVisibility::Personal && Gate::forUser($reader)->allows('manageJoinPolicy', $community),
            // The form of an event is for the people who can save it, and its controller knows which of them needs the notice
            KnowiiPlanGate::Rooms => true,
        };
    }
}
