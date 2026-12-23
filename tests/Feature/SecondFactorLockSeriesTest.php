<?php

use App\ApiRoutes;
use App\Mail\SecondFactorLocked;
use App\Models\Community;
use App\Models\User;
use App\Support\AccountDeletion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

/*
 * The locks of the second step of an account in a row (ADR 0076): the first one lasts until the end of the hour of its
 * wrong codes, the next one 2 hours, then 4, 8, 16, and at most 24 hours. The series ends after 24 hours without a lock, and
 * when the member changes or resets the password: the lock that runs ends with it. The four places that check a code
 * share the series, and each lock sends one mail. 20 wrong codes in a day also close the second step, as a lock of the
 * series.
 */

const LOCK_SERIES_NEW_PASSWORD = 'A-new-password-of-2026!';

/**
 * An account with confirmed two-factor authentication: the account and its secret
 *
 * @return array{0: User, 1: string}
 */
function lockSeriesTwoFactor(?User $user = null): array
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $user ??= User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one', 'recovery-two'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user->fresh(), $secret];
}

function lockSeriesOtp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/**
 * The API sign-in from a new client at this IP address
 *
 * @param  array<string, string>  $body
 */
function lockSeriesApi(string $ip, array $body): TestResponse
{
    newBrowser();

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), $body);
}

/**
 * The seconds that the API sign-in asks to wait before a right code passes, or 0 when the right code passes now
 */
function lockSeriesWait(User $user, string $secret, string $ip, string $password = 'password'): int
{
    $response = lockSeriesApi($ip, ['email' => $user->email, 'password' => $password, 'code' => lockSeriesOtp($secret)]);
    if ($response->status() === Response::HTTP_OK) {
        return 0;
    }
    $response->assertStatus(Response::HTTP_TOO_MANY_REQUESTS);

    return (int) $response->headers->get('Retry-After');
}

/**
 * 10 wrong codes in a bit more than one minute, through one place that checks a code: the 10th closes the second step
 *
 * @param  Closure(int): void  $wrongCode  Sends the wrong code number $i (1 to 10)
 */
function lockSeriesTenWrongCodes(Closure $wrongCode): void
{
    foreach (range(1, 5) as $i) {
        $wrongCode($i);
    }
    test()->travel(61)->seconds();
    foreach (range(6, 10) as $i) {
        $wrongCode($i);
    }
}

function lockSeriesLockOnTheApi(User $user, string $net, string $password = 'password'): void
{
    lockSeriesTenWrongCodes(static fn (int $i) => lockSeriesApi("$net.$i", ['email' => $user->email, 'password' => $password, 'code' => '000000'])
        ->assertStatus(Response::HTTP_UNAUTHORIZED)
        ->assertJsonPath('metadata.two_factor_required', true));
}

/**
 * A new browser at this IP address signs in with the password, and lands on the challenge of the second step
 */
function lockSeriesStartChallenge(User $user, string $ip): void
{
    newBrowser();
    test()->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
}

/**
 * @param  array<string, string>  $body
 */
function lockSeriesChallenge(string $ip, array $body): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->from('/two-factor-challenge')->post('/two-factor-challenge', $body);
}

function lockSeriesTransfer(User $owner, Community $community, User $admin, string $code): TestResponse
{
    newBrowser();

    return test()->actingAs($owner)->postJson(
        ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]),
        ['member' => $admin->cuid, 'password' => 'password', 'code' => $code],
    );
}

beforeEach(function () {
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-11-24 10:00:00'));
});

