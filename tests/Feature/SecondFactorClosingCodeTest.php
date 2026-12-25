<?php

use App\ApiRoutes;
use App\Constants;
use App\Mail\SecondFactorLocked;
use App\Models\Community;
use App\Models\User;
use App\Support\SecondFactorSettingsCode;
use App\Support\SecondFactorTries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

/*
 * The wrong code that closes the second step of an account (the 10th of an hour, the 20th of a day, the next lock of a
 * series) gets the words and the wait of the next code at once: the second step is closed, and for how long (#1776). On
 * every place that checks a code, with the status of a wrong code of that place. The API sign-in answers it with a 401 that
 * has the words of the pages and the `Retry-After` of its next answer.
 */

/**
 * The answer of one code: the status, the words of the code, and `Retry-After`
 *
 * @return array{status: int, words: string|null, retryAfter: string|null}
 */
function closingCodeAnswer(TestResponse $response, ?string $words): array
{
    return ['status' => $response->status(), 'words' => $words, 'retryAfter' => $response->headers->get('Retry-After')];
}

/**
 * The error of a form field that the last request put in the session
 */
function closingCodeSessionError(string $field): ?string
{
    // The store of the test holds the bag, or its form of the JSON serialization of the session
    $errors = app('session.store')->get('errors');
    if ($errors instanceof ViewErrorBag) {
        return $errors->has($field) ? $errors->first($field) : null;
    }
    $first = is_array($errors) ? ($errors['default']['messages'][$field][0] ?? null) : null;

    return is_string($first) ? $first : null;
}

/**
 * Turns the second factor of the account on
 *
 * @return array{0: User, 1: string} The account, and its secret
 */
function closingCodeTurnOn(User $user): array
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one', 'recovery-two'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user->fresh() ?? $user, $secret];
}

function closingCodeSignedIn(): bool
{
    return app('auth')->guard('web')->check();
}

/**
 * A place that checks a code: its account, the request that sends a code, a right code, the status and the words of a wrong
 * code there, the status of a code while the second step is closed, and the check that the action was not done
 *
 * @return array{user: User, send: Closure(string): array{status: int, words: string|null, retryAfter: string|null}, right: Closure(): string, wrongStatus: int, wrongWords: string, closedStatus: int, notDone: Closure(): void}
 */
