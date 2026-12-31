<?php

use App\Constants;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;

test('two factor authentication can be enabled', function () {
    $this->actingAs($user = User::factory()->create());

    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->post('/user/two-factor-authentication');

    expect($user->fresh()->two_factor_secret)->not->toBeNull();
    expect($user->fresh()->recoveryCodes())->toHaveCount(8);
})->skip(function () {
    return ! Features::canManageTwoFactorAuthentication();
}, 'Two factor authentication is not enabled.');

test('recovery codes can be regenerated', function () {
    $this->actingAs($user = User::factory()->create());

    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->post('/user/two-factor-authentication');
    $this->post('/user/two-factor-recovery-codes');

    $user = $user->fresh();

    $this->post('/user/two-factor-recovery-codes');

    expect($user->recoveryCodes())->toHaveCount(8);
    expect(array_diff($user->recoveryCodes(), $user->fresh()->recoveryCodes()))->toHaveCount(8);
})->skip(function () {
    return ! Features::canManageTwoFactorAuthentication();
}, 'Two factor authentication is not enabled.');

test('two factor authentication can be disabled', function () {
    $this->actingAs($user = User::factory()->create());

    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->post('/user/two-factor-authentication');

    $this->assertNotNull($user->fresh()->two_factor_secret);

    $this->delete('/user/two-factor-authentication');

    expect($user->fresh()->two_factor_secret)->toBeNull();
})->skip(function () {
    return ! Features::canManageTwoFactorAuthentication();
}, 'Two factor authentication is not enabled.');

/*
 * The first set-up, on the profile page: the code of the app turns the second factor on. A wrong code keeps the set-up open,
 * so the member types the next one. The session and the page never hold a code. A set-up that the member leaves ends when the
 * page loads again.
 */

/**
 * A member who started the set-up a minute ago, with the profile page open
 *
 * @return array{0: User, 1: string} The account, and the secret of its set-up
 */
function setUpOfTheSecondFactor(): array
{
    $user = User::factory()->withUserProfile()->create()->fresh() ?? throw new RuntimeException('No account');
    test()->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    test()->get('/user/profile')->assertOk();
    test()->from('/user/profile')->post('/user/two-factor-authentication')->assertRedirect('/user/profile');
    test()->get('/user/profile')->assertInertia(fn ($page) => $page->where('auth.user.two_factor_enabled', true));
    // Jetstream reads the clock of the machine: the set-up started a minute ago
    expect(session('two_factor_confirming_at'))->toBeInt();
    test()->withSession(['two_factor_confirming_at' => time() - 60]);

    return [$user, decrypt((string) $user->fresh()?->two_factor_secret)];
}

/**
 * The form of the page sends a code, as Inertia does
 */
function sendSetUpCode(string $code): TestResponse
{
    return test()->from('/user/profile')->post('/user/confirmed-two-factor-authentication', ['code' => $code], ['X-Inertia-Error-Bag' => 'confirmTwoFactorAuthentication']);
}

test('after a wrong code the set-up of the second factor goes on, and the next right code turns it on', function () {
    [$user, $secret] = setUpOfTheSecondFactor();

    // Two wrong codes: each one counts, and the page after each one still has the set-up
    foreach ([1, 2] as $wrongCodes) {
        sendSetUpCode('918273')->assertRedirect('/user/profile');
        $this->get('/user/profile')->assertInertia(fn ($page) => $page
            ->where('auth.user.two_factor_enabled', true)
            ->where('auth.user.two_factor_confirmed_at', null)
            ->where('errors.confirmTwoFactorAuthentication.code', 'This code is not correct. Enter the code that your app shows now.'));

        expect(decrypt((string) $user->fresh()?->two_factor_secret))->toBe($secret)
            ->and(RateLimiter::attempts('second-factor-tries:hour:'.$user->cuid))->toBe($wrongCodes);
    }

    sendSetUpCode(app(Google2FA::class)->getCurrentOtp($secret))->assertRedirect('/user/profile')->assertSessionHasNoErrors();
    $this->get('/user/profile')->assertInertia(fn ($page) => $page->whereNot('auth.user.two_factor_confirmed_at', null));
    expect($user->fresh()?->two_factor_confirmed_at)->not->toBeNull();
});

test('the session and the page hold no code of the set-up', function () {
    setUpOfTheSecondFactor();

    sendSetUpCode('918273')->assertRedirect('/user/profile');
    expect(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('918273')
        ->and(session()->getOldInput())->not->toHaveKey('code');

    expect($this->get('/user/profile')->assertOk()->getContent())->not->toContain('918273');
});

test('the wrong code that closes the second step keeps the set-up, and a right code waits for the end of the lock', function () {
    $this->freezeTime();
    [$user, $secret] = setUpOfTheSecondFactor();
    RateLimiter::increment('second-factor-tries:hour:'.$user->cuid, 3600, Constants::SECOND_FACTOR_TRIES_PER_HOUR - 1);

    foreach (['918273', app(Google2FA::class)->getCurrentOtp($secret)] as $code) {
        sendSetUpCode($code)->assertRedirect('/user/profile');
        $this->get('/user/profile')->assertInertia(fn ($page) => $page
            ->where('auth.user.two_factor_enabled', true)
            ->where('errors.confirmTwoFactorAuthentication.code', 'Too many tries. Wait 60 minutes, then try again.'));
        expect($user->fresh()?->two_factor_confirmed_at)->toBeNull();
    }
});

test('a set-up that the member leaves ends when the profile page loads again', function (Closure $before) {
    [$user] = setUpOfTheSecondFactor();

    $before();
    $this->get('/user/profile')->assertInertia(fn ($page) => $page->where('auth.user.two_factor_enabled', false));

    expect($user->fresh()?->two_factor_secret)->toBeNull();
})->with([
    'nothing was sent' => [fn () => null],
    'the page loads a second time after a wrong code' => [function () {
        sendSetUpCode('918273');
        test()->get('/user/profile')->assertInertia(fn ($page) => $page->where('auth.user.two_factor_enabled', true));
    }],
    'another form of the page has an error' => [function () {
        // No look at the session here: it would start the session, and the next page would read no error at all
        test()->from('/user/profile')->put('/user/password', ['current_password' => '', 'password' => ''])->assertRedirect('/user/profile');
    }],
]);