test('each lock in a row lasts twice as long as the one before: until the end of the hour, then 2, 4, 8, 16 and at most 24 hours', function () {
    [$user, $secret] = lockSeriesTwoFactor();

    // The first lock: the 10th wrong code at 10:01:01 closes the second step until the end of the hour (11:00:00)
    lockSeriesLockOnTheApi($user, '10.1.0');
    expect(lockSeriesWait($user, $secret, '10.1.0.11'))->toBe(3539);
    $this->travelTo(Carbon::parse('2026-11-24 10:59:59'));
    expect(lockSeriesWait($user, $secret, '10.1.0.12'))->toBe(1);
    $this->travelTo(Carbon::parse('2026-11-24 11:00:00'));
    expect(lockSeriesWait($user, $secret, '10.1.0.13'))->toBe(0);

    // A right code ends no series: each next lock lasts twice as long, from the wrong code that makes it
    foreach ([2, 4, 8, 16, 24, 24] as $n => $hours) {
        $net = '10.1.'.($n + 1);
        $this->travel(5)->minutes();
        lockSeriesLockOnTheApi($user, $net);
        expect(lockSeriesWait($user, $secret, "$net.11"))->toBe($hours * 3600);

        $this->travel($hours * 3600 - 1)->seconds();
        expect(lockSeriesWait($user, $secret, "$net.12"))->toBe(1);
        $this->travel(1)->seconds();
        expect(lockSeriesWait($user, $secret, "$net.13"))->toBe(0);
    }
});

test('24 hours without a lock start the series again', function () {
    [$user, $secret] = lockSeriesTwoFactor();

    // The first lock ends at 11:00:00. A lock that comes less than 24 hours later (its 10th wrong code at 10:59:01 the
    // next day) is the second one of the series: 2 hours
    lockSeriesLockOnTheApi($user, '10.2.0');
    $this->travelTo(Carbon::parse('2026-11-25 10:58:00'));
    lockSeriesLockOnTheApi($user, '10.2.1');
    expect(lockSeriesWait($user, $secret, '10.2.1.11'))->toBe(7200);

    // That lock ends at 12:59:01. A lock that comes 24 hours and one second later (12:59:02) is the first of a new
    // series: until the end of the hour of its count (13:58:01)
    $this->travelTo(Carbon::parse('2026-11-26 12:58:01'));
    lockSeriesLockOnTheApi($user, '10.2.2');
    expect(lockSeriesWait($user, $secret, '10.2.2.11'))->toBe(3539);
});

test('a change or a reset of the password ends the lock that runs and the series', function (Closure $newPassword) {
    [$user, $secret] = lockSeriesTwoFactor();

    // Two locks in a row: the second one runs until 13:01:02
    lockSeriesLockOnTheApi($user, '10.3.0');
    $this->travelTo(Carbon::parse('2026-11-24 11:00:01'));
    lockSeriesLockOnTheApi($user, '10.3.1');
    $this->travelTo(Carbon::parse('2026-11-24 11:30:00'));
    expect(lockSeriesWait($user, $secret, '10.3.1.11'))->toBe(5462);

    $newPassword($user);

    // The member signs in at once with the new password and a right code
    expect(lockSeriesWait($user, $secret, '10.3.2.1', LOCK_SERIES_NEW_PASSWORD))->toBe(0);
    $this->assertAuthenticatedAs($user);

    // The next lock is the first of a new series: until the end of the hour of its count (12:30:00), and its mail says so
    $this->travel(2)->minutes();
    lockSeriesLockOnTheApi($user, '10.3.3', LOCK_SERIES_NEW_PASSWORD);
    expect(lockSeriesWait($user, $secret, '10.3.3.11', LOCK_SERIES_NEW_PASSWORD))->toBe(3419);
    Mail::assertQueued(SecondFactorLocked::class, 3);
    Mail::assertQueued(SecondFactorLocked::class, fn (SecondFactorLocked $mail): bool => $mail->until->equalTo(Carbon::parse('2026-11-24 12:30:00')));
})->with([
    'a reset' => [function (User $user): void {
        $token = Password::broker()->createToken($user);
        newBrowser();
        test()->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => LOCK_SERIES_NEW_PASSWORD, 'password_confirmation' => LOCK_SERIES_NEW_PASSWORD])
            ->assertSessionHasNoErrors();
    }],
    'a change' => [function (User $user): void {
        newBrowser();
        test()->actingAs($user->fresh())->put('/user/password', ['current_password' => 'password', 'password' => LOCK_SERIES_NEW_PASSWORD, 'password_confirmation' => LOCK_SERIES_NEW_PASSWORD])
            ->assertSessionHasNoErrors();
    }],
]);