function closingCodePlace(string $place): array
{
    $passwordConfirmed = static fn (): array => ['auth.password_confirmed_at' => now()->getTimestamp()];
    $wrongAppCode = 'This code is not correct. Enter the code that your app shows now.';
    $invalid = 'This code is not correct. Enter the code that your app shows now, or a recovery code.';

    switch ($place) {
        case 'web sign-in':
        case 'web sign-in with a recovery code':
            [$user, $secret] = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $recovery = $place === 'web sign-in with a recovery code';
            $field = $recovery ? 'recovery_code' : 'code';
            $send = static function (string $code) use ($user, $field): array {
                newBrowser();
                test()->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
                app('auth')->forgetGuards();
                $response = test()->from('/two-factor-challenge')->post('/two-factor-challenge', [$field => $code]);

                return closingCodeAnswer($response, closingCodeSessionError($field));
            };
            $notDone = static function () use ($user): void {
                expect(closingCodeSignedIn())->toBeFalse()
                    ->and($user->fresh()?->recoveryCodes())->toBe(['recovery-one', 'recovery-two']);
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => $recovery ? static fn (): string => 'recovery-one' : static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_FOUND,
                'wrongWords' => $recovery ? 'This recovery code is not correct, or you already used it. Enter another one.' : $wrongAppCode,
                'closedStatus' => Response::HTTP_FOUND,
                'notDone' => $notDone,
            ];

        case 'API sign-in':
            [$user, $secret] = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                $response = test()->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => $user->email, 'password' => 'password', 'code' => $code]);
                $message = $response->json('message');

                return closingCodeAnswer($response, is_string($message) ? $message : null);
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_UNAUTHORIZED,
                'wrongWords' => $invalid,
                'closedStatus' => Response::HTTP_TOO_MANY_REQUESTS,
                'notDone' => static fn () => expect(closingCodeSignedIn())->toBeFalse(),
            ];

        case 'code of a sensitive action':
            [$user, $secret] = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user, $passwordConfirmed): array {
                newBrowser();
                $response = test()->actingAs($user)->withSession($passwordConfirmed())->postJson('/user/confirm-two-factor-code', ['code' => $code]);

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_BAD_REQUEST,
                'wrongWords' => $invalid,
                'closedStatus' => Response::HTTP_BAD_REQUEST,
                'notDone' => static fn () => expect(app('session.store')->get(SecondFactorSettingsCode::SESSION_KEY))->toBeNull(),
            ];

        case 'first set-up':
            $user = User::factory()->withUserProfile()->create()->fresh() ?? throw new RuntimeException('No account');
            test()->actingAs($user)->withSession($passwordConfirmed())->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
            $secret = decrypt((string) $user->fresh()?->two_factor_secret);
            $send = static function (string $code) use ($user, $passwordConfirmed): array {
                newBrowser();
                $response = test()->actingAs($user)->withSession($passwordConfirmed())->postJson('/user/confirmed-two-factor-authentication', ['code' => $code]);

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_BAD_REQUEST,
                'wrongWords' => $wrongAppCode,
                'closedStatus' => Response::HTTP_BAD_REQUEST,
                'notDone' => static fn () => expect($user->fresh()?->two_factor_confirmed_at)->toBeNull(),
            ];

        case 'deletion on the page':
            [$user, $secret] = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                $response = test()->actingAs($user)->from('/user/profile')->delete('/user', ['password' => 'password', 'code' => $code]);

                return closingCodeAnswer($response, closingCodeSessionError('code'));
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_FOUND,
                'wrongWords' => $invalid,
                'closedStatus' => Response::HTTP_FOUND,
                'notDone' => static fn () => expect(User::query()->whereKey($user->id)->exists())->toBeTrue(),
            ];

        case 'deletion through the API':
            [$user, $secret] = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                Sanctum::actingAs($user, ['account:delete']);
                $response = test()->deleteJson(ApiRoutes::path(ApiRoutes::USER), ['password' => 'password', 'code' => $code]);

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_BAD_REQUEST,
                'wrongWords' => $invalid,
                'closedStatus' => Response::HTTP_BAD_REQUEST,
                'notDone' => static fn () => expect(User::query()->whereKey($user->id)->exists())->toBeTrue(),
            ];

        case 'transfer of a community':
            $c = communityWithMembers();
            [$user, $secret] = closingCodeTurnOn($c['owner']);
            $send = static function (string $code) use ($user, $c): array {
                newBrowser();
                $response = test()->actingAs($user)->postJson(
                    ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid]),
                    ['member' => $c['admin']->cuid, 'password' => 'password', 'code' => $code],
                );

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return [
                'user' => $user,
                'send' => $send,
                'right' => static fn (): string => app(Google2FA::class)->getCurrentOtp($secret),
                'wrongStatus' => Response::HTTP_BAD_REQUEST,
                'wrongWords' => $invalid,
                'closedStatus' => Response::HTTP_BAD_REQUEST,
                'notDone' => static fn () => expect(Community::query()->whereKey($c['community']->id)->value('owner_id'))->toBe($user->id),
            ];
    }

    throw new InvalidArgumentException($place);
}

/**
 * The wrong codes of the account before the one that closes the second step; the clock stops one minute later
 */
function closingCodeBefore(User $user, string $count): void
{
    $hourKey = 'second-factor-tries:hour:'.$user->cuid;

    if ($count === 'series') {
        // The first lock of the series, at 10:00:00 until 11:00:00
        RateLimiter::increment($hourKey, 3600, Constants::SECOND_FACTOR_TRIES_PER_HOUR - 1);
        expect(SecondFactorTries::check($user, static fn (): bool => false))->toBeFalse();
        test()->travelTo(Carbon::parse('2026-11-24 11:00:01'));
    }

    if ($count === 'day') {
        RateLimiter::increment('second-factor-tries:day:'.$user->cuid, 86400, Constants::SECOND_FACTOR_TRIES_PER_DAY - 1);
    } else {
        RateLimiter::increment($hourKey, 3600, Constants::SECOND_FACTOR_TRIES_PER_HOUR - 1);
    }

    test()->travel(60)->seconds();
}

dataset('places that check a code', [
    'the challenge of the web sign-in' => ['web sign-in'],
    'the challenge of the web sign-in with a recovery code' => ['web sign-in with a recovery code'],
    'the API sign-in' => ['API sign-in'],
    'the code of a sensitive action' => ['code of a sensitive action'],
    'the confirmation of a first set-up' => ['first set-up'],
    'the deletion of the account on the page' => ['deletion on the page'],
    'the deletion of the account through the API' => ['deletion through the API'],
    'the transfer of a community' => ['transfer of a community'],
]);

dataset('codes that close the second step', [
    'the 10th wrong code of an hour' => ['hour', 'Too many tries. Please wait 59 minutes, then try again.', '3540', 1],
    'the 20th wrong code of a day' => ['day', 'Too many tries. Please wait 60 minutes, then try again.', '3600', 1],
    'the wrong code of the next lock of a series' => ['series', 'Too many tries. Please wait 2 hours, then try again.', '7200', 2],
]);

beforeEach(function () {
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-11-24 10:00:00'));
});

