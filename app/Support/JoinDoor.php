<?php

namespace App\Support;

use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiInviteLinkJoinState;
use App\Models\Community;
use App\Models\User;

/**
 * What an answer says where it asks a person to join a community (#1910, ADR 0044, "Who can join", points 4 and 8): `joins_paused_until`,
 * when nobody new can join for some days, or else `is_full`, when the plan of the community has no free place. A key is there only when it is
 * so, and only for a person who could join otherwise: a visitor, or an account that is no member and that no manager removed. The caller knows
 * whether there is a way to join at this place.
 *
 * It says no number and no reason, and it never decides what somebody reads.
 */
final class JoinDoor
{
    /**
     * @return array{joins_paused_until?: string, is_full?: true} To spread into the answer
     */
    public static function places(Community $community, ?User $reader): array
    {
        $paused = $community->joinsPausedUntil();
        if (($paused === null && ! PlanGate::isFull($community)) || ($reader !== null && InviteLinks::stateFor($reader, $community) !== KnowiiInviteLinkJoinState::Join)) {
            return [];
        }

        return $paused !== null ? ['joins_paused_until' => $paused->toIso8601ZuluString()] : ['is_full' => true];
    }

    /**
     * For a person who can leave: an open community that is full, or over its number, gives them no place when they come back, and nobody
     * comes back by themselves during a pause. The page says "at any time" only when it is so. A community by invitation says that they
     * need an invitation, whatever the places are.
     *
     * The page loads this part of itself again when the community changes and when somebody joins or leaves, and a key that is gone changes
     * nothing there. So the pause is always there, and it can be null. On an instance with plans `is_full` is there too, and it can be false.
     *
     * @param  ?User  $reader  The owner cannot leave
     * @return array{joins_paused_until: string|null, is_full?: bool}
     */
    public static function placesAfterALeave(Community $community, ?User $reader): array
    {
        $isAboutThem = $reader !== null && ! $reader->ownsCommunity($community) && $community->join_policy === KnowiiCommunityJoinPolicy::Open;

        return [
            'joins_paused_until' => $isAboutThem ? $community->joinsPausedUntil()?->toIso8601ZuluString() : null,
            ...Features::exists(KnowiiFeature::Plans) ? ['is_full' => $isAboutThem && PlanGate::isFull($community)] : [],
        ];
    }
}
