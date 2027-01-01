<?php

namespace App\Support;

use App\Enums\KnowiiAccessReasonKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * One reason to give a person an access group (#1452, ADR 0088), for AccessGroupMemberships::give(). It starts now and has no
 * end, unless startingAt(), until() or forDays() say something else.
 */
final readonly class AccessReason
{
    private function __construct(
        public KnowiiAccessReasonKind $kind,
        public ?int $grantedById = null,
        public ?int $inviteLinkId = null,
        public ?CarbonImmutable $startsAt = null,
        public ?CarbonImmutable $endsAt = null,
        /** Whether the giver chose the end, also "no end": then a reason that is there already gets this end */
        public bool $choosesTheEnd = false,
        /** A length in days from now. A person gets one length for each group */
        public ?int $days = null,
        /** The cohort that owns the group, for the reason `cohort` only */
        public ?int $cohortId = null,
    ) {}

    /** Null: now */
    public function startingAt(?CarbonInterface $start): self
    {
        return new self($this->kind, $this->grantedById, $this->inviteLinkId, self::seconds($start), $this->endsAt, $this->choosesTheEnd, $this->days, $this->cohortId);
    }

    /** Null: no end */
    public function until(?CarbonInterface $end): self
    {
        return new self($this->kind, $this->grantedById, $this->inviteLinkId, $this->startsAt, self::seconds($end), true, cohortId: $this->cohortId);
    }

    /**
     * For a number of days, until the end of the last one in the time zone of the person. Null: no end, which also takes away
     * the end of the same reason that is there already
     */
    public function forDays(?int $days): self
    {
        return $days === null
            ? $this->until(null)
            : new self($this->kind, $this->grantedById, $this->inviteLinkId, $this->startsAt, days: $days, cohortId: $this->cohortId);
    }

    /** The columns keep whole seconds, and the database rounds */
    private static function seconds(?CarbonInterface $moment): ?CarbonImmutable
    {
        return $moment === null ? null : CarbonImmutable::instance($moment)->utc()->startOfSecond();
    }

    /** A manager adds the person, on the screen or with the API */
    public static function manual(int $granterId): self
    {
        return new self(KnowiiAccessReasonKind::Manual, $granterId);
    }

    /** The person accepts an invitation with the group. Null: the account of the sender is gone, or the invitation is older than the record of its sender */
    public static function invitation(?int $senderId): self
    {
        return new self(KnowiiAccessReasonKind::Invitation, $senderId);
    }

    /** The person joins through an invite link that gives the group */
    public static function inviteLink(int $linkId): self
    {
        return new self(KnowiiAccessReasonKind::InviteLink, inviteLinkId: $linkId);
    }

    /** The managers marked the group for every new member (ADR 0083) */
    public static function newMember(): self
    {
        return new self(KnowiiAccessReasonKind::NewMember);
    }

    /** An entitlement of an external account gives the group (ADR 0047) */
    public static function rule(): self
    {
        return new self(KnowiiAccessReasonKind::Rule);
    }

    /** The person is a host of the cohort, or one of its people (ADR 0108). Only for the group that the cohort owns */
    public static function cohort(int $cohortId): self
    {
        return new self(KnowiiAccessReasonKind::Cohort, cohortId: $cohortId);
    }
}
