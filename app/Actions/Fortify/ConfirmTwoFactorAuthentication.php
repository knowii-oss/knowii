<?php

namespace App\Actions\Fortify;

use App\Contracts\Auth\EndsOtherSessions;
use App\Models\User;
use App\Support\SecondFactorSettingsCode;
use App\Support\SecondFactorTries;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * The confirmation of the second factor: the step that turns it on (`confirm` is on in config/fortify.php). An account that
 * never verified an address cannot turn it on (ADR 0059): the form gets the error of a wrong code, and nothing is stored.
 * Its address is verified first. The model of the request decides. Every other account gets the action of Fortify. A code
 * that is no text (a list) gets the same error.
 *
 * Turning the second factor on signs out the other devices of the account (ADR 0066): the other sessions end, and a
 * "Remember me" cookie of before signs nobody in, so every other device needs the code from now on. The present session
 * goes on. When the account changed elsewhere while the request ran, nothing is stored and the session of the request ends.
 *
 * The step is for a first set-up only: an account whose second factor is on is refused. Its code counts with every other
 * check of a code of the account (App\Support\SecondFactorTries, ADR 0078), and only a right code confirms the settings of
 * the second factor for the session.
 */
class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    /**
     * The errors of the form of the set-up, as the action of Fortify names them.
     * WARNING: aligned with TwoFactorAuthenticationForm.tsx
     */
    public const string ERROR_BAG = 'confirmTwoFactorAuthentication';

    /**
     * @param  Authenticatable  $user
     * @param  array<array-key, array<array-key, scalar|null>|scalar|null>|scalar|null  $code  What the request holds as the code: a text, or a value that is no code
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function __invoke($user, $code): void
    {
        // A client that sends JSON can send the digits as a number
        $code = is_int($code) ? (string) $code : $code;

        if (! is_string($code) || ($user instanceof User && $user->addressWasNeverVerified())) {
            // The error of a wrong code, in the bag of the form (as the action of Fortify)
            throw ValidationException::withMessages([
                'code' => [__('auth.app_code')],
            ])->errorBag(self::ERROR_BAG);
        }

        if (! $user instanceof User) {
            parent::__invoke($user, $code);

            return;
        }

        // A second factor that is on is set up already: this step is for a first set-up only (ADR 0078). Read as it is stored
        if (User::query()->whereKey($user->getKey())->value('two_factor_confirmed_at') !== null) {
            throw ValidationException::withMessages([
                'code' => [__('Two-factor authentication is already on.')],
            ])->errorBag(self::ERROR_BAG);
        }

        // The code counts with every other check of a code of the account (App\Support\SecondFactorTries): a wrong one counts,
        // and the limits close the step for a while. The write of Fortify and the new version are one change: both are
        // stored, or none (EndsOtherSessions)
        try {
            $right = SecondFactorTries::check($user, static function () use ($user, $code): bool {
                try {
                    app(EndsOtherSessions::class)->endFor($user, newRememberToken: true, write: static function () use ($user, $code): void {
                        (new FortifyConfirmTwoFactorAuthentication(app(TwoFactorAuthenticationProvider::class)))($user, $code);
                    });
                } catch (ValidationException) {
                    return false;
                }

                return true;
            }, duringSetUp: true);
        } catch (ThrottleRequestsException $e) {
            throw ValidationException::withMessages(['code' => [SecondFactorTries::waitWords($e)]])->errorBag(self::ERROR_BAG);
        }
        // The wrong code that closed the step gets the words of the next code: "Too many tries" with the wait
        if (! $right) {
            throw ValidationException::withMessages([
                'code' => [SecondFactorTries::closedWords($user) ?? __('auth.app_code')],
            ])->errorBag(self::ERROR_BAG);
        }

        // The right code of the set-up also confirms the settings of the second factor for this session (ADR 0078): the
        // recovery codes show right after it
        SecondFactorSettingsCode::record(request(), $user);
    }
}
