<?php

namespace App\Support;

use App\Exceptions\OpenIdConnectException;
use App\Models\User;

/**
 * The checks of a new sign-in at the provider (ADR 0052), for the deletion of an account without a password and for the
 * proof of a sensitive action (ADR 0078). The callback of the provider calls it after the checks of the ID token (issuer,
 * audience, signature, expiry, nonce) and after it checked that the member who comes back is the one who started the flow.
 * In this order:
 *
 * 1. `auth_time` is present and an integer. This is the proof: the browser can remove `max_age` from the request, and a
 *    provider can ignore it.
 * 2. `auth_time` is at most services.oidc.fresh_sign_in_seconds old, and not more than 60 seconds in the future.
 * 3. `auth_time` is not before the start of this flow (60 seconds of clock difference allowed). A provider that ignores
 *    `max_age` and `prompt` sends the time of an older sign-in.
 * 4. `sub` is exactly the identifier of the identity that is connected to this account at the issuer of the token.
 */
final class NewSignIn
{
    /**
     * The clock of the provider may be a little ahead of ours
     */
    public const int CLOCK_SKEW_SECONDS = 60;

    /**
     * @param  string  $what  What the sign-in confirms, in the words of a refusal: "the deletion", "this change"
     * @return int The time of the sign-in (`auth_time`)
     *
     * @throws OpenIdConnectException
     */
    public static function check(User $member, OpenIdIdentity $identity, int $flowStartedAt, string $what): int
    {
        $connected = $member->identities()->where('issuer', $identity->issuer)->first();
        if ($connected === null) {
            throw new OpenIdConnectException('no_identity', 'This account is not connected to this sign-in provider. Your account was not changed.');
        }

        $authTime = $identity->authTime;
        if ($authTime === null) {
            throw new OpenIdConnectException('no_auth_time', sprintf('The sign-in provider did not confirm a new sign-in, so we cannot confirm %s. Your account was not changed.', $what));
        }
        $now = now()->getTimestamp();
        if ($authTime < $now - OpenIdConnect::freshSignInSeconds()) {
            throw new OpenIdConnectException('old_auth_time', sprintf('This sign-in was not new enough to confirm %s. Please try again, and sign in when the provider asks you to. Your account was not changed.', $what));
        }
        if ($authTime < $flowStartedAt - self::CLOCK_SKEW_SECONDS) {
            throw new OpenIdConnectException('sign_in_before_flow', sprintf('The sign-in provider did not ask you to sign in again, so we cannot confirm %s. Please try again, and sign in when the provider asks you to. Your account was not changed.', $what));
        }
        if ($authTime > $now + self::CLOCK_SKEW_SECONDS) {
            throw new OpenIdConnectException('future_auth_time', 'The time of this sign-in could not be checked. Please try again. Your account was not changed.');
        }

        if (! hash_equals($connected->subject, $identity->subject)) {
            throw new OpenIdConnectException('wrong_subject', 'You signed in with another account than the one that is connected here. Please try again with the connected account. Your account was not changed.');
        }

        return $authTime;
    }
}