test('a password that is not changed ends no lock: a refused change and a right code leave it as it is', function () {
    [$user, $secret] = lockSeriesTwoFactor();
    lockSeriesLockOnTheApi($user, '10.4.0');

    newBrowser();
    $this->actingAs($user->fresh())->put('/user/password', ['current_password' => 'not-the-password', 'password' => LOCK_SERIES_NEW_PASSWORD, 'password_confirmation' => LOCK_SERIES_NEW_PASSWORD])
        ->assertSessionHasErrorsIn('updatePassword', 'current_password');

    expect(lockSeriesWait($user, $secret, '10.4.0.11'))->toBe(3539);
});

test('each lock sends one mail, with the time when the second step opens again in the time zone of the member', function () {
    [$user, $secret] = lockSeriesTwoFactor();
    $user->forceFill(['time_zone' => 'Europe/Brussels'])->save();

    lockSeriesLockOnTheApi($user, '10.5.0');
    Mail::assertQueued(SecondFactorLocked::class, 1);
    Mail::assertQueued(SecondFactorLocked::class, fn (SecondFactorLocked $mail): bool => $mail->hasTo($user->email)
        && $mail->until->equalTo(Carbon::parse('2026-11-24 11:00:00'))
        && str_contains($mail->render(), '2026-11-24 12:00 (Europe/Brussels)'));

    // The second lock: 2 hours from its 10th wrong code at 11:01:02; the mail rounds the time up to the minute
    $this->travelTo(Carbon::parse('2026-11-24 11:00:01'));
    lockSeriesLockOnTheApi($user, '10.5.1');
    Mail::assertQueued(SecondFactorLocked::class, 2);
    Mail::assertQueued(SecondFactorLocked::class, fn (SecondFactorLocked $mail): bool => $mail->until->equalTo(Carbon::parse('2026-11-24 13:01:02'))
        && str_contains($mail->render(), '2026-11-24 14:02 (Europe/Brussels)'));

    // The codes that the lock refuses, on every path and in every later hour of it, send nothing
    lockSeriesApi('10.5.1.11', ['email' => $user->email, 'password' => 'password', 'code' => '000000'])->assertStatus(Response::HTTP_TOO_MANY_REQUESTS);
    $this->travel(90)->minutes();
    lockSeriesApi('10.5.1.12', ['email' => $user->email, 'password' => 'password', 'code' => '000000'])->assertStatus(Response::HTTP_TOO_MANY_REQUESTS);
    expect(fn () => AccountDeletion::checkSecondFactor($user, '000000'))->toThrow(ValidationException::class, 'Too many tries.');
    expect(lockSeriesWait($user, $secret, '10.5.1.13'))->toBeGreaterThan(0);
    Mail::assertQueued(SecondFactorLocked::class, 2);
});

test('the mail of a lock says that a change of the password opens the second step at once', function () {
    [$user] = lockSeriesTwoFactor();
    $html = (new SecondFactorLocked(Carbon::parse('2026-11-24 13:00:00')->toImmutable(), 'UTC'))->to($user->email)->render();

    expect($html)->toContain('2026-11-24 13:00 (UTC)')
        ->toContain('A change of your password opens the second step of the sign-in again at once.')
        ->toContain(route('password.request'));
});

