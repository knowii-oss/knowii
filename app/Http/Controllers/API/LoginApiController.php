<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DummyPassword;
use App\Support\SecondFactor;
use App\Support\SecondFactorTries;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Timebox;

class LoginApiController extends Controller
{
    use ApiResponses;

    /**
     * Log in through the API. When the account has two-factor authentication, send `code` (from the authenticator
     * app) or `recovery_code` too: without one, the answer is a 401 with `metadata.two_factor_required` (#1256). After 5
     * wrong codes in a minute, or 10 in an hour, for the account on every path (the web sign-in too), the answer is a 429
     * with `Retry-After` until the time is over, also for a right code. The 10th wrong code of an hour closes the second
     * step until the end of that hour, and 20 wrong codes in a day also close it; each next lock in a row lasts twice as
     * long, at most 24 hours, and a change or a reset of the password ends it (ADR 0076). The answer to the wrong code
     * that closes it (a 401) already says so ("Too many tries" with the wait), with the `Retry-After` of the next answer. Only a request with the
     * right password counts.
     *
     * @throws ThrottleRequestsException
     */
    #[BodyParameter('email', description: 'Email address of the account', required: true, type: 'string', format: 'email')]
    #[BodyParameter('password', description: 'Password of the account', required: true, type: 'string')]
    #[BodyParameter('code', description: 'Code of the authenticator app, for an account with two-factor authentication', required: false, type: 'string', example: '123456')]
    #[BodyParameter('recovery_code', description: 'A recovery code instead of the code (each one works once)', required: false, type: 'string')]
    #[BodyParameter('includeToken', description: 'Return an API token valid for 12 hours', required: false, type: 'bool')]
    final public function login(Request $request): JsonResponse
    {
        /** @var array{email: string, password: string, code?: string|null, recovery_code?: string|null} $input */
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:64'],
        ]);

        // Check the password without logging in: the session starts only after every factor (#1256). A sign-in takes the
        // same time for an address with and without an account (documentation/architecture/backend.md): every failed check
        // costs one hash check (DummyPassword when there is no hash to compare), inside the timebox of the framework
        $user = (new Timebox)->call(static function () use ($input): ?User {
            // The stored address is in lower case: the sign-in works with any casing of the address
            $user = User::query()->where('email', mb_strtolower($input['email']))->first();
            // An account without a password (created by a sign-in provider) cannot log in here
            $storedPassword = $user?->password;
            if ($user === null || $storedPassword === null || $storedPassword === '') {
                DummyPassword::check($input['password']);

                return null;
            }

            return Hash::check($input['password'], $storedPassword) ? $user : null;
        }, self::timeboxMicroseconds());
        if ($user === null) {
            return self::authenticationIssue('The provided credentials do not match our records.');
        }

        // Like the web app, the API needs a verified email address (#1323): no session and no token before
        if (! $user->hasVerifiedEmail()) {
            return self::authenticationIssue('Verify your email address first: open the link that we sent you.', ['email_verification_required' => true]);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $code = $input['code'] ?? null;
            $recoveryCode = $input['recovery_code'] ?? null;

            if (($code === null || $code === '') && ($recoveryCode === null || $recoveryCode === '')) {
                return self::authenticationIssue('Enter the code of your authenticator app or a recovery code.', ['two_factor_required' => true]);
            }

            // The password is right: the code counts in the tries of the account, with the other places that check a code
            if (! SecondFactorTries::check($user, static fn (): bool => SecondFactor::passes($user, $code, $recoveryCode))) {
                Log::warning('API login: wrong two-factor code', ['user' => $user->cuid]);

                // The wrong code that closed the second step says so, with the words of the pages ("Too many tries" with the
                // wait) and the `Retry-After` of the next answer, with the status of a wrong code
                $closed = SecondFactorTries::closedRefusal($user);
                if ($closed !== null) {
                    return self::authenticationIssue(SecondFactorTries::waitWords($closed), ['two_factor_required' => true])
                        ->withHeaders($closed->getHeaders());
                }

                return self::authenticationIssue('The two-factor code is not valid.', ['two_factor_required' => true]);
            }
        }

        // As the web sign-in does: the password is hashed again when the cost of the hash changed (ADR 0078)
        if (config()->boolean('hashing.rehash_on_login', true)) {
            Auth::guard('web')->getProvider()->rehashPasswordIfRequired($user, ['password' => $input['password']]);
        }

        Auth::login($user);
        Log::info('Authenticated through the API', ['user' => $user->cuid]);

        // Initialize the session
        session()->regenerate();

        if ($request->boolean('includeToken')) {
            // The password (and the second factor) stand behind this token: every ability, for 12 hours (ADR 0022)
            $tokenValidUntil = now()->addHours(12);
            $token = $user->createToken('api', ['*'], $tokenValidUntil)->plainTextToken;

            return self::success("Welcome to Knowii's API 🎉", null, [
                'token' => $token,
                'tokenValidUntil' => $tokenValidUntil,
            ]);
        }

        return self::success("Welcome to Knowii's API 🎉", null, null);
    }

    /**
     * The least time of a password check, in microseconds: `auth.timebox_duration`, 200 ms by default, as the web sign-in
     */
    private static function timeboxMicroseconds(): int
    {
        $duration = config('auth.timebox_duration', 200000);

        return is_int($duration) && $duration > 0 ? $duration : 200000;
    }
}
