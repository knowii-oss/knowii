<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiAccountDeletionProof;
use App\Exceptions\BusinessException;
use App\Http\Middleware\LandOnlyOnOwnHostNames;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\BrowserHistory;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\ConfirmPassword;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deletes the account of the member (#1261, ADR 0024), with the option to delete their posts, comments and messages
 * too (#1344, ADR 0043). It takes the place of the Jetstream controller on the same route (`current-user.destroy`),
 * which cannot pass an option to the action. The action validates the option and does the work.
 *
 * The proof of the intent (#1521, ADR 0052): the password for an account that has one, with the code of two-factor
 * authentication when it is on, as on the API. An account without a password
 * uses the proof of a new sign-in at the provider (made a moment ago from the same screen, recorded on the account),
 * and the two-factor code when two-factor authentication is on. An account without a password and without a way to make
 * the proof is refused.
 */
class DeleteAccountController extends Controller
{
    /**
     * The mark of the session for the page after the deletion (`Welcome`)
     */
    public const string DELETED = 'account_deleted';

    final public function destroy(Request $request, StatefulGuard $guard): Response
    {
        $user = $request->user();
        $proof = $user === null ? KnowiiAccountDeletionProof::Password : AccountDeletion::proofOf($user);

        if ($user !== null && $proof !== KnowiiAccountDeletionProof::Password) {
            $this->deleteAfterSignIn($request, $user, $proof);
        } else {
            $password = $request->input('password');

            // The action that checks the password counts a wrong one for the session, together with the other places that
            // ask for the current password, and ends the session at its fifth wrong one in 15 minutes
            // (App\Support\PasswordTries)
            if ($user === null || ! is_string($password) || ! app(ConfirmPassword::class)($guard, $user, $password)) {
                if ($user !== null) {
                    Log::warning('Account deletion refused', ['reason' => 'wrong_password', 'user' => $user->cuid]);
                }
                throw ValidationException::withMessages([
                    'password' => __('auth.password'),
                ]);
            }

            $this->checkChoicesAndCode($request, $user);

            // The model of the request, whose password was checked: the action compares its version of the sessions with the
            // row that it locks (ADR 0059)
            app(DeletesAccounts::class)->delete($user, $request->only(AccountDeletion::CHOICES));
        }

        $guard->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // The browser forgets the pages of the member that its history keeps, and its next account finds no words of a search
        BrowserHistory::clear($request);
        LandOnlyOnOwnHostNames::keepNoQuestion($request);
        // The first page of the site says it, one time
        $request->session()->flash(self::DELETED);

        return Inertia::location(url('/'));
    }

    /**
     * An account without a password: the recorded proof of a new sign-in, then the two-factor code when it is on. The
     * action checks the proof again and uses it up in the transaction of the deletion. A password sent along is ignored.
     *
     * @throws ValidationException
     */
    private function deleteAfterSignIn(Request $request, User $user, KnowiiAccountDeletionProof $proof): void
    {
        if ($proof === KnowiiAccountDeletionProof::Unavailable) {
            Log::warning('Account deletion refused', ['reason' => 'no_way_to_prove', 'user' => $user->cuid]);
            throw ValidationException::withMessages(['sign_in' => AccountDeletion::UNAVAILABLE_MESSAGE]);
        }
        if (AccountDeletion::confirmedUntil($user) === null) {
            Log::warning('Account deletion refused', ['reason' => 'no_valid_proof', 'user' => $user->cuid]);
            throw ValidationException::withMessages(['sign_in' => AccountDeletion::webSignInNeededMessage()]);
        }

        $this->checkChoicesAndCode($request, $user);

        try {
            app(DeletesAccounts::class)->deleteAfterSignIn($user->fresh() ?? $user, $request->only(AccountDeletion::CHOICES));
        } catch (BusinessException) {
            // The proof expired or was used in the meantime
            throw ValidationException::withMessages(['sign_in' => AccountDeletion::webSignInNeededMessage()]);
        }
    }

    /**
     * What the form sent beside the proof, before a recovery code can be used up: the choices are valid, and the account owns no shared
     * community that the page did not name (#1910), and the person said what happens with the replays that show them (#1941). The last check is
     * the code
     *
     * @throws ValidationException
     */
    private function checkChoicesAndCode(Request $request, User $user): void
    {
        /** @var array{communities?: array<array-key, string>, replays?: ?string, replay_events?: array<array-key, string>, code?: ?string} $input */
        $input = Validator::make($request->only([...AccountDeletion::CHOICES, 'code']), [
            ...AccountDeletion::rulesOfChoices(),
            'code' => ['nullable', 'string', 'max:64'],
        ])->validate();

        AccountDeletion::checkCommunities($user, $input['communities'] ?? null);
        AccountDeletion::checkReplays($user, $input['replays'] ?? null, $input['replay_events'] ?? null);
        AccountDeletion::checkSecondFactor($user, $input['code'] ?? null);
    }
}
