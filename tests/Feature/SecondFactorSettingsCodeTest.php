<?php

use App\Constants;
use App\Models\User;
use App\Support\SecondFactorSettingsCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

/*
 * The settings of a second factor that is on ask for a code of the second factor beside the confirmation of the password
 * (ADR 0078): show the recovery codes, show the secret or the QR code, make new recovery codes, turn it off. A code that
 * passes holds for the session as long as a confirmation of the password. The codes count with every other place that checks
 * a code (App\Support\SecondFactorTries). The confirmation of the password also has a limit per account.
 */

/**
 * @return array{0: User, 1: string} The account with the second factor on, and its secret
 */
function settingsCodeMember(): array
{
    $user = User::factory()->withUserProfile()->create();
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one', 'recovery-two'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user->fresh() ?? $user, $secret];
}

dataset('settings of the second factor', [
    'show the recovery codes' => ['GET', '/user/two-factor-recovery-codes'],
    'show the secret' => ['GET', '/user/two-factor-secret-key'],
    'show the QR code' => ['GET', '/user/two-factor-qr-code'],
    'make new recovery codes' => ['POST', '/user/two-factor-recovery-codes'],
    'turn it off' => ['DELETE', '/user/two-factor-authentication'],
]);

test('with the password alone, a setting of a second factor that is on is refused', function (string $method, string $address) {
    [$user] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->json($method, $address)->assertStatus(423);

    expect($user->fresh()?->recoveryCodes())->toBe(['recovery-one', 'recovery-two'])
        ->and($user->fresh()?->two_factor_confirmed_at)->not->toBeNull();
})->with('settings of the second factor');

