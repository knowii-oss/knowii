<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiNotificationKind;
use App\Events\Communities\OwnershipOfferChanged;
use App\Jobs\TellAboutOwnershipOffer;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Notification;
use App\Models\OwnershipOffer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The question of the owner of a community to a member: "Do you want to become the owner?" (#1910, ADR 0035). The one place that says
 * whether it is open. It ends after OWNERSHIP_QUESTION_DAYS days, and when its owner is not the owner of the community any more. A person
 * who leaves, or who is removed, loses it (Community::removeUser()), and a new password of the owner ends it (endOf()).
 *
 * The row of a question that was taken back goes. The one of a no and of a question without an answer stays, for the settings of the
 * owner, until the next question or the daily deletion (OWNERSHIP_ENDS_DAYS). An end without an answer gives the owner one message
 * (tell()). The one of a yes stays as long, for the line of the new owner (answeredYes()).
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
        return self::openOf($community->owner_id)->where('community_id', $community->id)->first();
    }

    /**
     * Whom an owner asks now: the name of each person, by the id of the community
     *
     * @return array<int, string>
     */
    public static function askedBy(User $owner): array
    {
        return self::openOf($owner->id)->whereIn('community_id', $owner->ownedCommunities()->select('id'))->with('member')->get()
            ->mapWithKeys(static fn (OwnershipOffer $offer): array => $offer->member === null ? [] : [$offer->community_id => $offer->member->name])->all();
    }

    /**
     * @return Builder<OwnershipOffer>
     */
    private static function openOf(int $ownerId): Builder
    {
        return OwnershipOffer::query()->where('owner_id', $ownerId)->whereNotNull('user_id')->where('ends_at', '>', now());
    }

    /**
     * How the last question of this owner ended, a no or no answer, until they ask again
     */
    public static function ended(User $owner, Community $community): ?OwnershipOffer
    {
        return $community->owner_id !== $owner->id ? null : OwnershipOffer::query()->where('owner_id', $owner->id)->where('community_id', $community->id)
            ->where(static fn (Builder $over) => $over->whereNull('user_id')->orWhere('ends_at', '<=', now()))->first();
    }

    /**
     * The open question for a reader, with its two people: the owner who asks, or the person who is asked. When the account of the person who is
     * asked goes at this moment, there is no question any more
     */
    public static function for(User $reader, Community $community): ?OwnershipOffer
    {
        $offer = self::open($community);
        if ($offer === null || ! in_array($reader->id, [$offer->owner_id, $offer->user_id], true)) {
            return null;
        }

        return $offer->loadMissing(['owner', 'member'])->member === null ? null : $offer;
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
        self::endNow(self::openOf($owner->id));
    }

    /**
     * Ends each question to this account: in one community that it leaves, or in all of them when the account goes
     */
    public static function endFor(User $member, ?Community $community = null): void
    {
        self::endNow(OwnershipOffer::query()->where('user_id', $member->id)->where('ends_at', '>', now())
            ->when($community !== null, static fn (Builder $offers) => $offers->where('community_id', $community?->id)));
    }

    /**
     * No answer comes any more. The two people hear it after the commit, on the queue: a message needs the lock of the account of the
     * owner, and the caller holds others already
     *
     * @param  Builder<OwnershipOffer>  $open
     */
    private static function endNow(Builder $open): void
    {
        foreach ($open->orderBy('id')->get() as $offer) {
            $offer->update(['ends_at' => now()]);
            TellAboutOwnershipOffer::dispatch($offer->id);
        }
    }

    /**
     * The two people read the question again on the page that they have open
     */
    public static function changed(OwnershipOffer $offer, Community $community): void
    {
        foreach (array_filter([$offer->owner, $offer->member]) as $person) {
            OwnershipOfferChanged::dispatch($person->cuid, $community->cuid);
        }
    }

    /**
     * Each question whose time is over, and that the owner does not know about
     *
     * @return int How many owners were told
     */
    public static function tellAll(): int
    {
        return self::untold()->orderBy('id')->limit(500)->pluck('id')->filter(static fn ($id): bool => is_int($id) && self::tell($id))->count();
    }

    /**
     * One question that ended without an answer: the message to the owner, one time, also when two runs meet. The community comes first,
     * then the account and the question, as in every act. A new owner has nothing to read
     */
    public static function tell(int $offerId): bool
    {
        [$offer, $line] = DB::transaction(static function () use ($offerId): array {
            $of = OwnershipOffer::query()->whereKey($offerId)->first();
            $community = $of === null ? null : Community::query()->whereKey($of->community_id)->lock('for key share')->first();
            User::query()->whereKey($of?->owner_id)->lock('for no key update')->first(['id']);
            $offer = self::untold()->whereKey($offerId)->lockForUpdate()->first();
            if ($offer === null || $community === null) {
                return [null, null];
            }
            $offer->update(['told_at' => now()]);

            return [$offer, $community->owner_id !== $offer->owner_id ? null : Notification::query()->create([
                'user_id' => $offer->owner_id,
                'community_id' => $community->id,
                'kind' => KnowiiNotificationKind::OwnershipUnanswered,
                'ownership_offer_id' => $offer->id,
                'dedupe_key' => KnowiiNotificationKind::OwnershipUnanswered->value.':'.$offer->id,
            ])];
        }, 3);
        if ($offer === null) {
            return false;
        }
        self::changed($offer, $offer->community);
        if ($line !== null) {
            NotificationEvents::changed([$line]);
        }

        return $line !== null;
    }

    /**
     * The member said yes: the question is over, and the new owner gets a line. It stays as long as the row of the question: until the daily
     * deletion, their own question to somebody else, or the end of the account before. In the transaction that changes the owner. The caller
     * tells the open pages after the commit
     */
    public static function answeredYes(OwnershipOffer $offer, User $newOwner): Notification
    {
        $offer->update(['ends_at' => now(), 'told_at' => now()]);

        return Notification::query()->create([
            'user_id' => $newOwner->id,
            'community_id' => $offer->community_id,
            'kind' => KnowiiNotificationKind::OwnershipReceived,
            'ownership_offer_id' => $offer->id,
            'dedupe_key' => KnowiiNotificationKind::OwnershipReceived->value.':'.$offer->id,
        ]);
    }

    /**
     * Before a new question: what is left of the last one goes, with its message
     */
    public static function forget(Community $community): void
    {
        $last = OwnershipOffer::query()->where('community_id', $community->id);
        $lines = Notification::query()->whereIn('ownership_offer_id', (clone $last)->select('id'))->get(['id', 'cuid', 'user_id', 'community_id']);
        $last->delete();
        NotificationEvents::changed($lines, isNews: false);
    }

    /**
     * The words of the message, or null for a line of another kind
     */
    public static function messageOf(Notification $line): ?string
    {
        $offer = $line->ownershipOffer;
        if ($offer === null) {
            return null;
        }
        // The name of a person can have another direction than the sentence
        if ($line->kind === KnowiiNotificationKind::OwnershipReceived) {
            return "You are the owner of \u{2068}{$line->community->name}\u{2069} now. \u{2068}{$offer->owner->name}\u{2069} gave it to you.";
        }
        $to = $offer->member === null ? '' : " to \u{2068}{$offer->member->name}\u{2069}";

        return "Your question{$to} about a new owner of \u{2068}{$line->community->name}\u{2069} ended without an answer. You can ask again.";
    }

    /**
     * @return Builder<OwnershipOffer>
     */
    private static function untold(): Builder
    {
        return OwnershipOffer::query()->where('said_no', false)->whereNull('told_at')
            ->where(static fn (Builder $over) => $over->whereNull('user_id')->orWhere('ends_at', '<=', now()));
    }
}
