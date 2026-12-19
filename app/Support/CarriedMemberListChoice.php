<?php

namespace App\Support;

use App\Contracts\Users\UpdatesMemberListVisibility;
use App\Models\Community;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The choice "hidden from the member list" that an invitation carries (#1396, ADR 0079): the choice that an invitation
 * carries applies at every way to join, and a new invitation for the same address keeps it. Only the import of an
 * audience file sets the choice; it only ever hides (ADR 0063 decision 23).
 */
final class CarriedMemberListChoice
{
    /**
     * In the transaction of a join, after the attach of a person who becomes a member now (the mail link, an invite link,
     * an open join): when an invitation of the community for the address of the account carries the choice (valid or
     * expired: the choice does not end with the link), the person is hidden through the one writer of the switch.
     *
     * @return bool Whether the join hid the person
     */
    public static function applyAtJoin(Community $community, User $member): bool
    {
        $carried = DB::table('community_invitations')
            ->where('community_id', $community->id)
            ->whereRaw('lower(email) = lower(?)', [$member->email])
            ->where('hidden_from_member_list', true)
            ->exists();
        if ($carried) {
            app(UpdatesMemberListVisibility::class)->update($member, ['show_in_member_list' => false]);
        }

        return $carried;
    }

    /**
     * The addresses among these (in lower case) whose invitation in the community carries the choice, valid or expired:
     * a new invitation that replaces one of them keeps it
     *
     * @param  list<string>  $emails  In lower case
     * @return list<string>
     */
    public static function carriedBy(Community $community, array $emails): array
    {
        if ($emails === []) {
            return [];
        }

        /** @var list<string> $carried */
        $carried = DB::table('community_invitations')
            ->where('community_id', $community->id)
            ->whereIn(DB::raw('lower(email)'), $emails)
            ->where('hidden_from_member_list', true)
            ->selectRaw('lower(email) as address')
            ->pluck('address')
            ->filter(static fn ($email): bool => is_string($email))
            ->values()
            ->all();

        return $carried;
    }
}
