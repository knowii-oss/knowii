<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\OwnershipOffer;
use App\Models\User;

/**
 * The question of the owner of a community to a member: "Do you want to become the owner?" (#1910, ADR 0035). The one place that says
 * whether it is open. It ends after OWNERSHIP_QUESTION_DAYS days, and when its owner is not the owner of the community any more. A person
 * who leaves, or who is removed, loses it (Community::removeUser()), and a new password of the owner ends it (endOf()).
 *
 * Only the two people read it. Everybody else gets the answer of a community without a question.
 */
final class OwnershipOffers
{
    /**
     * The open question of the community. An action gives the community of its lock
     */
    public static function open(Community $community): ?OwnershipOffer
    {
        return OwnershipOffer::query()
            ->where('community_id', $community->id)
            ->where('owner_id', $community->owner_id)
            ->where('ends_at', '>', now())
            ->first();
    }

    /**
     * The open question for a reader: the owner who asks, or the person who is asked
     */
    public static function for(User $reader, Community $community): ?OwnershipOffer
    {
        $offer = self::open($community);

        return $offer !== null && in_array($reader->id, [$offer->owner_id, $offer->user_id], true) ? $offer : null;
    }

    /**
     * The same without a lock, for the page and the API: the yes asks again
     */
    public static function refusalNow(OwnershipOffer $offer, User $person): ?string
    {
        $role = CommunityMember::query()->where('community_id', $offer->community_id)->where('user_id', $person->id)->first()?->role;

        return self::refusal($offer, $person, PlanGate::keepsTeamPlaceNow($offer->community, $role ?? KnowiiCommunityMemberRole::Member));
    }

    /**
     * Why the person who is asked cannot say yes now, in words for this person, or null. The question stays open: each reason can go away
     * before its end
     *
     * @param  bool  $keepsPlace  The team has a place for the owner before
     */
    public static function refusal(OwnershipOffer $offer, User $person, bool $keepsPlace): ?string
    {
        if (! $person->hasVerifiedEmail()) {
            return 'Confirm your email address first.';
        }
        $limit = OwnedCommunities::messageFor($person);
        if ($limit !== null) {
            return $limit.' You can say yes when you own fewer.';
        }
        if (! $keepsPlace && ! $offer->accept_member_role) {
            // The name of a person can have another direction than the sentence
            return "The team has no free place for \u{2068}{$offer->owner->name}\u{2069} at the moment. Ask them to take the question back and to ask you again.";
        }

        return null;
    }

    /**
     * Ends each question that this account asked: a question holds as long as the password that confirmed it. In the transaction that writes
     * a new password, with the row of the account locked
     */
    public static function endOf(User $owner): void
    {
        OwnershipOffer::query()->where('owner_id', $owner->id)->delete();
    }
}