test('the wrong code that closes the second step says that it is closed and for how long, as the next code', function (string $place, string $count, string $words, string $seconds, int $mails) {
    ['user' => $user, 'send' => $send, 'right' => $right, 'wrongStatus' => $wrongStatus, 'closedStatus' => $closedStatus, 'notDone' => $notDone] = closingCodePlace($place);
    closingCodeBefore($user, $count);
    $api = $place === 'API sign-in';

    $closing = $send($place === 'web sign-in with a recovery code' ? 'not-a-recovery-code' : '000000');

    // The next code, a right one: the refusal of a closed second step, as before, and nothing is done
    $next = $send($right());
    expect($next['status'])->toBe($closedStatus)
        ->and($next['words'])->toBe($api ? 'Too Many Requests' : $words)
        ->and($next['retryAfter'])->toBe($api ? $seconds : null);
    $notDone();

    // The code that closed it: the status of a wrong code, with the words and the wait of a closed second step
    expect($closing['status'])->toBe($wrongStatus)
        ->and($closing['words'])->toBe($words)
        ->and($closing['retryAfter'])->toBe($next['retryAfter']);

    // One mail for the lock, as before
    Mail::assertQueued(SecondFactorLocked::class, $mails);
})->with('places that check a code')->with('codes that close the second step');

test('the mail of a lock says what was closed: the set-up of two-factor authentication, or the second step of the sign-in', function (string $place, string $count) {
    ['user' => $user, 'send' => $send] = closingCodePlace($place);
    closingCodeBefore($user, $count);
    $send($place === 'web sign-in with a recovery code' ? 'not-a-recovery-code' : '000000');

    Mail::assertQueued(SecondFactorLocked::class, 1);
    $html = Mail::queued(SecondFactorLocked::class)->first()?->render() ?? '';
    $codes = $count === 'day' ? 20 : 10;
    $setUp = [
        "Someone who is signed in to your account on Knowii entered $codes wrong codes while they set up two-factor authentication.",
        'the set-up is closed until 2026-11-24 '.($count === 'day' ? '11:01' : '11:00').' (UTC)',
        'A change of your password opens the set-up again at once, and signs out the other browsers.',
    ];
    $signIn = ['The right password of your account on Knowii', 'the second step of the sign-in is closed until'];

    foreach ($place === 'first set-up' ? $setUp : $signIn as $words) {
        expect($html)->toContain($words);
    }
    foreach ($place === 'first set-up' ? [...$signIn, 'sign in again', 'second step'] : $setUp as $words) {
        expect($html)->not->toContain($words);
    }
    expect($html)->toContain(route('password.request'));
})->with('places that check a code')->with(['the 10th wrong code of an hour' => 'hour', 'the 20th wrong code of a day' => 'day']);

test('the API sign-in keeps the second step in its answer to the code that closes it', function () {
    ['user' => $user] = closingCodePlace('API sign-in');
    closingCodeBefore($user, 'hour');

    newBrowser();
    $this->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => $user->email, 'password' => 'password', 'code' => '000000'])
        ->assertUnauthorized()
        ->assertJsonPath('metadata.two_factor_required', true)
        ->assertJsonPath('message', 'Too many tries. Please wait 59 minutes, then try again.')
        ->assertHeader('Retry-After', '3540');
    $this->assertGuest();
});

test('a wrong code that does not close the second step keeps the words of a wrong code', function (string $place) {
    ['user' => $user, 'send' => $send, 'wrongStatus' => $wrongStatus, 'wrongWords' => $wrongWords] = closingCodePlace($place);
    RateLimiter::increment('second-factor-tries:hour:'.$user->cuid, 3600, Constants::SECOND_FACTOR_TRIES_PER_HOUR - 2);
    $this->travel(60)->seconds();

    $answer = $send($place === 'web sign-in with a recovery code' ? 'not-a-recovery-code' : '000000');

    expect($answer['status'])->toBe($wrongStatus)
        ->and($answer['words'])->toBe($wrongWords)
        ->and($answer['retryAfter'])->toBeNull();
    Mail::assertNothingQueued();
})->with('places that check a code');

test('A failed form keeps no code of the second factor in the session.', function (string $place, string $field) {
    ['user' => $user, 'send' => $send, 'right' => $right] = closingCodePlace($place);
    closingCodeBefore($user, 'hour');

    foreach ([$place === 'web sign-in' ? '000000' : 'not-a-recovery-code', $right()] as $code) {
        $answer = $send($code);

        expect($answer['words'])->toBe('Too many tries. Please wait 59 minutes, then try again.')
            ->and(app('session.store')->getOldInput())->not->toHaveKey($field);
    }
})->with([
    'a code' => ['web sign-in', 'code'],
    'a recovery code' => ['web sign-in with a recovery code', 'recovery_code'],
]);
