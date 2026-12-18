# 0078. A sensitive action of an account asks for a proof, and a new password has 12 characters

- Status: Accepted
- Date: 2026-12-18
- Issue: none
- Pull request: none
- Amends: [0022](0022-api-token-abilities.md) (the API tokens page), [0052](0052-account-deletion-after-a-new-sign-in.md) (the proof of a new sign-in guards more actions), [0066](0066-the-session-version-ends-the-other-sessions-of-an-account.md) (a change or a reset of the password), [0067](0067-the-tries-of-the-current-password-count-for-what-signed-the-request-in.md) (the confirmation of the password has a limit per account)

## Context

Some actions change how an account is entered or used from outside: a new API token or new abilities of a token, a change of the email address, the connection or the disconnection of a provider account, "Log out other browser sessions", and the settings of the second factor. An account with a password confirms some of them with the password; an account without a password (made by the provider, ADR 0045) had no proof for them, except the deletion of the account (ADR 0052).

The rule of a new password was the default of the framework: 8 characters. The owner decided (2026-11-24) that a new password has at least 12 characters and is not a known leaked password, with an instance setting for the check of the leaked passwords.

## Decision

### One proof for every sensitive action

1. `App\Support\ActionProof` answers one question for every sensitive route: is the action proved now, for the session of the request. Each account has one kind of proof:
   1. `password`: an account with a password confirms it (`POST /user/confirm-password`), for `auth.password_timeout` seconds.
   2. `sign_in`: an account without a password that is connected to the provider of the instance signs in again at the provider: `POST /auth/oidc/confirm`, the same request as the proof of a deletion (`max_age=0`, `prompt=login`) and the same checks of the new sign-in (`auth_time`, `App\Support\NewSignIn`).
   3. `sign_in_link`: an account without a password and without such a connection opens a new sign-in link of its address: `POST /user/confirm-with-link` sends it, and its use in a session of the same account records the proof. A sign-in with a link records it too.
2. The proof of a new sign-in is recorded in the session, with its kind, never on the account: another session or an API token of the account never uses it. It holds for `OIDC_FRESH_SIGN_IN_SECONDS` (300 by default) after the sign-in. Only the kind of the account proves its actions.
3. The middleware `action.proof` (`App\Http\Middleware\RequireActionProof`) asks it on the routes: the creation of a token and the change of its abilities (`api-tokens.store`, `api-tokens.update`), the connection of a provider account (`oidc.connect`) and its disconnection (`DELETE /api/v1/user/identities/{identityCuid}`). The profile form (a change of the address) and "Log out other browser sessions" ask the same question for an account without a password; an account with a password types its password there, as before. Without the proof: a page of an account with a password goes to the confirmation of the password, a request that expects JSON gets 423, and the API gets a business error (422) with `metadata.proof_url`.
4. An API token proves nothing. A route of the API that asks for the proof lets a token of an account with a password through with its ability, and refuses a token of an account without a password with a business error that sends the member to the page.
5. The deletion of an API token asks for nothing: it only removes an access. The creation and the change of a token have a limit per account (`Constants::API_TOKEN_CHANGES_PER_MINUTE`).
6. The screens send the member to the proof and bring them back to the page of the action (`return`: the profile or the API tokens page), which says until when the proof holds; the member then starts the action again.
7. "Log out other browser sessions" is offered to an account without a password: with the proof, it ends the other sessions (ADR 0066) without a password.

### The settings of the second factor

8. The settings of a second factor that is on ask for a code of the second factor beside the confirmation of the password: show the recovery codes, show the secret or the QR code, make new recovery codes, turn it off (the middleware `two-factor.code`). A code is confirmed once (`POST /user/confirm-two-factor-code`, with the tries of `App\Support\SecondFactorTries`) and holds for the session as long as a confirmation of the password. The code that confirms the set-up confirms it too. While the second factor is set up and not confirmed, the account needs no code.

### The password

9. A new password (the page of the sign-up link, the change, the reset) has at least 12 characters (`Constants::MIN_LENGTH_USER_PASSWORD`). With the instance setting `PASSWORD_REFUSE_LEAKED` (on by default) it is also refused when the public service of leaked passwords knows it: the server sends the first 5 characters of the SHA-1 hash of the password, never the password. When the service does not answer, the password is accepted. A shorter password of before still signs in.
10. The API sign-in hashes the password again when the cost of the hash changed, as the web sign-in does.
11. A change or a reset of the password removes the API tokens of the account, in the same write as the new password and the new version of the sessions (ADR 0066). The answer of the change says how many tokens went; a token made after it works.

## Consequences

1. A new sensitive route uses `action.proof`, or asks `ActionProof::isProved()` in its action. A new screen control of such an action uses `ConfirmsPassword` (or `useConfirmsPassword`) with the prop `actionProof` of its page.
2. An account without a password needs a browser for these changes. An account without a password and without a provider account needs its mailbox.
3. Scripts that keep a token across a change of the password need a new token after it.
4. The tests turn the check of the leaked passwords off (`tests/TestCase.php`); a test of the check fakes the service. An instance that cannot reach the service accepts every password of 12 characters or more.

## Alternatives considered

1. The proof on the account, as for a deletion: another session of the account, or a token, could use it in its minutes.
2. A link of a mail for every account without a password: an account with a provider account proves more with the provider, and the mail depends on the delivery.
3. Keep the tokens after a change of the password and say it on the page: a person who changes the password expects that the accesses of before end with it.
