<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The code of the second factor that the settings of a second factor that is on ask for, beside the confirmation of the
 * password (ADR 0078): show the recovery codes, show the secret or the QR code, make new recovery codes, turn it off.
 *
 * A code is confirmed once (`POST /user/confirm-two-factor-code`, with the tries of App\Support\SecondFactorTries) and holds
 * for the session as long as a confirmation of the password (`auth.password_timeout`). The code that confirms the set-up of
 * the second factor confirms it too. While the second factor is set up and not confirmed, the account needs no code: the
 * person has none yet.
 */
final class SecondFactorSettingsCode
{
    public const string SESSION_KEY = 'auth.two_factor_code_confirmed_at';

    public const string NEEDED_MESSAGE = 'Enter a code of your authenticator app or a recovery code first.';

    /**
     * Whether the session of the request confirmed a code of the second factor a short time ago, or the account needs none
     */
    public static function isConfirmed(Request $request, User $user): bool
    {
        // A second factor is on with a confirmed secret only. A model that does not hold the two columns reads them as they are
        // stored; when they cannot be read, a code is needed
        $attributes = $user->getAttributes();
        if (! array_key_exists('two_factor_secret', $attributes) || ! array_key_exists('two_factor_confirmed_at', $attributes)) {
            $stored = $user->getKey() === null ? null : User::query()->whereKey($user->getKey())->toBase()->first(['two_factor_secret', 'two_factor_confirmed_at']);
            if ($stored === null) {
                return self::confirmedInSession($request, $user);
            }
            $attributes = (array) $stored;
        }
        if (($attributes['two_factor_secret'] ?? null) === null || ($attributes['two_factor_confirmed_at'] ?? null) === null) {
            return true;
        }

        return self::confirmedInSession($request, $user);
    }

    /**
     * Records a right code in the session, for this account only
     */
    public static function record(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, ['at' => now()->getTimestamp(), 'user' => $user->cuid]);
        }
    }

    private static function confirmedInSession(Request $request, User $user): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $confirmed = $request->session()->get(self::SESSION_KEY);
        $at = is_array($confirmed) ? ($confirmed['at'] ?? null) : null;
        $owner = is_array($confirmed) ? ($confirmed['user'] ?? null) : null;

        return is_int($at) && is_string($owner) && hash_equals($user->cuid, $owner)
            && now()->getTimestamp() - $at < config()->integer('auth.password_timeout');
    }
}
