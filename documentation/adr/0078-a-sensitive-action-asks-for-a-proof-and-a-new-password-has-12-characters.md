# 0078. A sensitive action of an account asks for a proof, and a new password has 12 characters

- Status: Accepted
- Date: 2026-12-18
- Issue: none
- Pull request: #1774
- Amends: [0022](0022-api-token-abilities.md) (the API tokens page), [0045](0045-openid-connect-sign-in.md) (decision 19: the connection and the disconnection), [0058](0058-a-change-of-the-email-address-applies-after-its-confirmation.md) (point 4: an account without a password), [0052](0052-account-deletion-after-a-new-sign-in.md) (the proof of a new sign-in guards more actions), [0066](0066-the-session-version-ends-the-other-sessions-of-an-account.md) (a change or a reset of the password), [0067](0067-the-tries-of-the-current-password-count-for-what-signed-the-request-in.md) (the confirmation of the password has a limit per account)

## Context

Some actions change how an account is entered or used from outside: a new API token or new abilities of a token, a change of the email address, the connection or the disconnection of a provider account, "Sign out of other browsers", and the settings of the second factor. An account with a password confirms some of them with the password; an account without a password (made by the provider, ADR 0045) had no proof for them, except the deletion of the account (ADR 0052).

The rule of a new password was the default of the framework: 8 characters. The owner decided (2026-11-24) that a new password has at least 12 characters and is not a known leaked password, with an instance setting for the check of the leaked passwords.

## Decision

### One proof for every sensitive action

1. `App\Support\ActionProof` answers one question for every sensitive route: is the action proved now, for the session of the request. Each account has one kind of proof:
   1. `password`: an account with a password confirms it (`POST /user/confirm-password`), for `auth.password_timeout` seconds.
   2. `sign_in`: an account without a password that is connected to the provider of the instance signs in again at the provider: `POST /auth/oidc/confirm`, the same request as the proof of a deletion (`max_age=0`, `prompt=login`) and the same checks of the new sign-in (`auth_time`, `App\Support\NewSignIn`).
   3. `sign_in_link`: an account without a password and without such a connection opens a link that `POST /user/confirm-with-link` sends to its address. The mail and the page of that link say that it confirms a change in the browser where the account is signed in; it never signs a person in, and its use in a session of the same account records the proof. The request has its own limit per account (`Constants::PROOF_LINKS_PER_MINUTE`, `Constants::PROOF_LINKS_PER_HOUR`), the link has the numbers of the sign-in links with counts of its own, per account (one a minute; 10 a day, then one more at most every 3 hours: `AccountMailCaps::takeProofLink()`), so the form of the sign-in link and this link never take a place of each other, and the answer says what happened: the link went, a link went less than a minute ago, or the account got all its links of the day. A sign-in with a link also records the proof of the new session.
2. The proof of a new sign-in is recorded in the session, with its kind, never on the account: another session or an API token of the account never uses it. It holds for `OIDC_FRESH_SIGN_IN_SECONDS` (300 by default) after the sign-in. Only the kind of the account proves its actions, and only for the account that made it (the proof holds its cuid). The pages ask the server for the state of the proof when their dialog opens and when their tab gets the focus again (`GET /user/action-proof`).
3. The middleware `action.proof` (`App\Http\Middleware\RequireActionProof`) asks it on the routes: the creation of a token and the change of its abilities (`api-tokens.store`, `api-tokens.update`), the connection of a provider account (`oidc.connect`) and its disconnection (`DELETE /api/v1/user/identities/{identityCuid}`). The profile form (a change of the address) and "Sign out of other browsers" ask the same question for an account without a password; an account with a password types its password there, as before. Without the proof: a page of an account with a password goes to the confirmation of the password, a request that expects JSON gets 423, and the API gets a business error (422) with `metadata.proof_url`.
4. An API token proves nothing. A route of the API that asks for the proof lets a token of an account with a password through with its ability, and refuses a token of an account without a password with a business error that sends the member to the page.
5. The deletion of an API token asks for nothing: it only removes an access. The creation and the change of a token have a limit per account (`Constants::API_TOKEN_CHANGES_PER_MINUTE`).
6. The screens send the member to the proof and bring them back to the page of the action (`return`: the profile or the API tokens page), which says until when the proof holds; the member then starts the action again.
7. "Sign out of other browsers" is offered to an account without a password: with the proof, it ends the other sessions (ADR 0066) without a password.

### The settings of the second factor

8. The settings of a second factor that is on ask for a code of the second factor beside the confirmation of the password: show the recovery codes, show the secret or the QR code, make new recovery codes, turn it off (the middleware `two-factor.code`). A code is confirmed once (`POST /user/confirm-two-factor-code`, with the tries of `App\Support\SecondFactorTries`) and holds for the session as long as a confirmation of the password. The code is bound to the account that confirmed it. The step that turns the second factor on (`POST /user/confirmed-two-factor-authentication`) is for a first set-up only: an account whose second factor is on is refused there. Its code counts with every other check of a code (`App\Support\SecondFactorTries`, with its limits and its locks), and only a right code also confirms the settings for the session, so that the recovery codes show after the set-up. While the second factor is set up and not confirmed, the account needs no code. A person who lost the authenticator app and has no recovery code left writes to the operator of the instance.

### The password

9. A new password (the page of the sign-up link, the change, the reset) has at least 12 characters (`Constants::MIN_LENGTH_USER_PASSWORD`). With the instance setting `PASSWORD_REFUSE_LEAKED` (on by default) it is also refused when the public service of leaked passwords knows it: the server sends the first 5 characters of the SHA-1 hash of the password, never the password. When the service does not answer within 3 seconds (`auth.password_leaked_timeout`), the password is accepted and the log gets one warning line, without the password or its hash. An empty value of the setting keeps it on; `false`, `0`, `off` and `no` turn it off. A shorter password of before still signs in.
10. The API sign-in hashes the password again when the cost of the hash changed, as the web sign-in does.
11. A change or a reset of the password removes the API tokens of the account, in the same write as the new password and the new version of the sessions (ADR 0066). The answer of the change says how many tokens went; a token made after it works.

## Consequences

1. A new sensitive route uses `action.proof`, or asks `ActionProof::isProved()` in its action. A new screen control of such an action uses `ConfirmsPassword` (or `useConfirmsPassword`) with the prop `actionProof` of its page.
2. An account without a password needs a browser for these changes. An account without a password and without a provider account needs its mailbox.
3. Scripts that keep a token across a change of the password need a new token after it.
4. The tests turn the check of the leaked passwords off (`tests/TestCase.php`); a test of the check fakes the service. An instance that cannot reach the service accepts every password of 12 characters or more.
5. A provider that does not send `auth_time`, or does not ask for a new sign-in, cannot make the proof: an account that signs in only with that provider cannot make a sensitive change. The page says the way out: choose a password with "Forgot your password?" on the sign-in page, then confirm with it. `SELF_HOSTING.md` says it.

## Alternatives considered

1. The proof on the account, as for a deletion: another session of the account, or a token, could use it in its minutes.
2. A link of a mail for every account without a password: an account with a provider account proves more with the provider, and the mail depends on the delivery.
3. Keep the tokens after a change of the password and say it on the page: a person who changes the password expects that the accesses of before end with it.
