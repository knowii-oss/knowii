<?php

namespace App\Actions\Fortify;

use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @return list<string|Password>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', Password::default(), 'confirmed'];
    }

    /**
     * The message of an empty field where a person chooses a password: "Enter your password." (lang/en/validation.php) is
     * for the password that the account has.
     *
     * @return array<string, string>
     */
    protected function passwordMessages(): array
    {
        return ['password.required' => __('auth.new_password_missing')];
    }
}