test('the web challenge, the API sign-in, the deletion of the account and the transfer of a community share the series', function () {
    $c = communityWithMembers();
    [$owner, $secret] = lockSeriesTwoFactor($c['owner']);
    $community = $c['community'];
    $admin = $c['admin'];

    // The first lock, on the web challenge: until 11:00:00. The 10th wrong code says so at once
    lockSeriesStartChallenge($owner, '10.6.0.1');
    lockSeriesTenWrongCodes(static fn (int $i) => lockSeriesChallenge("10.6.0.$i", ['code' => '000000'])
        ->assertRedirect('/two-factor-challenge')
        ->assertSessionHasErrors(['code' => $i < 10 ? 'This code is not correct. Enter the code that your app shows now.' : 'Too many tries. Please wait 59 minutes, then try again.']));
    expect(lockSeriesWait($owner, $secret, '10.6.0.11'))->toBe(3539);

    // The second lock, through the deletion of the account: 2 hours, on every path
    $this->travelTo(Carbon::parse('2026-11-24 11:00:01'));
    lockSeriesTenWrongCodes(static fn (int $i) => expect(fn () => AccountDeletion::checkSecondFactor($owner->fresh(), '000000'))
        ->toThrow(ValidationException::class, $i < 10 ? 'This code is not correct. Enter the code that your app shows now, or a recovery code.' : 'Too many tries. Please wait 2 hours, then try again.'));
    expect(lockSeriesWait($owner, $secret, '10.6.1.1'))->toBe(7200);
    lockSeriesTransfer($owner, $community, $admin, lockSeriesOtp($secret))
        ->assertStatus(400)
        ->assertJsonPath('errors.code.0', 'Too many tries. Please wait 2 hours, then try again.');
    lockSeriesStartChallenge($owner, '10.6.1.2');
    lockSeriesChallenge('10.6.1.2', ['code' => lockSeriesOtp($secret)])
        ->assertRedirect('/two-factor-challenge')
        ->assertSessionHasErrors(['code' => 'Too many tries. Please wait 2 hours, then try again.']);
    $this->assertGuest();

    // The third lock, through the transfer: 4 hours
    $this->travel(7200)->seconds();
    lockSeriesTenWrongCodes(static fn (int $i) => lockSeriesTransfer($owner, $community, $admin, '000000')
        ->assertStatus(400)
        ->assertJsonPath('errors.code.0', $i < 10 ? 'This code is not correct. Enter the code that your app shows now, or a recovery code.' : 'Too many tries. Please wait 4 hours, then try again.'));
    expect(lockSeriesWait($owner, $secret, '10.6.2.1'))->toBe(4 * 3600);

    // The fourth lock, through the API sign-in: 8 hours, and the deletion says so
    $this->travel(4 * 3600)->seconds();
    lockSeriesLockOnTheApi($owner, '10.6.3');
    expect(fn () => AccountDeletion::checkSecondFactor($owner->fresh(), 'recovery-one'))
        ->toThrow(ValidationException::class, 'Too many tries. Please wait 8 hours, then try again.');
    expect($community->fresh()->owner_id)->toBe($owner->id);
    Mail::assertQueued(SecondFactorLocked::class, 4);
});

/**
 * Wrong codes on the API sign-in, at most 5 a minute: the clock moves 61 seconds after each 5th
 */
function lockSeriesWrongCodesOnTheApi(User $user, string $net, int $count, string $password = 'password'): void
{
    foreach (range(1, $count) as $i) {
        lockSeriesApi("$net.$i", ['email' => $user->email, 'password' => $password, 'code' => '000000'])
            ->assertStatus(Response::HTTP_UNAUTHORIZED);
        if ($i % 5 === 0 && $i < $count) {
            test()->travel(61)->seconds();
        }
    }
}

