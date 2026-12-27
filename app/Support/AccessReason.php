<?php

namespace App\Support;

use App\Enums\KnowiiAccessReasonKind;

/**
 * One reason to give a person an access group (#1452, ADR 0088), for AccessGroupMemberships::give(). It starts now and has no
 * end.
 */
final readonly class AccessReason
{
    private function __construct(
        public KnowiiAccessReasonKind $kind,
        public ?int $grantedById = null,
        public ?int $inviteLinkId = null,
    ) {}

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
}
