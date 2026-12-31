<?php

namespace App\Actions;

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Conversations\LeavesConversations;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\DeletesMemberContent;
use App\Enums\KnowiiAccountDeletionProof;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InvitationImportRow;
use App\Models\ModerationCase;
use App\Models\Report;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\LiveConnections;
use App\Support\OwnershipOffers;
use App\Support\Rooms\RecordingParts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * Deletes an account and the personal data of the member (#1261, ADR 0024).
 *
 * What the member wrote in the communities of others stays, with "Deleted member" as its author: the author of the
 * posts and comments and the curator of the resources become null (foreign keys with nullOnDelete). The images in
 * that content stay too, without an uploader. Everything else goes: the profile, the avatar, the owned communities,
 * the memberships, the reactions, the mentions, the invitations sent to the address, the API tokens, the sessions and
 * the password reset tokens.
 *
 * With the option `delete_content`, the member also deletes their posts, comments and messages in every community
 * (#1344, ADR 0043, which changes the first point above). Resources, pages and lessons stay in any case.
 *
 * An account without a password is deleted with deleteAfterSignIn(), which uses the proof of a new sign-in at the
 * provider (#1521, ADR 0052).
 */
class DeleteUser implements DeletesAccounts, DeletesUsers
{
    /**
     * The transaction of a deletion runs again after a deadlock, at most this many times in all: a write of the same
     * account at the same time (an invitation mail of one of its communities) locks the rows in another order
     */
    private const int ATTEMPTS = 3;

    /**
     * Create a new action instance.
     */
    public function __construct(
        private readonly DeletesCommunities $deletesCommunities,
        private readonly DeletesMemberContent $deletesMemberContent,
        private readonly LeavesConversations $leavesConversations,
    ) {}

    /**
     * Delete the given user: the model of the request, that the caller checked the password of. The row of the account is
     * read again and locked in the transaction of the deletion, and the account is deleted only when that row has the
     * version of the sessions of the model (ADR 0059).
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException When the row has another version of the sessions than the model, or is gone, or when the account owns a
     *                             shared community that is not in `communities`
     */
    final public function delete(User $user, array $input = []): void
    {
        [$deleteContent, $read] = self::choicesOf($input);

        // Only the cuid: the logs must not keep the personal data of a deleted account
        $cuid = $user->cuid;

        DB::transaction(function () use ($user, $cuid, $deleteContent, $read): void {
            // The row as it is stored now, locked until the commit. The model of the request must hold the version of the
            // sessions of that row (ADR 0059): a model that was read before a takeover deletes nothing, and the answer is
            // the one of a wrong password
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->sessionVersion() !== $user->sessionVersion()) {
                Log::warning('Account deletion refused', ['reason' => 'session_version', 'user' => $cuid]);
                throw ValidationException::withMessages(['password' => __('auth.password')]);
            }
            AccountDeletion::checkCommunities($locked, $read);

            Log::info('Deleting user', ['user' => $cuid]);
            $this->remove($locked, $deleteContent);
        }, self::ATTEMPTS);

        $this->afterRemoval($cuid);
    }

    /**
     * Delete an account without a password with the proof of a new sign-in (#1521, ADR 0052). The row of the account is
     * locked, the proof is checked again and cleared, and the account is deleted, in one transaction: two requests at
     * the same time cannot both use it. The caller checked the two-factor code first.
     *
     * @param  array<mixed>  $input
     *
     * @throws BusinessException When the account has a password, or has no valid proof
     * @throws ValidationException When the account owns a shared community that is not in `communities`: the proof stays
     */
    final public function deleteAfterSignIn(User $user, array $input = []): void
    {
        [$deleteContent, $read] = self::choicesOf($input);
        $cuid = $user->cuid;

        DB::transaction(function () use ($user, $cuid, $deleteContent, $read): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if ($locked === null || AccountDeletion::proofOf($locked) !== KnowiiAccountDeletionProof::SignIn || AccountDeletion::confirmedUntil($locked) === null) {
                Log::warning('Account deletion refused', ['reason' => 'no_valid_proof', 'user' => $cuid]);
                throw new BusinessException(AccountDeletion::signInNeededMessage(), 0, null, ['sign_in' => [AccountDeletion::signInNeededMessage()]], ['sign_in_url' => AccountDeletion::pageUrl()]);
            }

            AccountDeletion::checkCommunities($locked, $read);

            // Single use: the proof goes in the same transaction as the account
            $locked->forceFill(['deletion_signed_in_at' => null])->save();
            Log::info('Deleting user', ['user' => $cuid]);
            $this->remove($locked, $deleteContent);
        }, self::ATTEMPTS);

        $this->afterRemoval($cuid);
    }

    /**
     * Whether the content of the member goes too, and the shared communities that the person read about
     *
     * @param  array<mixed>  $input
     * @return array{bool, ?array<array-key, string>}
     */
    private static function choicesOf(array $input): array
    {
        /** @var array{delete_content?: bool, communities?: array<array-key, string>} $validated */
        $validated = Validator::make($input, [
            'delete_content' => ['sometimes', 'boolean'],
            'communities' => ['sometimes', 'array', 'max:1000'],
            'communities.*' => ['string', 'max:64'],
        ])->validate();

        return [$validated['delete_content'] ?? false, $validated['communities'] ?? null];
    }

    /**
     * Everything that goes with the account, in the transaction of the caller
     */
    private function remove(User $user, bool $deleteContent): void
    {
        $email = $user->email;

        // Remove the user's communities and associated elements
        $this->deleteCommunities($user);

        // What is left of the content of the member, in the communities of others (#1344, ADR 0043)
        if ($deleteContent) {
            $this->deletesMemberContent->delete($user);
        }

        // The profile holds the email, the name and every field of the member
        $user->profile()->delete();

        // An invitation stores the address in lower case, an account can hold capitals: compared without the case
        CommunityInvitation::query()->whereRaw('lower(email) = lower(?)', [$email])->delete();
        // The rows of the imports of invitations with this address (#1390); an import that the account uploaded stays, without its author
        InvitationImportRow::query()->whereRaw('lower(email) = lower(?)', [$email])->delete();
        DB::table('password_reset_tokens')->where('email', $email)->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        // Remove tokens
        $user->tokens()->delete();

        // The reports that the account sent stay as notices of "Deleted member", with their reason and without their text
        // (#1394, ADR 0081). A case that the operator holds stays whole: its reports keep their text until the release. The
        // cases about the content of the account keep their copy until their period ends
        Report::query()->where('reporter_id', $user->id)
            ->whereIn('moderation_case_id', ModerationCase::query()->whereNull('held_at')->select('id'))
            ->update(['text' => null]);

        // The conversations of the member, by the rule of a leave (ADR 0028 point 6), without its line: the rows of the
        // conversations are locked, and a conversation that has nobody left once the account goes is deleted with its
        // messages: nobody can read it any more
        $this->leavesConversations->forDeletedAccount($user);

        // Its voice and its picture in the raw files of the recordings go too (#1939). The proof of the yes stays without the person
        RecordingParts::accountGoes($user);

        // The owners who asked this person to become the owner hear that no answer comes (#1910)
        OwnershipOffers::endFor($user);

        // Remove the user account, and its pictures once it is gone
        $user->delete();
        LooseFiles::going(array_fill_keys(FilePlaces::disksOf($user->avatar_disk), ['avatars/'.$user->cuid.'/']));
    }

    private function afterRemoval(string $cuid): void
    {
        LiveConnections::endSignInOf($cuid);

        Log::info('User deleted', ['user' => $cuid]);
    }

    /**
     * Delete the communities and community associations attached to the user.
     */
    final public function deleteCommunities(User $user): void
    {
        // Remove owned communities: before the memberships, as every action takes the row of a community first. The list is the one of
        // after the locks, so a community that got another owner at this moment stays
        $ownedCommunities = Community::query()->where('owner_id', $user->id)->orderBy('id')->lockForUpdate()->get();

        foreach ($ownedCommunities as $community) {
            $this->deletesCommunities->delete($user, $community);
        }

        // Remove memberships
        $user->communities()->detach();
    }
}
