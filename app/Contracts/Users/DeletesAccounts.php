<?php

namespace App\Contracts\Users;

use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * Deletes an account, with an option to delete the content of the member too (#1344, ADR 0043). An account without a
 * password uses the proof of a new sign-in (#1521, ADR 0052).
 */
interface DeletesAccounts extends DeletesUsers
{
    /**
     * Delete the account of the model of the request. The row is locked in the transaction of the deletion, and the account
     * is deleted only when the row has the version of the sessions of the model (ADR 0059).
     *
     * @param  array<mixed>  $input  `delete_content` (boolean, optional): also delete the posts, comments and messages of the member.
     *                               `communities` (cuids, optional): the shared communities that the person read about.
     *                               `replays` (KnowiiReplaysOfAccount): what happens with the replays that show them. Needed when there is
     *                               one. `replay_events` (cuids, optional): the events of the replays that the person read about
     *
     * @throws ValidationException With the error of a wrong password, when the row has another version of the sessions. With an error on
     *                             `communities`, when the account owns a shared community that is not in the list. With an error on
     *                             `replays`, when the person is in a replay and did not say what happens with it, or in another one by now
     */
    public function delete(User $user, array $input = []): void;

    /**
     * Delete an account without a password with the proof of a new sign-in at the provider (#1521, ADR 0052). The proof
     * is checked and used up in the same transaction as the deletion. The caller checks the two-factor code first.
     *
     * @param  array<mixed>  $input  As for delete()
     *
     * @throws BusinessException When the account has a password, or has no valid proof
     * @throws ValidationException As for delete()
     */
    public function deleteAfterSignIn(User $user, array $input = []): void;
}
