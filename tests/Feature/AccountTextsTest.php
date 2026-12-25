<?php

use App\Actions\Fortify\CreateNewUser;
use App\Http\Responses\FailedPasswordResetResponse;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/*
 * The words that a person meets on the sign-in, sign-up and password pages (#1572): what to do, in the words of the
 * product (lang/en). The other tests of these pages hold the words of a wrong password and of a wrong code.
 */

/**
 * The first error of each field of a check that fails
 *
 * @return array<string, string>
 */
function accountTextsErrors(Closure $check): array
{
    try {
        $check();
    } catch (ValidationException $e) {
        return array_map(static fn (array $messages): string => $messages[0], $e->errors());
    }

    return [];
}

test('the sign-up form says what each field needs', function () {
    expect(accountTextsErrors(fn () => app(CreateNewUser::class)->validateForm(['name' => '', 'email' => ''])))->toBe([
        'name' => 'Enter your name.',
        'email' => 'Enter an email address.',
    ])->and(accountTextsErrors(fn () => app(CreateNewUser::class)->validateForm(['name' => str_repeat('a', 256), 'email' => 'not-an-address'])))->toBe([
        'name' => 'Use at most 255 characters for the name.',
        'email' => 'Enter a valid email address, for example name@example.com.',
    ]);

    $long = Validator::make(['email' => str_repeat('a', 256)], ['email' => 'max:255'])->errors();
    expect($long->first('email'))->toBe('Use at most 255 characters for the email address.');
});

test('the reset page asks for a new password, with the same words with and without an account', function (string $address) {
    User::factory()->create(['email' => 'ada@example.com']);

    $this->post('/reset-password', ['token' => 'a-token', 'email' => $address, 'password' => '', 'password_confirmation' => ''])
        ->assertSessionHasErrors(['password' => 'Choose a password.'])
        ->assertSessionDoesntHaveErrors(['email', 'token']);
})->with(['ada@example.com', 'nobody@example.com']);

test('the page that finishes the sign-up says what each field needs', function (array $fields, array $errors) {
    $input = ['name' => 'Grace Hopper', 'password' => 'A-strong-password-2026!', 'password_confirmation' => 'A-strong-password-2026!', 'terms' => true];

    expect(accountTextsErrors(fn () => app(CreateNewUser::class)->validateFinish([...$input, ...$fields])))->toBe($errors);
})->with([
    'no name' => [['name' => ''], ['name' => 'Enter your name.']],
    'no password' => [['password' => '', 'password_confirmation' => ''], ['password' => 'Choose a password.']],
    'a short password' => [['password' => 'short', 'password_confirmation' => 'short'], ['password' => 'Use at least 12 characters for the password.']],
    'another confirmation' => [['password_confirmation' => 'Another-password-2026!'], ['password' => 'The two entries are not the same. Type the same password in both fields.']],
    'no box in the request' => [['terms' => null], ['terms' => 'Tick this box to create your account.']],
    'the box is empty' => [['terms' => false], ['terms' => 'Tick this box to create your account.']],
]);

test('a leaked password gets the words that say what to do', function () {
    config(['auth.password_refuse_leaked' => true]);
    $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(false);

    expect(accountTextsErrors(fn () => app(CreateNewUser::class)->validateFinish([
        'name' => 'Grace Hopper', 'password' => 'A-strong-password-2026!', 'password_confirmation' => 'A-strong-password-2026!', 'terms' => true,
    ])))->toBe(['password' => 'This password is in a list of leaked passwords. Choose another one.']);
});

test('the sign-in asks for the empty fields', function () {
    $this->post('/login', ['email' => '', 'password' => ''])->assertSessionHasErrors([
        'email' => 'Enter an email address.',
        'password' => 'Enter your password.',
    ]);
});

test('the account settings ask for the empty fields', function () {
    $user = User::factory()->withUserProfile()->create()->fresh();

    $this->actingAs($user)->put('/user/profile-information', ['name' => '', 'username' => '', 'email' => $user->email])
        ->assertSessionHasErrorsIn('updateProfileInformation', ['name' => 'Enter your name.', 'username' => 'Enter a username.']);
    foreach (['ada lovelace', "o'brien"] as $username) {
        $this->actingAs($user)->put('/user/profile-information', ['name' => 'Ada', 'username' => $username, 'email' => $user->email])
            ->assertSessionHasErrorsIn('updateProfileInformation', ['username' => 'Use only the letters a to z, numbers and dashes for the username.']);
    }
    // The profile form gives the same words before a save (username.schema.spec.ts)
    $this->actingAs($user)->put('/user/profile-information', ['name' => 'Ada', 'username' => 'ab', 'email' => $user->email])
        ->assertSessionHasErrorsIn('updateProfileInformation', ['username' => 'Use at least 3 characters for the username.']);
    $this->actingAs($user)->put('/user/profile-information', ['name' => 'Ada', 'username' => str_repeat('a', 37), 'email' => $user->email])
        ->assertSessionHasErrorsIn('updateProfileInformation', ['username' => 'Use at most 36 characters for the username.']);
    $this->actingAs($user)->put('/user/password', ['current_password' => '', 'password' => ''])
        ->assertSessionHasErrorsIn('updatePassword', ['current_password' => 'Enter your current password.', 'password' => 'Choose a password.']);
});

test('the page that confirms the password says that the password is not correct', function () {
    $user = User::factory()->withUserProfile()->create()->fresh();

    $this->actingAs($user)->post('/user/confirm-password', ['password' => 'wrong'])
        ->assertSessionHasErrors(['password' => 'The password is not correct. Try again.']);
});

test('the sentences that Fortify writes are the ones of the product', function (string $sentence, string $key) {
    expect(__($sentence))->toBe(__($key))->not->toBe($key);
})->with([
    ['The provided password was incorrect.', 'auth.password'],
    ['The provided two factor authentication code was invalid.', 'auth.app_code'],
    ['The provided two factor recovery code was invalid.', 'auth.recovery_code'],
]);

test('the words of a password reset are the same with and without an account', function () {
    expect(__('passwords.user'))->toBe(FailedPasswordResetResponse::MESSAGE)
        ->and(__('passwords.token'))->toBe(FailedPasswordResetResponse::MESSAGE)
        ->and(__('passwords.reset'))->toBe('Your new password is saved. Sign in with it.');
});

test('a rule without words of the product keeps the message of the framework', function () {
    $errors = Validator::make(['tags' => 'x', 'count' => 9], ['tags' => 'array', 'count' => 'integer|max:5'])->errors();

    expect($errors->first('tags'))->toBe('The tags field must be an array.')
        ->and($errors->first('count'))->toBe('The count field must not be greater than 5.');
});
