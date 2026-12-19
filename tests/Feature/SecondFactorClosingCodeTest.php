<?php

use App\ApiRoutes;
use App\Constants;
use App\Mail\SecondFactorLocked;
use App\Models\User;
use App\Support\SecondFactorTries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

/*
 * The wrong code that closes the second step of an account (the 10th of an hour, the 20th of a day, the next lock of a
 * series) gets the answer of the next code at once: the second step is closed, and for how long (#1776). On every place that
 * checks a code, with the status of a wrong code of that place. The API sign-in says what its next answer says: `Too Many
 * Requests`, with `Retry-After`.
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

function closingCodeTurnOn(User $user): User
{
    $user->forceFill([
        'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one', 'recovery-two'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $user->fresh() ?? $user;
}

/**
 * A place that checks a code: its account, the request that sends a code, the status of a wrong code there, and the status
 * of a code while the second step is closed
 *
 * @return array{user: User, send: Closure(string): array{status: int, words: string|null, retryAfter: string|null}, wrongStatus: int, closedStatus: int}
 */
function closingCodePlace(string $place): array
{
    $passwordConfirmed = static fn (): array => ['auth.password_confirmed_at' => now()->getTimestamp()];

    switch ($place) {
        case 'web sign-in':
            $user = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                test()->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
                app('auth')->forgetGuards();
                $response = test()->from('/two-factor-challenge')->post('/two-factor-challenge', ['code' => $code]);

                return closingCodeAnswer($response, closingCodeSessionError('code'));
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_FOUND, 'closedStatus' => Response::HTTP_FOUND];

        case 'API sign-in':
            $user = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                $response = test()->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => $user->email, 'password' => 'password', 'code' => $code]);
                $message = $response->json('message');

                return closingCodeAnswer($response, is_string($message) ? $message : null);
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_UNAUTHORIZED, 'closedStatus' => Response::HTTP_TOO_MANY_REQUESTS];

        case 'code of a sensitive action':
            $user = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user, $passwordConfirmed): array {
                newBrowser();
                $response = test()->actingAs($user)->withSession($passwordConfirmed())->postJson('/user/confirm-two-factor-code', ['code' => $code]);

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_BAD_REQUEST, 'closedStatus' => Response::HTTP_BAD_REQUEST];

        case 'first set-up':
            $user = User::factory()->withUserProfile()->create()->fresh() ?? throw new RuntimeException('No account');
            test()->actingAs($user)->withSession($passwordConfirmed())->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
            $send = static function (string $code) use ($user, $passwordConfirmed): array {
                newBrowser();
                $response = test()->actingAs($user)->withSession($passwordConfirmed())->postJson('/user/confirmed-two-factor-authentication', ['code' => $code]);

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_BAD_REQUEST, 'closedStatus' => Response::HTTP_BAD_REQUEST];

        case 'deletion on the page':
            $user = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                $response = test()->actingAs($user)->from('/user/profile')->delete('/user', ['password' => 'password', 'code' => $code]);

                return closingCodeAnswer($response, closingCodeSessionError('code'));
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_FOUND, 'closedStatus' => Response::HTTP_FOUND];

        case 'deletion through the API':
            $user = closingCodeTurnOn(User::factory()->withUserProfile()->create());
            $send = static function (string $code) use ($user): array {
                newBrowser();
                Sanctum::actingAs($user, ['account:delete']);
                $response = test()->deleteJson(ApiRoutes::path(ApiRoutes::USER), ['password' => 'password', 'code' => $code]);

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_BAD_REQUEST, 'closedStatus' => Response::HTTP_BAD_REQUEST];

        case 'transfer of a community':
            $c = communityWithMembers();
            $user = closingCodeTurnOn($c['owner']);
            $send = static function (string $code) use ($user, $c): array {
                newBrowser();
                $response = test()->actingAs($user)->postJson(
                    ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid]),
                    ['member' => $c['admin']->cuid, 'password' => 'password', 'code' => $code],
                );

                return closingCodeAnswer($response, $response->json('errors.code.0'));
            };

            return ['user' => $user, 'send' => $send, 'wrongStatus' => Response::HTTP_BAD_REQUEST, 'closedStatus' => Response::HTTP_BAD_REQUEST];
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
    ['user' => $user, 'send' => $send, 'wrongStatus' => $wrongStatus, 'closedStatus' => $closedStatus] = closingCodePlace($place);
    closingCodeBefore($user, $count);
    $api = $place === 'API sign-in';

    $closing = $send('000000');
    $next = $send('000000');

    // The next code: the answer of a closed second step, as before
    expect($next['status'])->toBe($closedStatus)
        ->and($next['words'])->toBe($api ? 'Too Many Requests' : $words)
        ->and($next['retryAfter'])->toBe($api ? $seconds : null);

    // The code that closed it: the status of a wrong code, and the words and the wait of the next answer
    expect($closing['status'])->toBe($wrongStatus)
        ->and($closing['words'])->toBe($next['words'])
        ->and($closing['retryAfter'])->toBe($next['retryAfter']);

    // One mail for the lock, as before
    Mail::assertQueued(SecondFactorLocked::class, $mails);
})->with('places that check a code')->with('codes that close the second step');

test('the API sign-in keeps the second step in its answer to the code that closes it', function () {
    ['user' => $user] = closingCodePlace('API sign-in');
    closingCodeBefore($user, 'hour');

    newBrowser();
    $this->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => $user->email, 'password' => 'password', 'code' => '000000'])
        ->assertUnauthorized()
        ->assertJsonPath('metadata.two_factor_required', true)
        ->assertHeader('Retry-After', '3540');
    $this->assertGuest();
});

test('a wrong code that does not close the second step keeps the words of a wrong code', function (string $place) {
    ['user' => $user, 'send' => $send, 'wrongStatus' => $wrongStatus] = closingCodePlace($place);
    RateLimiter::increment('second-factor-tries:hour:'.$user->cuid, 3600, Constants::SECOND_FACTOR_TRIES_PER_HOUR - 2);
    $this->travel(60)->seconds();

    $answer = $send('000000');

    expect($answer['status'])->toBe($wrongStatus)
        ->and($answer['words'])->toBe($place === 'API sign-in' ? 'The two-factor code is not valid.' : 'The provided two factor authentication code was invalid.')
        ->and($answer['retryAfter'])->toBeNull();
    Mail::assertNothingQueued();
})->with('places that check a code');