test('9 wrong codes in each hour: the 20th of the day closes the second step for one hour, and the next day count makes the second lock', function () {
    [$user, $secret] = lockSeriesTwoFactor();

    lockSeriesWrongCodesOnTheApi($user, '10.7.0', 9);
    $this->travelTo(Carbon::parse('2026-11-24 11:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.7.1', 9);
    Mail::assertNothingQueued();

    // The 20th wrong code of the day, at 12:00:00: the first lock of the series, one hour, one mail
    $this->travelTo(Carbon::parse('2026-11-24 12:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.7.2', 2);
    expect(lockSeriesWait($user, $secret, '10.7.2.11'))->toBe(3600);
    Mail::assertQueued(SecondFactorLocked::class, 1);
    Mail::assertQueued(SecondFactorLocked::class, fn (SecondFactorLocked $mail): bool => $mail->until->equalTo(Carbon::parse('2026-11-24 13:00:00'))
        && $mail->wrongCodes === 20
        && str_contains($mail->render(), 'were entered 20 times'));

    // The lock ended the count of the day: a new count, 9 wrong codes in each hour, makes the second lock: 2 hours
    foreach (['13', '14'] as $hour) {
        $this->travelTo(Carbon::parse("2026-11-24 $hour:00:00"));
        lockSeriesWrongCodesOnTheApi($user, "10.7.$hour", 9);
    }
    Mail::assertQueued(SecondFactorLocked::class, 1);
    $this->travelTo(Carbon::parse('2026-11-24 15:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.7.15', 2);
    expect(lockSeriesWait($user, $secret, '10.7.15.11'))->toBe(7200);
    Mail::assertQueued(SecondFactorLocked::class, 2);
});

test('the count of the day ends 24 hours after its first wrong code', function () {
    [$user, $secret] = lockSeriesTwoFactor();

    lockSeriesWrongCodesOnTheApi($user, '10.8.0', 9);
    $this->travelTo(Carbon::parse('2026-11-24 11:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.8.1', 9);

    // 24 hours after 10:00:00, the 18 wrong codes are gone: 2 more close nothing
    $this->travelTo(Carbon::parse('2026-11-25 10:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.8.2', 2);
    expect(lockSeriesWait($user, $secret, '10.8.2.11'))->toBe(0);
    Mail::assertNothingQueued();
});

test('a change of the password ends the count of the day, and a right code does not', function () {
    [$user, $secret] = lockSeriesTwoFactor();

    lockSeriesWrongCodesOnTheApi($user, '10.9.0', 9);
    $this->travelTo(Carbon::parse('2026-11-24 11:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.9.1', 9);

    // A right code at 11:30: the 18 wrong codes stay
    $this->travelTo(Carbon::parse('2026-11-24 11:30:00'));
    expect(lockSeriesWait($user, $secret, '10.9.1.11'))->toBe(0);
    $this->travelTo(Carbon::parse('2026-11-24 12:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.9.2', 2);
    expect(lockSeriesWait($user, $secret, '10.9.2.11'))->toBe(3600);

    // After that lock, 18 more wrong codes, then a change of the password: 2 more close nothing
    foreach (['13', '14'] as $hour) {
        $this->travelTo(Carbon::parse("2026-11-24 $hour:00:00"));
        lockSeriesWrongCodesOnTheApi($user, "10.9.$hour", 9);
    }
    newBrowser();
    $this->actingAs($user->fresh())->put('/user/password', ['current_password' => 'password', 'password' => LOCK_SERIES_NEW_PASSWORD, 'password_confirmation' => LOCK_SERIES_NEW_PASSWORD])
        ->assertSessionHasNoErrors();
    $this->travelTo(Carbon::parse('2026-11-24 15:00:00'));
    lockSeriesWrongCodesOnTheApi($user, '10.9.15', 2, LOCK_SERIES_NEW_PASSWORD);
    expect(lockSeriesWait($user, $secret, '10.9.15.11', LOCK_SERIES_NEW_PASSWORD))->toBe(0);
    Mail::assertQueued(SecondFactorLocked::class, 1);
});

test('the web challenge, the API sign-in, the deletion of the account and the transfer of a community share the count of the day', function () {
    $c = communityWithMembers();
    [$owner, $secret] = lockSeriesTwoFactor($c['owner']);

    // 10:00: 5 wrong codes on the API, then 4 on the web challenge
    lockSeriesWrongCodesOnTheApi($owner, '10.10.0', 5);
    $this->travel(61)->seconds();
    lockSeriesStartChallenge($owner, '10.10.1.1');
    foreach (range(1, 4) as $i) {
        lockSeriesChallenge("10.10.1.$i", ['code' => '000000'])->assertSessionHasErrors('code');
    }

    // 11:00: 5 wrong codes of the deletion, then 4 of the transfer
    $this->travelTo(Carbon::parse('2026-11-24 11:00:00'));
    foreach (range(1, 5) as $i) {
        expect(fn () => AccountDeletion::checkSecondFactor($owner->fresh(), '000000'))
            ->toThrow(ValidationException::class, 'This code is not correct. Enter the code that your app shows now, or a recovery code.');
    }
    $this->travel(61)->seconds();
    foreach (range(1, 4) as $i) {
        lockSeriesTransfer($owner, $c['community'], $c['admin'], '000000')->assertStatus(400);
    }
    Mail::assertNothingQueued();

    // 12:00: one on the web challenge, and the 20th on the transfer: one hour, on every path
    $this->travelTo(Carbon::parse('2026-11-24 12:00:00'));
    lockSeriesStartChallenge($owner, '10.10.2.1');
    lockSeriesChallenge('10.10.2.1', ['code' => '000000'])->assertSessionHasErrors('code');
    lockSeriesTransfer($owner, $c['community'], $c['admin'], '000000')->assertStatus(400);
    expect(lockSeriesWait($owner, $secret, '10.10.2.2'))->toBe(3600);
    expect(fn () => AccountDeletion::checkSecondFactor($owner->fresh(), 'recovery-one'))
        ->toThrow(ValidationException::class, 'Too many tries. Please wait 60 minutes, then try again.');
    Mail::assertQueued(SecondFactorLocked::class, 1);
});

test('the mail rounds the time when the second step opens again up to the next minute', function () {
    $render = static fn (string $until): string => (new SecondFactorLocked(Carbon::parse($until)->toImmutable(), 'UTC'))->to('ada@example.com')->render();

    expect($render('2026-11-24 13:00:00'))->toContain('2026-11-24 13:00 (UTC)')
        ->and($render('2026-11-24 13:00:01'))->toContain('2026-11-24 13:01 (UTC)')
        ->and($render('2026-11-24 13:59:59.5'))->toContain('2026-11-24 14:00 (UTC)');
});

test('a lock and the next lock of the series work on the database cache store', function () {
    // Every user of the default cache (the tries, the locks, the check of a code) now uses the database store
    Cache::store()->setStore(Cache::store('database')->getStore());
    [$user, $secret] = lockSeriesTwoFactor();

    lockSeriesLockOnTheApi($user, '10.11.0');
    expect(lockSeriesWait($user, $secret, '10.11.0.11'))->toBe(3539)
        ->and(DB::table('cache')->where('key', 'like', '%second-factor-lock:'.$user->cuid)->exists())->toBeTrue();

    $this->travelTo(Carbon::parse('2026-11-24 11:00:01'));
    expect(lockSeriesWait($user, $secret, '10.11.0.12'))->toBe(0);
    $this->travel(2)->minutes();
    lockSeriesLockOnTheApi($user, '10.11.1');
    expect(lockSeriesWait($user, $secret, '10.11.1.11'))->toBe(7200);
    Mail::assertQueued(SecondFactorLocked::class, 2);
});

test('a count of the day above its limit without a lock: the next wrong code closes the second step, with one mail', function () {
    [$user, $secret] = lockSeriesTwoFactor();
    RateLimiter::increment('second-factor-tries:day:'.$user->cuid, 86400, 21);

    lockSeriesWrongCodesOnTheApi($user, '10.12.0', 1);
    expect(lockSeriesWait($user, $secret, '10.12.0.11'))->toBe(3600)
        ->and(RateLimiter::attempts('second-factor-tries:day:'.$user->cuid))->toBe(0);
    Mail::assertQueued(SecondFactorLocked::class, 1);
});