test('with the password and a code, a setting of a second factor that is on works', function (string $method, string $address) {
    [$user, $secret] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->postJson('/user/confirm-two-factor-code', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();
    $this->getJson('/user/confirmed-two-factor-code-status')->assertOk()->assertJsonPath('confirmed', true);

    $response = $this->json($method, $address);
    expect($response->status())->toBeLessThan(400);
})->with('settings of the second factor');

test('a recovery code also confirms the settings, and is used up', function () {
    [$user] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->postJson('/user/confirm-two-factor-code', ['code' => 'recovery-one'])->assertOk();

    $this->getJson('/user/two-factor-recovery-codes')->assertOk();
    expect($user->fresh()?->recoveryCodes())->not->toContain('recovery-one');
});

test('a wrong code confirms nothing and counts with the other places that check a code', function () {
    [$user] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    for ($i = 0; $i < Constants::SECOND_FACTOR_TRIES_PER_MINUTE; $i++) {
        $this->postJson('/user/confirm-two-factor-code', ['code' => '000000'])->assertJsonValidationErrors('code');
    }
    $this->getJson('/user/confirmed-two-factor-code-status')->assertJsonPath('confirmed', false);
    $this->getJson('/user/two-factor-recovery-codes')->assertStatus(423);

    // The account waits: also a right code is refused now
    $this->postJson('/user/confirm-two-factor-code', ['code' => 'recovery-two'])->assertJsonValidationErrors('code');
});

test('a code that is too long gets the words of a wrong code', function () {
    [$user] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->postJson('/user/confirm-two-factor-code', ['code' => str_repeat('0', 65)])
        ->assertJsonValidationErrors(['code' => 'This code is not correct. Enter the code that your app shows now, or a recovery code.']);
});

test('the confirmation of the code asks for the password first', function () {
    [$user, $secret] = settingsCodeMember();
    $this->actingAs($user);

    $this->postJson('/user/confirm-two-factor-code', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertStatus(423);
    $this->getJson('/user/confirmed-two-factor-code-status')->assertJsonPath('confirmed', false);
});

test('a confirmed code ends with the time of a confirmation of the password', function () {
    [$user, $secret] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->postJson('/user/confirm-two-factor-code', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();

    $this->travel(config()->integer('auth.password_timeout') + 1)->seconds();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->getJson('/user/two-factor-recovery-codes')->assertStatus(423);
});

test('while the second factor is set up, its QR code and its secret need the password only', function () {
    $user = User::factory()->withUserProfile()->create()->fresh();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
    $this->getJson('/user/two-factor-qr-code')->assertOk();
    $this->getJson('/user/two-factor-secret-key')->assertOk();
    $this->getJson('/user/confirmed-two-factor-code-status')->assertJsonPath('confirmed', true);
});

test('the code of the confirmation of the set-up also confirms the settings: the recovery codes show after it', function () {
    $user = User::factory()->withUserProfile()->create()->fresh();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
    $secret = decrypt((string) $user->fresh()?->two_factor_secret);

    $this->post('/user/confirmed-two-factor-authentication', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertSessionHasNoErrors();

    $this->getJson('/user/two-factor-recovery-codes')->assertOk();
});

test('the confirmation of the password has a limit per account, over all its sessions', function () {
    $user = User::factory()->withUserProfile()->create();
    $user->forceFill(['password' => Hash::make('password')])->save();

    for ($i = 0; $i < Constants::PASSWORD_CONFIRMATIONS_PER_ACCOUNT_PER_MINUTE; $i++) {
        newBrowser();
        $this->actingAs($user)->postJson('/user/confirm-password', ['password' => 'password'])->assertStatus(201);
    }

    newBrowser();
    $this->actingAs($user)->postJson('/user/confirm-password', ['password' => 'password'])->assertTooManyRequests();

    // Another account is not concerned
    newBrowser();
    $this->actingAs(User::factory()->withUserProfile()->create())->postJson('/user/confirm-password', ['password' => 'password'])->assertStatus(201);
});

test('the confirmation of the set-up refuses an account whose second factor is on, and confirms nothing', function () {
    [$user, $secret] = settingsCodeMember();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->postJson('/user/confirmed-two-factor-authentication', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertJsonValidationErrors(['code' => 'Two-factor authentication is already on.']);

    // The settings still ask for a code
    $this->getJson('/user/confirmed-two-factor-code-status')->assertJsonPath('confirmed', false);
    $this->getJson('/user/two-factor-recovery-codes')->assertStatus(423);
    $this->deleteJson('/user/two-factor-authentication')->assertStatus(423);
    expect($user->fresh()?->two_factor_confirmed_at)->not->toBeNull();
});

test('the wrong codes of the set-up count with every other check of a code, and the limit closes the step', function () {
    $user = User::factory()->withUserProfile()->create()->fresh();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
    $secret = decrypt((string) $user->fresh()?->two_factor_secret);

    for ($i = 0; $i < Constants::SECOND_FACTOR_TRIES_PER_MINUTE; $i++) {
        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])
            ->assertJsonValidationErrors(['code' => 'This code is not correct. Enter the code that your app shows now.']);
    }

    // A right code waits too, and nothing is confirmed
    $refused = $this->postJson('/user/confirmed-two-factor-authentication', ['code' => app(Google2FA::class)->getCurrentOtp($secret)]);
    $refused->assertJsonValidationErrors('code');
    expect($refused->json('errors.code.0'))->not->toBe('This code is not correct. Enter the code that your app shows now.')
        ->and($user->fresh()?->two_factor_confirmed_at)->toBeNull()
        ->and(session(SecondFactorSettingsCode::SESSION_KEY))->toBeNull();
});

test('a code confirmed in the session counts only for the account that confirmed it', function () {
    [$user] = settingsCodeMember();
    $other = User::factory()->withUserProfile()->create();

    $this->actingAs($user)->withSession([
        'auth.password_confirmed_at' => now()->getTimestamp(),
        SecondFactorSettingsCode::SESSION_KEY => ['at' => now()->getTimestamp(), 'user' => $other->cuid],
    ]);

    $this->getJson('/user/two-factor-recovery-codes')->assertStatus(423);
});

test('a model that does not hold the columns of the second factor needs a code', function () {
    $user = new User;
    $user->setRawAttributes(['id' => 1, 'cuid' => 'a-cuid-of-a-test']);

    expect(SecondFactorSettingsCode::isConfirmed(Request::create('/'), $user))->toBeFalse();
});
