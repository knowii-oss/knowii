<?php

namespace App\Actions\Fortify;

use App\Contracts\Auth\EndsOtherSessions;
use App\Models\User;
use App\Support\OwnershipOffers;
use App\Support\PasswordTries;
use App\Support\SecondFactorTries;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * The attribute of the request that holds the number of API tokens that the change removed, for the answer
     */
    public const string REMOVED_TOKENS_ATTRIBUTE = 'removed_api_tokens';

    public function __construct(private readonly EndsOtherSessions $endsOtherSessions) {}

    /**
     * Validate and update the user's password.
     *
     * An account that never verified an address cannot change its password (ADR 0059): the form gets the error of a wrong
     * current password. Its address is verified first (the link of the address check), or a password reset proves it.
     *
     * The current password is checked with the tries of the session (App\Support\PasswordTries): a wrong one counts,
     * whatever the other fields hold, and the fifth wrong one in 15 minutes ends the session.
     *
     * A change of the password signs out every other session of the account, on every route (ADR 0066): the version of the
     * sessions goes up by 1 in the write of the new password, and the session of this request goes on, with a new session
     * id. When the account changed elsewhere while the request ran, nothing is written and the session of the request ends.
     * The API tokens of the account are removed in the same write as the new password (ADR 0078); a token made after it works.
     * So are the open questions of the account to own its communities (ADR 0035, point 5).
     * The new password also ends a lock of the second step of the sign-in and its series (ADR 0076).
     *
     * @param  array<string, string>  $input
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        $validator = Validator::make($input, [
            'current_password' => ['required', 'string', static function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                if (! PasswordTries::check($user, static fn (): bool => is_string($value) && Hash::check($value, (string) $user->password))) {
                    $fail(__('auth.password'));
                }
            }],
            'password' => $this->passwordRules(),
        ], $this->passwordMessages());

        // The model of the request decides (ADR 0059)
        $validator->after(static function (ValidatorContract $validator) use ($user): void {
            if ($user->addressWasNeverVerified() && ! $validator->errors()->has('current_password')) {
                $validator->errors()->add('current_password', __('auth.password'));
            }
        });

        $validator->validateWithBag('updatePassword');

        /** @var array{current_password: string, password: string} $input */
        $input = $validator->validated();

        // The API tokens of the account go in the same write as the new password (ADR 0078): the answer says how many
        $removed = 0;
        $this->endsOtherSessions->endFor($user, ['password' => Hash::make($input['password'])], write: static function () use ($user, &$removed): void {
            $deleted = $user->tokens()->delete();
            $removed = is_int($deleted) ? $deleted : 0;
            OwnershipOffers::endOf($user);
        });
        request()->attributes->set(self::REMOVED_TOKENS_ATTRIBUTE, $removed);

        // The new password ends a lock of the second step and its series (ADR 0076)
        SecondFactorTries::endLock($user);
    }
}
