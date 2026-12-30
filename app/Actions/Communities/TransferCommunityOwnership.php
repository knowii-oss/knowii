<?php

namespace App\Actions\Communities;

use App\Actions\CommunityMembers\FindsCommunityMembers;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Mail\CommunityOwnershipTransferred;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use App\Support\EntitlementReads;
use App\Support\JoinGrants;
use App\Support\LiveConnections;
use App\Support\NewMemberGrants;
use App\Support\OwnedCommunities;
use App\Support\PasswordTries;
use App\Support\PlanGate;
use App\Support\SecondFactorTries;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TransferCommunityOwnership implements TransfersCommunityOwnership
{
    use FindsCommunityMembers;

    /**
     * The transaction runs again after a deadlock or a serialization failure, up to this number of times in all, as the
     * deletion of an account does
     */
    public const int ATTEMPTS = 3;

    public const string OWNS_IT = 'You own this community already. Choose another member';

    public const string NOT_A_MEMBER = 'This person is not a member of the community any more. Choose another new owner';

    /**
     * The new owner did not confirm their email address, or owns the most communities that one account can own (ADR 0077). Only the person
     * reads which one: both are facts about their account
     */
    public const string CANNOT_OWN = 'This member cannot own a community at the moment. Choose another new owner';

    public const string BECOMES_A_MEMBER = 'The team has no free place, so you would become a member. Send `accept_member_role: true` when you agree.';

    public const string OTHER_OWNER = 'This community has another owner now. Nothing was changed';

    /**
     * The owner gives the community to one of its members (#1339, #1910, ADR 0035): a person who can own one more. The new owner leaves
     * the member table (the owner is not a row of it), in one transaction. The owner confirms with their password, and with the code of
     * two-factor authentication when it is on: they cannot undo the change by themselves. Each attempt of the transaction reads the owner,
     * the new owner and the free places of the team again under its locks.
     *
     * The former owner becomes an admin when the team of the plan has a place for them (PlanGate::keepsTeamPlace()), else a member. The
     * second one only with `accept_member_role`: the owner read it before. Without a place and without this field, nothing changes.
     *
     * @throws AuthenticationException When the session made too many wrong tries of the password: it is ended
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ConflictException When the community got another owner meanwhile
     * @throws ThrottleRequestsException When the API tokens of the account made too many wrong tries of the password
     * @throws ValidationException
     */
    final public function transfer(User $user, Community $community, array $input): User
    {
        Gate::forUser($user)->authorize('transferOwnership', $community);

        /** @var array{member: string, password: string, code?: string|null, accept_member_role?: bool|int|string} $validated */
        $validated = Validator::make($input, [
            'member' => ['required', 'string'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:64'],
            'accept_member_role' => ['sometimes', 'boolean'],
        ])->validate();
        $acceptsMemberRole = filter_var($validated['accept_member_role'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // The password is checked with the tries of what signed the request in (App\Support\PasswordTries): a wrong one
        // counts. An account without a password (created by a sign-in provider) sets one first: Forgot your password?
        $storedPassword = $user->password;
        if (! PasswordTries::check($user, static fn (): bool => $storedPassword !== null && Hash::check($validated['password'], $storedPassword))) {
            throw ValidationException::withMessages(['password' => [__('auth.password')]]);
        }

        [$newOwner, $role] = $this->findMember($community, $validated['member']);

        if ($role === null) {
            throw new BusinessException(self::OWNS_IT);
        }
        // An account needs a confirmed address to make a community, and to do anything as its owner
        if (! $newOwner->hasVerifiedEmail()) {
            throw new BusinessException(self::CANNOT_OWN);
        }

        // The new owner takes a place among the shared communities that one account owns (ADR 0077). Checked here, before
        // the second factor (a refused transfer uses no code), and again under the lock of the transaction
        if ($community->visibility !== KnowiiCommunityVisibility::Personal && OwnedCommunities::reached($newOwner)) {
            throw new BusinessException(self::CANNOT_OWN);
        }

        $formerRole = self::formerOwnerRole(PlanGate::keepsTeamPlaceNow($community, $role), $acceptsMemberRole);

        // Two-factor authentication is never skipped, as for the deletion of the account: the wrong codes count per account
        // with every other place that checks a code. The code is the last check, so a transfer that is refused for another
        // reason never uses a recovery code and never counts a try
        $code = $input['code'] ?? null;
        SecondFactorTries::validate($user, is_string($code) ? $code : null);

        [$transferred, $formerRole] = DB::transaction(static function () use ($community, $user, $newOwner, $acceptsMemberRole): array {
            // The community before the memberships; `for no key update`, as the change of its owner takes it. Each attempt
            // changes the row that it read under the lock: a model that an undone attempt changed would hide its change
            $gate = PlanGate::lockToChange($community);
            $locked = $gate->community;
            if ($locked->owner_id !== $user->id) {
                throw new ConflictException(self::OTHER_OWNER);
            }
            // The count again, with the row of the new owner locked as a create locks the row of its account (ADR 0077): a
            // create or another transfer of the same account at the same moment counts one after the other
            if ($community->visibility !== KnowiiCommunityVisibility::Personal) {
                User::query()->whereKey($newOwner->id)->lockForUpdate()->value('id');
                if (OwnedCommunities::reached($newOwner)) {
                    throw new BusinessException(self::CANNOT_OWN);
                }
            }
            // The role again, with the row locked: a change of the role or a removal at the same moment comes before or after
            $role = CommunityMember::query()->where('community_id', $locked->id)->where('user_id', $newOwner->id)->lockForUpdate()->first()?->role;
            if ($role === null) {
                throw new BusinessException(self::NOT_A_MEMBER);
            }
            // The places of the team of now: another person can have taken the last one, or left one, since the owner read the page
            $formerRole = self::formerOwnerRole($gate->keepsTeamPlace($role), $acceptsMemberRole);
            $locked->users()->detach($newOwner);
            $locked->update(['owner_id' => $newOwner->id]);
            $locked->users()->attach($user, ['role' => $formerRole]);
            // An admin reads every space. A member reads what every new member reads: the owner had no access group (ADR 0083)
            if ($formerRole === KnowiiCommunityMemberRole::Member) {
                JoinGrants::apply($locked, $user, NewMemberGrants::lockDefaults($locked), [], isNew: true);
            }

            return [$locked, $formerRole];
        }, self::ATTEMPTS);
        // The model of the caller tells the new owner
        $community->setRawAttributes($transferred->getAttributes(), true);
        // The role of this request is the one of now: the answer of the API is for an admin or a member, no more for the owner
        $user->unsetRelation('communities')->unsetRelation('ownedCommunities')->unsetRelation('accessGroups');

        Mail::to($newOwner->email)->queue((new CommunityOwnershipTransferred($community, $user, $formerRole))->recordDelivery($newOwner));

        Log::info('Community ownership transferred', ['community' => $community->cuid, 'from' => $user->cuid, 'to' => $newOwner->cuid, 'former_owner_role' => $formerRole->value]);
        CommunityMembersChanged::dispatch($community->cuid);
        // An admin reads every space, as the owner. A member does not: their live connections end (ADR 0075)
        if ($formerRole === KnowiiCommunityMemberRole::Member) {
            LiveConnections::endFor($user);
            // The groups that the rules of the community give, at once, as after a join (ADR 0047)
            EntitlementReads::afterJoin($user, $community);
        }

        return $newOwner;
    }

    /**
     * What the former owner becomes. Nobody loses a role of the team without knowing it
     *
     * @throws ValidationException
     */
    private static function formerOwnerRole(bool $keepsPlace, bool $acceptsMemberRole): KnowiiCommunityMemberRole
    {
        if (! $keepsPlace && ! $acceptsMemberRole) {
            throw ValidationException::withMessages(['accept_member_role' => [self::BECOMES_A_MEMBER]]);
        }

        return $keepsPlace ? KnowiiCommunityMemberRole::Admin : KnowiiCommunityMemberRole::Member;
    }
}
