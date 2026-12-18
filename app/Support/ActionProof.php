<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Whether a sensitive action of an account is proved now, for the session of the request (ADR 0078). One question for every
 * sensitive route: the creation of an API token and the change of its abilities, a change of the email address, the
 * connection and the disconnection of a provider account, and "Log out other browser sessions".
 *
 * Each account has one kind of proof:
 *
 * 1. `password`: an account with a password confirms it (the confirmation of Fortify, `auth.password_confirmed_at`, for
 *    `auth.password_timeout` seconds).
 * 2. `sign_in`: an account without a password that is connected to the provider of the instance signs in again at the
 *    provider: the checks of the deletion of ADR 0052 (a new sign-in, told by `auth_time`, a short time ago).
 * 3. `sign_in_link`: an account without a password and without such a connection opens a new sign-in link of its address.
 *
 * The proof of a new sign-in is recorded in the session of the request, with its kind, and holds for
 * services.oidc.fresh_sign_in_seconds after the sign-in. It is never on the account: another session or an API token of
 * the account never uses it. An API token proves nothing: a route of the API that asks for a proof lets a token of an
 * account with a password through with its ability, and refuses a token of an account without a password (the member uses
 * the page).
 */
final class ActionProof
{
    public const string PASSWORD = 'password';

    public const string SIGN_IN = 'sign_in';

    public const string SIGN_IN_LINK = 'sign_in_link';

    /**
     * The key of the session of a new sign-in: ['at' => the time of the sign-in, 'by' => its kind, 'user' => the cuid of the
     * account]
     */
    public const string SESSION_KEY = 'auth.signed_in_again';

    /**
     * The flash values of the result of a proof, for one request: a refusal, or "a link was sent"
     */
    public const string FLASH_ERROR = 'action_proof_error';

    public const string FLASH_STATUS = 'action_proof_status';

    /**
     * The way out when the provider does not confirm a new sign-in: a password, which the reset form gives
     */
    public const string NO_NEW_SIGN_IN_WAY_OUT = 'If it happens again, choose a password with "Forgot your password?" on the sign-in page, then confirm with your password.';

    /**
     * The key of the session of the page that a sign-in link of a proof goes back to
     */
    public const string RETURN_SESSION_KEY = 'auth.proof_return';

    /**
     * The anchor of the section of the profile page that offers the proof of a new sign-in
     */
    public const string SECTION_ANCHOR = 'confirm-it-is-you';

    /**
     * The pages that a proof brings the member back to: a name that the browser sends, and its route
     */
    public const array RETURN_PAGES = [
        'profile' => 'profile.show',
        'api-tokens' => 'api-tokens.index',
    ];

    /**
     * The clock of a provider may be a little ahead of ours
     */
    private const int CLOCK_SKEW_SECONDS = 60;

    public static function kindOf(User $user): string
    {
        if ($user->hasPassword()) {
            return self::PASSWORD;
        }

        $issuer = OpenIdConnect::issuer();
        if (OpenIdConnect::enabled() && $issuer !== null && $user->identities()->where('issuer', $issuer)->exists()) {
            return self::SIGN_IN;
        }

        return self::SIGN_IN_LINK;
    }

    /**
     * Whether the session of the request proved the sensitive actions of the account now. Never for an API token, nor for a
     * request without a session
     */
    public static function isProved(Request $request, User $user): bool
    {
        return self::provedUntil($request, $user) !== null;
    }

    /**
     * Until when the proof of the session holds, or null
     */
    public static function provedUntil(Request $request, User $user): ?CarbonImmutable
    {
        if (! RequestCredential::isSession($request, $user)) {
            return null;
        }
        $session = $request->session();
        $now = now()->getTimestamp();

        if (self::kindOf($user) === self::PASSWORD) {
            $confirmedAt = $session->get('auth.password_confirmed_at');
            $until = is_int($confirmedAt) ? $confirmedAt + config()->integer('auth.password_timeout') : null;
        } else {
            $proof = $session->get(self::SESSION_KEY);
            $at = is_array($proof) ? ($proof['at'] ?? null) : null;
            $by = is_array($proof) ? ($proof['by'] ?? null) : null;
            $owner = is_array($proof) ? ($proof['user'] ?? null) : null;
            // Only for the account that made it, and only of the kind of the account
            $until = is_int($at) && $by === self::kindOf($user) && is_string($owner) && hash_equals($user->cuid, $owner) && $at <= $now + self::CLOCK_SKEW_SECONDS
                ? $at + OpenIdConnect::freshSignInSeconds()
                : null;
        }

        return $until !== null && $until > $now ? CarbonImmutable::createFromTimestamp($until) : null;
    }

    /**
     * Records a new sign-in of the account in the session of the request: at the provider (`sign_in`), or with a sign-in link
     * (`sign_in_link`)
     */
    public static function recordSignIn(Request $request, User $user, string $by, int $signedInAt): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, ['at' => $signedInAt, 'by' => $by, 'user' => $user->cuid]);
        }
    }

    /**
     * A route of a page that a proof brings the member back to, as the server stored it: the profile page for any other value
     */
    public static function knownRoute(?string $route): string
    {
        return $route !== null && in_array($route, self::RETURN_PAGES, true) ? $route : self::RETURN_PAGES['profile'];
    }

    /**
     * The route of a page name that the browser sends: the profile page for an unknown name
     */
    public static function returnRoute(?string $page): string
    {
        return $page !== null && array_key_exists($page, self::RETURN_PAGES) ? self::RETURN_PAGES[$page] : self::RETURN_PAGES['profile'];
    }

    /**
     * The words of a refusal of a session without the proof
     */
    public static function neededMessage(User $user): string
    {
        return match (self::kindOf($user)) {
            self::PASSWORD => 'Confirm your password first.',
            self::SIGN_IN => sprintf('Confirm with %s first: sign in again when it asks you to.', OpenIdConnect::label()),
            default => 'Confirm with a sign-in link first: we send it to your email address.',
        };
    }

    /**
     * The words of a refusal of an API token of an account without a password: the proof needs a browser
     */
    public static function tokenRefusedMessage(): string
    {
        return sprintf('This account has no password, so this change needs a new sign-in in a browser. Open %s and make the change there.', self::pageUrl());
    }

    /**
     * The address of the section of the profile page that offers the proof
     */
    public static function pageUrl(): string
    {
        return route('profile.show').'#'.self::SECTION_ANCHOR;
    }

    /**
     * The prop `actionProof` of the pages that hold a sensitive action: the kind of proof of the account, the label of the
     * provider, until when the proof of the session holds, and for one request the result of a proof (`error`, `status`)
     *
     * @return array{kind: string, label: string|null, proved_until: string|null, error: string|null, status: string|null}
     */
    public static function pageProp(Request $request, User $user): array
    {
        $session = $request->hasSession() ? $request->session() : null;
        $error = $session?->get(self::FLASH_ERROR);
        $status = $session?->get(self::FLASH_STATUS);

        return [
            'kind' => self::kindOf($user),
            'label' => OpenIdConnect::enabled() ? OpenIdConnect::label() : null,
            'proved_until' => self::provedUntil($request, $user)?->toIso8601String(),
            'error' => is_string($error) ? $error : null,
            'status' => is_string($status) ? $status : null,
        ];
    }
}
