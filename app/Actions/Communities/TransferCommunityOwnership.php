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
use App\Support\OwnedCommunities;
use App\Support\PasswordTries;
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

    public const string NOT_AN_ADMIN = 'Only an admin can become the owner. Make this member an admin first';

    public const string OTHER_OWNER = 'This community has another owner now. Nothing was changed';

    /**
     * The owner gives the community to one of its admins (#1339, ADR 0035). The new owner leaves the member table
     * (the owner is not a row of it), and the former owner becomes an admin, in one transaction. The owner confirms
     * with their password, and with the code of two-factor authentication when it is on: they cannot undo the change by
     * themselves. Each attempt of the transaction reads the owner and the role of the new owner again under its locks.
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

        /** @var array{member: string, password: string, code?: string|null} $validated */
        $validated = Validator::make($input, [
            'member' => ['required', 'string'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:64'],
        ])->validate();

        // The password is checked with the tries of what signed the request in (App\Support\PasswordTries): a wrong one
        // counts. An account without a password (created by a sign-in provider) sets one first: Forgot your password?
        $storedPassword = $user->password;
        if (! PasswordTries::check($user, static fn (): bool => $storedPassword !== null && Hash::check($validated['password'], $storedPassword))) {
            throw ValidationException::withMessages(['password' => [__('The provided password does not match your current password.')]]);
        }

        [$newOwner, $role] = $this->findMember($community, $validated['member']);

        if ($role !== KnowiiCommunityMemberRole::Admin) {
            throw new BusinessException(self::NOT_AN_ADMIN);
        }

        // The new owner takes a place among the shared communities that one account owns (ADR 0077). Checked here, before
        // the second factor (a refused transfer uses no code), and again under the lock of the transaction
        if ($community->visibility !== KnowiiCommunityVisibility::Personal && OwnedCommunities::reached($newOwner)) {
            throw new BusinessException(OwnedCommunities::transferMessage());
        }

        // Two-factor authentication is never skipped, as for the deletion of the account: the wrong codes count per account
        // with every other place that checks a code. The code is the last check, so a transfer that is refused for another
        // reason never uses a recovery code and never counts a try
        $code = $input['code'] ?? null;
        SecondFactorTries::validate($user, is_string($code) ? $code : null);

        $transferred = DB::transaction(static function () use ($community, $user, $newOwner): Community {
            // The community before the memberships; `for no key update`, as the change of its owner takes it. Each attempt
            // changes the row that it read under the lock: a model that an undone attempt changed would hide its change
            $locked = Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail();
            if ($locked->owner_id !== $user->id) {
                throw new ConflictException(self::OTHER_OWNER);
            }
            // The count again, with the row of the new owner locked as a create locks the row of its account (ADR 0077): a
            // create or another transfer of the same account at the same moment counts one after the other
            if ($community->visibility !== KnowiiCommunityVisibility::Personal) {
                User::query()->whereKey($newOwner->id)->lockForUpdate()->value('id');
                if (OwnedCommunities::reached($newOwner)) {
                    throw new BusinessException(OwnedCommunities::transferMessage());
                }
            }
            // The role again, with the row locked: a change of the role or a removal at the same moment comes before or after
            $role = CommunityMember::query()->where('community_id', $locked->id)->where('user_id', $newOwner->id)->lockForUpdate()->first()?->role;
            if ($role !== KnowiiCommunityMemberRole::Admin) {
                throw new BusinessException(self::NOT_AN_ADMIN);
            }
            $locked->users()->detach($newOwner);
            $locked->update(['owner_id' => $newOwner->id]);
            $locked->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Admin]);

            return $locked;
        }, self::ATTEMPTS);
        // The model of the caller tells the new owner
        $community->setRawAttributes($transferred->getAttributes(), true);

        Mail::to($newOwner->email)->queue((new CommunityOwnershipTransferred($community, $user))->recordDelivery($newOwner));

        Log::info('Community ownership transferred', ['community' => $community->cuid, 'from' => $user->cuid, 'to' => $newOwner->cuid]);
        CommunityMembersChanged::dispatch($community->cuid);

        return $newOwner;
    }
}
