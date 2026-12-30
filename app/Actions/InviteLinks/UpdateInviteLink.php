<?php

namespace App\Actions\InviteLinks;

use App\Contracts\InviteLinks\UpdatesInviteLinks;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\InvitationGrants;
use App\Support\InviteLinks;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class UpdateInviteLink implements UpdatesInviteLinks
{
    /**
     * Change an invite link (#1391, ADR 0062): the owner and the admins. Only the fields of the request change; `access_groups`
     * and `member_tags` replace the lists. Turning it off stops it at once, on again it works again. A maximum at or below
     * the number of joins makes it full. A change of the groups or the tags changes nothing for the people who joined
     * before. The same for `access_days`, the length of the access groups (#1452), which goes when the link has no group any more.
     * A group that a rule on an entitlement feeds stays when the link stores it, and cannot be added (#1798).
     */
    final public function update(User $user, InviteLink $link, array $input): InviteLink
    {
        $community = $link->community;
        Gate::forUser($user)->authorize('manageInviteLinks', $community);

        $validated = InviteLinkInputRules::validate($input, false);

        $changes = [];
        if (array_key_exists('name', $validated)) {
            $changes['name'] = $validated['name'];
        }
        if (array_key_exists('active', $validated)) {
            $changes['active'] = $validated['active'];
        }
        if (array_key_exists('expires_at', $validated)) {
            $changes['expires_at'] = InviteLinkInputRules::expiresAt($validated['expires_at']);
        }
        if (array_key_exists('max_uses', $validated)) {
            $changes['max_uses'] = $validated['max_uses'] === null ? null : (int) $validated['max_uses'];
        }

        $setsGroups = array_key_exists(InvitationGrants::FIELD_ACCESS_GROUPS, $input);
        $setsTags = array_key_exists(InvitationGrants::FIELD_MEMBER_TAGS, $input);
        $grants = InviteLinkInputRules::grants($user, $community, $input);
        $setsDays = array_key_exists(InvitationGrants::FIELD_ACCESS_DAYS, $input);
        // The groups that the link has after the save decide, under its lock
        $days = $setsDays ? InvitationGrants::readDays($input, true) : null;
        if ($setsDays && $days !== $link->access_days && ! InvitationGrants::mayGiveAccessGroups($user, $community)) {
            throw new AuthorizationException(InvitationGrants::CANNOT_GIVE_ACCESS_GROUPS);
        }

        $changes = DB::transaction(static function () use ($user, $community, $link, $changes, $grants, $setsGroups, $setsTags, $setsDays, $days): array {
            // The community, the link, then its groups, as a join takes them: two saves of one link run one after the other, so the
            // groups that the link stores do not change between the check and the write. A link deleted meanwhile is a 404
            RightOfNow::lock($user, 'manageInviteLinks', $community);
            InviteLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail(['id']);
            $present = InviteLinkInputRules::lockGrants($grants, $link);
            $hasGroups = $setsGroups ? $present[InvitationGrants::FIELD_ACCESS_GROUPS]->isNotEmpty() : $link->accessGroups()->exists();
            if ($days !== null && ! $hasGroups) {
                throw ValidationException::withMessages([InvitationGrants::FIELD_ACCESS_DAYS => InvitationGrants::DAYS_WITHOUT_GROUP]);
            }
            if ($setsDays || ($setsGroups && ! $hasGroups)) {
                // The length goes with the last group
                $changes[InvitationGrants::FIELD_ACCESS_DAYS] = $days;
            }
            if ($changes !== []) {
                $link->update($changes);
            }

            if ($setsGroups) {
                $link->accessGroups()->sync($present[InvitationGrants::FIELD_ACCESS_GROUPS]->modelKeys());
            }
            if ($setsTags) {
                $link->memberTags()->sync($present[InvitationGrants::FIELD_MEMBER_TAGS]->modelKeys());
            }
            if (($setsGroups || $setsTags) && $changes === []) {
                $link->touch();
            }

            return $changes;
        });

        $fields = array_keys($changes);
        if ($setsGroups) {
            $fields[] = InvitationGrants::FIELD_ACCESS_GROUPS;
        }
        if ($setsTags) {
            $fields[] = InvitationGrants::FIELD_MEMBER_TAGS;
        }
        Log::info('Invite link updated', ['community' => $community->cuid, 'link' => $link->cuid, 'fields' => $fields]);

        $link->refresh();
        InviteLinks::loadForManagers([$link]);

        return $link;
    }
}
