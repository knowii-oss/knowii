<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Auth\ConfirmsAccountDeletions;
use App\Contracts\Auth\ReadsOpenIdConnectIdentities;
use App\Contracts\Auth\SignsInWithOpenIdConnect;
use App\Enums\KnowiiAccountDeletionProof;
use App\Enums\KnowiiReplaysOfAccount;
use App\Exceptions\OpenIdConnectException;
use App\Http\Controllers\Controller;
use App\Http\Requests\TwoFactorLoginRequest;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\ActionProof;
use App\Support\EntitlementReads;
use App\Support\Landing;
use App\Support\NewSignIn;
use App\Support\OpenIdConnect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign in with an OpenID Connect provider, or connect it to the account of a signed-in member (#1385, ADR 0045), or
 * prove with a new sign-in that a member without a password wants to delete the account (#1521, ADR 0052). Without the
 * configuration, every route answers 404.
 *
 * The flow data (`state`, `nonce`, the PKCE verifier, its purpose, who started it and when) lives in the session and is
 * used once: the callback reads and deletes it first, so that no failure leaves a reusable flow behind. The three
 * purposes share the one callback address that the provider knows: the callback tells them apart by the purpose that the
 * server stored with the flow, never by a parameter of the browser. The intended address of the session (#1387: the page
 * that a visitor was reading) is kept, so that the sign-in brings the member back to it.
 */
class OpenIdConnectController extends Controller
{
    public const string SESSION_KEY = 'oidc.flow';

    /**
     * The purpose of a flow. A flow without a purpose (started before #1521) is a sign-in or a connection, as before.
     */
    private const string PURPOSE_SIGN_IN = 'sign_in';

    private const string PURPOSE_CONNECT = 'connect';

    private const string PURPOSE_DELETION = 'deletion';

    private const string PURPOSE_PROOF = 'proof';

    /**
     * The flash data of the result of a proof, for the deletion section of the profile page
     */
    public const string FLASH_DELETION_STATUS = 'account_deletion_status';

    public const string FLASH_DELETION_ERROR = 'account_deletion_error';

    public const string FLASH_DELETE_CONTENT = 'account_deletion_delete_content';

    public const string FLASH_REPLAYS = 'account_deletion_replays';

    private const int FLOW_MINUTES = 10;

    private const int MAX_CODE_LENGTH = 2048;

    /**
     * A guest signs in. A signed-in member never starts a flow here: a plain link can be opened by another site in the
     * browser of a member, and the provider account of an attacker would then be connected to the account of the member.
     * A member connects an account with connect().
     */
    public function redirect(Request $request, ReadsOpenIdConnectIdentities $client): RedirectResponse
    {
        abort_unless(OpenIdConnect::enabled(), 404);

        if ($request->user() instanceof User) {
            return redirect()->route('dashboard');
        }

        return $this->start($request, $client, null, self::PURPOSE_SIGN_IN);
    }

    /**
     * A signed-in member connects a provider account, from the profile settings. A POST (so the request carries the
     * CSRF token of the member), after the proof of the sensitive actions of the account (the middleware `action.proof`,
     * ADR 0078): the password confirmed a moment ago, or a new sign-in for an account without a password. The account gets
     * one more way in, so the member proves who they are first.
     */
    public function connect(Request $request, ReadsOpenIdConnectIdentities $client): Response
    {
        abort_unless(OpenIdConnect::enabled(), 404);

        $member = $request->user();
        abort_unless($member instanceof User, 401);

        // The address of the provider is outside the application: Inertia needs a full page visit
        return Inertia::location($this->start($request, $client, $member, self::PURPOSE_CONNECT));
    }

    /**
     * A signed-in member without a password, connected to the provider, proves a sensitive action with a new sign-in (ADR
     * 0078): the same request to the provider as the proof of a deletion (a new sign-in, `max_age=0`), from the page of the
     * action (`return`: a name of ActionProof::RETURN_PAGES). The callback records the proof in the session and goes back to
     * that page. Another account is refused with a plain sentence on that page.
     */
    public function confirm(Request $request, ReadsOpenIdConnectIdentities $client): Response
    {
        abort_unless(OpenIdConnect::enabled(), 404);

        $member = $request->user();
        abort_unless($member instanceof User, 401);

        $returnRoute = ActionProof::returnRoute($request->string('return')->value());
        if (ActionProof::kindOf($member) !== ActionProof::SIGN_IN) {
            $e = $member->hasPassword()
                ? new OpenIdConnectException('has_password', 'This account has a password: confirm your password.')
                : new OpenIdConnectException('no_identity', 'This account is not connected to this sign-in provider: confirm with a sign-in link.');

            return $this->failProof($member, $e, $returnRoute);
        }

        return Inertia::location($this->start($request, $client, $member, self::PURPOSE_PROOF, returnRoute: $returnRoute));
    }

    /**
     * A signed-in member without a password starts the proof of a deletion (#1521, ADR 0052), from the deletion section
     * of the profile settings: a POST with the CSRF token of the member. The provider is asked for a new sign-in. Only an
     * account without a password and with a connected account of this provider can make it. The choice "also delete my
     * posts, comments and messages" goes with the flow and comes back with the result.
     */
    public function confirmDeletion(Request $request, ReadsOpenIdConnectIdentities $client): Response
    {
        abort_unless(OpenIdConnect::enabled(), 404);

        $member = $request->user();
        abort_unless($member instanceof User, 401);

        /** @var array<array-key, scalar|array<array-key, scalar|null>|null> $input */
        $input = $request->only(['delete_content', 'replays', 'replay_events']);
        $choices = self::choicesOf($input);
        $proof = AccountDeletion::proofOf($member);
        if ($proof !== KnowiiAccountDeletionProof::SignIn) {
            $e = $proof === KnowiiAccountDeletionProof::Password
                ? new OpenIdConnectException('has_password', 'This account has a password: confirm the deletion with your password.')
                : new OpenIdConnectException('no_identity', AccountDeletion::UNAVAILABLE_MESSAGE);

            return $this->fail($request, $member, $e, self::PURPOSE_DELETION, $choices);
        }

        return Inertia::location($this->start($request, $client, $member, self::PURPOSE_DELETION, $choices));
    }

    /**
     * Open a flow: for a guest who signs in (no member), for the member who connects an account, for the member who
     * proves the intent to delete the account, or for the member who proves a sensitive action. A new flow replaces the one
     * that the session held.
     *
     * @param  array{delete_content?: bool, replays?: ?string, replay_events?: ?string}  $choices
     */
    private function start(Request $request, ReadsOpenIdConnectIdentities $client, ?User $member, string $purpose, array $choices = [], ?string $returnRoute = null): RedirectResponse
    {
        $state = Str::random(48);
        $nonce = Str::random(48);
        $verifier = self::base64Url(random_bytes(48));
        $challenge = self::base64Url(hash('sha256', $verifier, true));

        try {
            $url = $client->authorizationUrl($state, $nonce, $challenge, in_array($purpose, [self::PURPOSE_DELETION, self::PURPOSE_PROOF], true));
        } catch (OpenIdConnectException $e) {
            return $purpose === self::PURPOSE_PROOF && $member instanceof User
                ? $this->failProof($member, $e, $returnRoute ?? ActionProof::returnRoute(null))
                : $this->fail($request, $member, $e, $purpose, $choices);
        }

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'purpose' => $purpose,
            // The member who connects an account or makes the proof: the callback must come back to the same account
            'link_user_id' => $member?->id,
            ...$choices,
            // The page that a proof of a sensitive action goes back to: a route of ActionProof::RETURN_PAGES
            'return_route' => $returnRoute,
            'started_at' => now()->getTimestamp(),
        ]);

        return redirect()->away($url);
    }

    public function callback(Request $request, ReadsOpenIdConnectIdentities $client, SignsInWithOpenIdConnect $signsIn, ConfirmsAccountDeletions $confirmsDeletions): RedirectResponse
    {
        abort_unless(OpenIdConnect::enabled(), 404);

        $member = $request->user();
        // Read and deleted first: the flow is used once, whatever happens next
        $pulled = $request->session()->pull(self::SESSION_KEY);
        /** @var array<array-key, scalar|null>|null $stored The flow that start() stored: each value is narrowed where it is read */
        $stored = is_array($pulled) ? $pulled : null;
        $purpose = self::purposeOf($stored);
        $choices = self::choicesOf($stored ?? []);

        if ($purpose === self::PURPOSE_DELETION) {
            return $this->confirmDeletionCallback($request, $member, $stored, $choices, $client, $confirmsDeletions);
        }
        if ($purpose === self::PURPOSE_PROOF) {
            return $this->confirmCallback($request, $member, $stored, $client);
        }

        try {
            $flow = $this->checkRequest($request, $stored, $member);
            $identity = $client->identity($flow['code'], $flow['verifier'], $flow['nonce']);
            $user = $signsIn->resolve($identity, $member);
        } catch (OpenIdConnectException $e) {
            return $this->fail($request, $member, $e, $purpose);
        }

        // The link is made: the entitlements of the person are read at the provider, in the background (#1386, ADR 0047)
        EntitlementReads::afterSignIn($identity->issuer, $identity->subject);

        // The member connected the account from the profile settings
        if ($member instanceof User) {
            return redirect()->route('profile.show')->with('oidc_status', 'Connected.');
        }

        // The provider replaces the password, never the second factor: the challenge of Fortify comes next
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => false, TwoFactorLoginRequest::STARTED_AT_KEY => TwoFactorLoginRequest::startedNow()]);
            // This challenge replaces an earlier one of this session: the landing that a sign-in link left for it goes (#1612)
            Landing::forgetHeld($request);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();
        Log::info('Signed in with an OpenID Connect provider', ['user' => $user->cuid, 'issuer' => $identity->issuer]);

        return redirect()->intended(route('dashboard'));
    }

    /**
     * The end of the proof of a deletion (#1521, ADR 0052): the same checks of the request and of the ID token as a
     * sign-in, then the checks of the proof (ConfirmAccountDeletion). A GET: it records the proof and never deletes
     * anything. The member goes back to the deletion section, which says the result.
     *
     * @param  array<array-key, scalar|null>|null  $stored
     * @param  array{delete_content: bool, replays: ?string, replay_events: ?string}  $choices
     */
    private function confirmDeletionCallback(Request $request, ?User $member, ?array $stored, array $choices, ReadsOpenIdConnectIdentities $client, ConfirmsAccountDeletions $confirmsDeletions): RedirectResponse
    {
        try {
            $flow = $this->checkRequest($request, $stored, $member);
            // checkRequest() refuses a flow that comes back without the member who started it
            if (! $member instanceof User) {
                throw new OpenIdConnectException('session_changed', 'You signed in or out while this was going on. Try again.');
            }
            $identity = $client->identity($flow['code'], $flow['verifier'], $flow['nonce']);
            $until = $confirmsDeletions->confirm($member, $identity, $flow['started_at']);
        } catch (OpenIdConnectException $e) {
            return $this->fail($request, $member, $e, self::PURPOSE_DELETION, $choices);
        }

        return redirect()->to(AccountDeletion::pageUrl())
            ->with(self::FLASH_DELETION_STATUS, $until->toIso8601String())
            ->with(self::FLASH_DELETE_CONTENT, $choices['delete_content'])
            ->with(self::FLASH_REPLAYS, self::answerOfNow($member, $choices));
    }

    /**
     * What the person chose before they went to the provider: it comes back with them, so nobody is asked twice. `replay_events` says which
     * replays the answer is about, as one text for the session
     *
     * @param  array<array-key, scalar|array<array-key, scalar|null>|null>  $input
     * @return array{delete_content: bool, replays: ?string, replay_events: ?string}
     */
    private static function choicesOf(array $input): array
    {
        [$replays, $events] = [$input['replays'] ?? null, $input['replay_events'] ?? null];

        return [
            'delete_content' => filter_var($input['delete_content'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'replays' => is_string($replays) ? KnowiiReplaysOfAccount::tryFrom($replays)?->value : null,
            'replay_events' => is_array($events) ? implode(',', array_slice(array_filter($events, is_string(...)), 0, AccountDeletion::MAX_REPLAYS)) : (is_string($events) ? $events : null),
        ];
    }

    /**
     * The answer about the replays, unless the person is in another one since they gave it: that is a new question (AccountDeletion::checkReplays)
     *
     * @param  array{delete_content?: bool, replays?: ?string, replay_events?: ?string}  $choices
     */
    private static function answerOfNow(User $member, array $choices): ?string
    {
        $events = $choices['replay_events'] ?? null;

        return $events !== null && AccountDeletion::isInOtherReplays($member, explode(',', $events)) ? null : ($choices['replays'] ?? null);
    }

    /**
     * The end of the proof of a sensitive action (ADR 0078): the same checks of the request and of the ID token as a sign-in,
     * then the checks of a new sign-in (App\Support\NewSignIn), for an account that still needs this proof. A GET: it
     * records the proof in the session, never on the account, and goes back to the page of the action.
     *
     * @param  array<array-key, scalar|null>|null  $stored
     */
    private function confirmCallback(Request $request, ?User $member, ?array $stored, ReadsOpenIdConnectIdentities $client): RedirectResponse
    {
        $storedRoute = $stored['return_route'] ?? null;
        $returnRoute = ActionProof::knownRoute(is_string($storedRoute) ? $storedRoute : null);

        try {
            $flow = $this->checkRequest($request, $stored, $member);
            if (! $member instanceof User) {
                throw new OpenIdConnectException('session_changed', 'You signed in or out while this was going on. Try again.');
            }
            if (ActionProof::kindOf($member) !== ActionProof::SIGN_IN) {
                throw new OpenIdConnectException('no_identity', 'This account does not confirm with this sign-in provider. Your account was not changed.');
            }
            $identity = $client->identity($flow['code'], $flow['verifier'], $flow['nonce']);
            $signedInAt = NewSignIn::check($member, $identity, $flow['started_at'], 'this change');
        } catch (OpenIdConnectException $e) {
            if (! $member instanceof User) {
                return $this->fail($request, $member, $e, self::PURPOSE_PROOF);
            }

            return $this->failProof($member, $e, $returnRoute);
        }

        ActionProof::recordSignIn($request, $member, ActionProof::SIGN_IN, $signedInAt);
        Log::info('Sensitive action confirmed with a new sign-in', ['user' => $member->cuid, 'issuer' => $identity->issuer]);

        return redirect()->route($returnRoute);
    }

    /**
     * A refused proof of a sensitive action: the page of the action, with a plain sentence. The log holds the reason, the
     * issuer and the account
     */
    private function failProof(User $member, OpenIdConnectException $e, string $returnRoute): RedirectResponse
    {
        Log::warning('Sensitive action proof refused', ['reason' => $e->reason, 'issuer' => OpenIdConnect::issuer(), 'user' => $member->cuid]);

        // A provider that does not tell the time of a new sign-in, or does not ask for one, cannot make this proof: the way out
        $message = in_array($e->reason, ['no_auth_time', 'sign_in_before_flow', 'old_auth_time'], true)
            ? $e->getMessage().' '.ActionProof::NO_NEW_SIGN_IN_WAY_OUT
            : $e->getMessage();

        return redirect()->to($returnRoute === ActionProof::RETURN_PAGES['profile'] ? ActionProof::pageUrl() : route($returnRoute))
            ->with(ActionProof::FLASH_ERROR, $message);
    }

    /**
     * The purpose that the server stored with the flow. A flow of an older version has none: a sign-in or a connection.
     *
     * @param  array<array-key, scalar|null>|null  $flow
     */
    private static function purposeOf(?array $flow): string
    {
        if ($flow === null) {
            return self::PURPOSE_SIGN_IN;
        }
        $purpose = $flow['purpose'] ?? null;
        if (in_array($purpose, [self::PURPOSE_SIGN_IN, self::PURPOSE_CONNECT, self::PURPOSE_DELETION, self::PURPOSE_PROOF], true)) {
            return $purpose;
        }

        return ($flow['link_user_id'] ?? null) === null ? self::PURPOSE_SIGN_IN : self::PURPOSE_CONNECT;
    }

    /**
     * Check the callback against the flow that was in the session. The caller read and deleted it first, so that it is
     * used once whatever happens next.
     *
     * @param  array<array-key, scalar|null>|null  $flow
     * @return array{code: string, verifier: string, nonce: string, started_at: int}
     *
     * @throws OpenIdConnectException
     */
    private function checkRequest(Request $request, ?array $flow, ?User $member): array
    {
        if ($flow === null) {
            throw new OpenIdConnectException('no_flow', 'This sign-in expired or was not started here. Try again.');
        }

        $state = $flow['state'] ?? null;
        $verifier = $flow['verifier'] ?? null;
        $nonce = $flow['nonce'] ?? null;
        $startedAt = $flow['started_at'] ?? null;
        $givenState = $request->query('state');
        if (! is_string($state) || ! is_string($verifier) || ! is_string($nonce) || ! is_int($startedAt) || ! is_string($givenState) || ! hash_equals($state, $givenState)) {
            throw new OpenIdConnectException('state_mismatch', 'This sign-in could not be checked. Try again.');
        }
        if ($startedAt < now()->subMinutes(self::FLOW_MINUTES)->getTimestamp()) {
            throw new OpenIdConnectException('flow_expired', 'This sign-in expired. Try again.');
        }

        // The member who started the flow to connect an account is the one who signed in. A flow that a guest started
        // does not go on in a session that is signed in now.
        $linkUserId = $flow['link_user_id'] ?? null;
        if ($linkUserId !== ($member?->id)) {
            throw new OpenIdConnectException('session_changed', 'You signed in or out while this was going on. Try again.');
        }

        // The answer of the provider: an error (its text is never shown), or the issuer that it names (RFC 9207)
        $issuer = $request->query('iss');
        if ($request->query('error') !== null || ($issuer !== null && $issuer !== OpenIdConnect::issuer())) {
            throw new OpenIdConnectException('provider_refused');
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '' || strlen($code) > self::MAX_CODE_LENGTH) {
            throw new OpenIdConnectException('no_code');
        }

        return ['code' => $code, 'verifier' => $verifier, 'nonce' => $nonce, 'started_at' => $startedAt];
    }

    /**
     * A plain message on the sign-in page, or on the profile settings for a member: in the deletion section for a proof
     * (with what the person chose). The log holds the reason, the issuer and the account, never a token, a code, a
     * subject or an address.
     *
     * @param  array{delete_content?: bool, replays?: ?string, replay_events?: ?string}  $choices
     */
    private function fail(Request $request, ?User $member, OpenIdConnectException $e, string $purpose, array $choices = []): RedirectResponse
    {
        $deletion = $purpose === self::PURPOSE_DELETION;
        Log::warning($deletion ? 'Account deletion proof refused' : 'OpenID Connect sign-in refused', [
            'reason' => $e->reason,
            'issuer' => OpenIdConnect::issuer(),
            'user' => $member?->cuid,
        ]);

        if (! $member instanceof User) {
            return redirect()->route('login')->with('oidc_error', $e->getMessage());
        }
        if ($deletion) {
            return redirect()->to(AccountDeletion::pageUrl())
                ->with(self::FLASH_DELETION_ERROR, $e->getMessage())
                ->with(self::FLASH_DELETE_CONTENT, $choices['delete_content'] ?? false)
                ->with(self::FLASH_REPLAYS, self::answerOfNow($member, $choices));
        }

        return redirect()->route('profile.show')->with('oidc_error', $e->getMessage());
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
