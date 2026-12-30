<?php

namespace App\Support;

use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiInviteLinkJoinState;
use App\Models\Community;
use App\Models\User;

/**
 * What an answer says where it asks a person to join a community (#1910, ADR 0044, "Who can join", point 4): `is_full`, when the plan of the
 * community has no free place. The key is there only when it is true, and only for a person who could join otherwise: a visitor, or an account
 * that is no member and that no manager removed. The caller knows whether there is a way to join at this place.
 *
 * It says no number, and it never decides what somebody reads.
 */
final class JoinDoor
{
    /**
     * @return array{is_full?: true} To spread into the answer
     */
    public static function places(Community $community, ?User $reader): array
    {
        return PlanGate::isFull($community) && ($reader === null || InviteLinks::stateFor($reader, $community) === KnowiiInviteLinkJoinState::Join) ? ['is_full' => true] : [];
    }

    /**
     * For a person who can leave: an open community that is full, or over its number, gives them no place when they come back. The page
     * says "at any time" only when there is a place. A community by invitation says that they need an invitation, whatever the places are.
     *
     * The page loads this part of itself again when somebody joins or leaves, and a key that is gone changes nothing there. So on an
     * instance with plans the key is always there, and it can be false.
     *
     * @param  ?User  $reader  The owner cannot leave
     * @return array{is_full?: bool}
     */
    public static function placesAfterALeave(Community $community, ?User $reader): array
    {
        return Features::exists(KnowiiFeature::Plans)
            ? ['is_full' => $reader !== null && ! $reader->ownsCommunity($community) && $community->join_policy === KnowiiCommunityJoinPolicy::Open && PlanGate::isFull($community)]
            : [];
    }
}
