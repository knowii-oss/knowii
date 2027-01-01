<?php

namespace App\Actions\AccessGroups;

use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessNews;
use App\Support\AccessReason;
use App\Support\CohortGroups;
use App\Support\CommunityRoles;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AddAccessGroupMember implements AddsAccessGroupMembers
{
    public const EMAIL_SELECTOR_MESSAGE = 'Only the owner and the admins add a member by email address. Use the username.';

    /**
     * Add a member of the community to an access group (#1241, ADR 0025). The member is named by exactly one of
     * member (user cuid), username or email, so that a sync from another system (the external account service) can
     * use the email address it knows. Adding a member twice changes nothing. The person gets the reason `manual`, with the
     * account that adds them (#1452, ADR 0088): they stay when another reason ends, for example an entitlement rule (#1386).
     * With `ends_at` the reason ends then, and a person who has the reason already gets this end; with `starts_at` in the future
     * they come into the group at that moment.
     *
     * The selectors `member` and `username` return the member, and refuse a person who is not a member of the
     * community. The selector `email` returns nothing, and has one result for the caller whether a member of the
     * community has the address or not (nothing is added then): the email address of a member is never shown to
     * another member (ADR 0020), and a sync can send its whole list again. The selector `email` is for the owner and
     * the admins only (a token follows the role of its account): a moderator adds by cuid or username, and the refusal
     * comes before the address is read.
     *
     * @throws AuthorizationException
     */
    final public function add(User $user, AccessGroup $group, array $input): ?User
    {
        $community = $group->community;
        Gate::forUser($user)->authorize('manageAccessGroupMembers', $community);
        CohortGroups::refuse($group);

        /** @var array{member?: string, username?: string, email?: string, starts_at?: string|null, ends_at?: string|null} $validated */
        $validated = Validator::make($input, [
            'member' => ['required_without_all:username,email', 'prohibits:username,email', 'string'],
            'username' => ['required_without_all:member,email', 'prohibits:member,email', 'string'],
            'email' => ['required_without_all:member,username', 'prohibits:member,username', 'string', 'email'],
            'starts_at' => AccessDateRules::instant('sometimes'),
            'ends_at' => AccessDateRules::instant('sometimes'),
        ])->validate();
        // The dates before the person is looked for: an answer never tells who has an address
        $start = AccessDateRules::start($validated['starts_at'] ?? null);
        $end = AccessDateRules::end($validated['ends_at'] ?? null, $start);
        $reason = AccessReason::manual($user->id)->startingAt($start);
        if (array_key_exists('ends_at', $validated)) {
            $reason = $reason->until($end);
        }

        $field = array_key_first(array_intersect_key($validated, ['member' => true, 'username' => true, 'email' => true])) ?? 'member';
        $byEmail = $field === 'email';

        self::assertMayName($user, $community, $byEmail);

        $member = self::findMember($community, $field, $validated);
        // Null too when the member left, or the group was deleted, since the reads above
        $outcome = $member === null ? null : DB::transaction(static function () use ($user, $community, $group, $member, $reason, $byEmail): ?string {
            $now = RightOfNow::lock($user, 'manageAccessGroupMembers', $community);
            self::assertMayName($user, $now, $byEmail);

            return AccessGroupMemberships::give($group, $member, $reason);
        }, AccessGroupMemberships::ATTEMPTS);

        if ($member === null || $outcome === null) {
            if ($byEmail) {
                Log::info('Access group member not added: no member of the community has the address', ['group' => $group->cuid]);

                return null;
            }

            throw ValidationException::withMessages([$field => 'No member of the community matches']);
        }

        Log::info('Access group member added', ['group' => $group->cuid, 'member' => $member->cuid, 'was_in_the_group' => $outcome === AccessGroupMemberships::KEPT]);
        AccessNews::tell($community->cuid, $member, $outcome);

        return $byEmail ? null : $member;
    }

    /**
     * @throws AuthorizationException
     */
    private static function assertMayName(User $user, Community $community, bool $byEmail): void
    {
        if ($byEmail && ! CommunityRoles::isOwnerOrAdmin($user, $community)) {
            throw new AuthorizationException(self::EMAIL_SELECTOR_MESSAGE);
        }
    }

    /**
     * Only a member of the community can join one of its groups. Nothing here says whether the person has an account.
     *
     * @param  array{member?: string, username?: string, email?: string}  $validated
     */
    private static function findMember(Community $community, string $field, array $validated): ?User
    {
        $query = User::query();
        match ($field) {
            'member' => $query->where('cuid', $validated['member'] ?? ''),
            'username' => $query->where('username', $validated['username'] ?? ''),
            default => $query->whereRaw('lower(email) = ?', [strtolower($validated['email'] ?? '')]),
        };
        $member = $query->first();

        return $member !== null && $member->belongsToCommunity($community) ? $member : null;
    }
}
