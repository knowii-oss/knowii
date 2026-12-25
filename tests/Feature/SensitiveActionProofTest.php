<?php

use App\Actions\Auth\MagicLinks;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Auth\SendsMagicLinks;
use App\Mail\MagicLink;
use App\Mail\ProofLink;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\AccountMailCaps;
use App\Support\ActionProof;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * A sensitive action of an account asks for a proof (ADR 0078): the password confirmed a short time ago, or for an account
 * without a password a new sign-in recorded in the session (at the provider, or with a sign-in link). The provider is fake,
 * as in DeleteAccountWithNewSignInTest: HTTP fakes for the discovery document, the keys and the token endpoint, and ID tokens
 * that the test signs with an Ed25519 key made at run time.
 */

const PROOF_ISSUER = 'https://id.example.com';
const PROOF_CLIENT_ID = 'community-client';
const PROOF_SUBJECT = 'subject-of-the-member';

/**
 * @param  array<string, mixed>  $override
 */
function proofIdToken(array $override = []): string
{
    $claims = [
        'iss' => PROOF_ISSUER,
        'aud' => PROOF_CLIENT_ID,
        'sub' => PROOF_SUBJECT,
        'iat' => now()->getTimestamp() - 2,
        'exp' => now()->getTimestamp() + 300,
        'auth_time' => now()->getTimestamp() - 5,
        'nonce' => test()->proofNonce,
        'email' => 'member@example.com',
        'email_verified' => true,
        ...$override,
    ];

    return JWT::encode($claims, test()->proofKey['secret'], 'EdDSA', 'key-1');
}

/**
 * An account with a password, or without one: connected to the provider (`sign_in`), or not (`sign_in_link`)
 */
function proofMember(string $kind, string $email = 'member@example.com'): User
{
    $member = User::factory()->withUserProfile()->withPersonalCommunity()->create(['email' => $email]);
    if ($kind !== ActionProof::PASSWORD) {
        $member->forceFill(['password' => null])->save();
    }
    if ($kind === ActionProof::SIGN_IN) {
        UserIdentity::factory()->create(['user_id' => $member->id, 'issuer' => PROOF_ISSUER, 'subject' => PROOF_SUBJECT]);
    }

    return $member->fresh() ?? $member;
}

/**
 * The member makes the proof that the account needs, in the session of the test: the password, a new sign-in at the provider,
 * or a sign-in link
 */
function proofMake(User $member): void
{
    match (ActionProof::kindOf($member)) {
        ActionProof::PASSWORD => test()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]),
        ActionProof::SIGN_IN => proofWithProvider()->assertRedirect(route('api-tokens.index')),
        default => proofWithLink()->assertRedirect(route('api-tokens.index')),
    };
}

/**
 * A new sign-in at the provider, from the "API tokens" page
 *
 * @param  array<string, mixed>  $claims
 */
function proofWithProvider(array $claims = []): TestResponse
{
    $start = test()->post('/auth/oidc/confirm', ['return' => 'api-tokens']);
    $start->assertRedirect();
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['max_age'] ?? null)->toBe('0')->and($query['prompt'] ?? null)->toBe('login');
    test()->proofNonce = $query['nonce'] ?? null;
    test()->proofIdToken = proofIdToken($claims);

    return test()->get('/auth/oidc/callback?'.http_build_query(['code' => 'auth-code', 'state' => $query['state'] ?? '']));
}

/**
 * A new sign-in link, asked from the "API tokens" page and opened in the same browser
 */
function proofWithLink(): TestResponse
{
    test()->post('/user/confirm-with-link', ['return' => 'api-tokens'])->assertRedirect()->assertSessionHasNoErrors();
    $token = null;
    Mail::assertQueued(ProofLink::class, function (ProofLink $mail) use (&$token): bool {
        $token = $mail->token;

        return true;
    });
    expect($token)->toBeString();
    test()->get('/login/link/'.$token)->assertOk();

    return test()->post('/login/link/'.$token);
}

function proofStateful(): TestCase
{
    return test()->withHeaders(['Referer' => config('app.url'), 'Origin' => config('app.url')]);
}

beforeEach(function () {
    Mail::fake();
    config([
        'app.url' => 'http://localhost',
        'services.oidc' => [
            'issuer' => PROOF_ISSUER,
            'client_id' => PROOF_CLIENT_ID,
            'client_secret' => 'a-secret-that-is-not-real',
            'scopes' => 'openid profile email',
            'label' => 'Example account',
            'fresh_sign_in_seconds' => 300,
        ],
    ]);

    $pair = sodium_crypto_sign_keypair();
    $this->proofKey = [
        'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        'jwk' => ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'use' => 'sig', 'alg' => 'EdDSA', 'x' => rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($pair)), '+/', '-_'), '=')],
    ];
    $this->proofIdToken = '';
    $this->proofNonce = null;

    Http::preventStrayRequests();
    Http::fake([
        'id.example.com/.well-known/openid-configuration' => fn () => Http::response([
            'issuer' => PROOF_ISSUER,
            'authorization_endpoint' => PROOF_ISSUER.'/authorize',
            'token_endpoint' => PROOF_ISSUER.'/token',
            'jwks_uri' => PROOF_ISSUER.'/jwks',
            'response_types_supported' => ['code'],
            'code_challenge_methods_supported' => ['S256'],
            'id_token_signing_alg_values_supported' => ['EdDSA'],
        ]),
        'id.example.com/jwks' => fn () => Http::response(['keys' => [$this->proofKey['jwk']]]),
        'id.example.com/token' => fn () => Http::response(['access_token' => 'AT-SECRET', 'token_type' => 'Bearer', 'id_token' => $this->proofIdToken]),
    ]);
});

dataset('kinds of account', [
    'with a password' => [ActionProof::PASSWORD],
    'without a password, connected to the provider' => [ActionProof::SIGN_IN],
    'without a password and without a connection' => [ActionProof::SIGN_IN_LINK],
]);

// ---------------------------------------------------------------------------------------------------------------------
// The API tokens
// ---------------------------------------------------------------------------------------------------------------------

test('creating an API token asks for the proof first', function (string $kind) {
    $member = proofMember($kind);
    $this->actingAs($member);

    $this->post('/user/api-tokens', ['name' => 'Script', 'permissions' => ['posts:read']]);
    $this->postJson('/user/api-tokens', ['name' => 'Script', 'permissions' => ['posts:read']])->assertStatus(423)->assertJsonPath('proof', $kind);
    expect($member->tokens()->count())->toBe(0);

    proofMake($member);
    $this->post('/user/api-tokens', ['name' => 'Script', 'permissions' => ['posts:read']])->assertSessionHasNoErrors()->assertSessionHas('flash.token');
    expect($member->tokens()->count())->toBe(1);
})->with('kinds of account');

test('changing the abilities of an API token asks for the proof first', function (string $kind) {
    $member = proofMember($kind);
    $token = $member->tokens()->create(['name' => 'Script', 'token' => hash('sha256', 'x'), 'abilities' => ['posts:read']]);
    $this->actingAs($member);

    $this->putJson('/user/api-tokens/'.$token->id, ['permissions' => ['posts:read', 'messages:read']])->assertStatus(423);
    expect($token->fresh()?->abilities)->toBe(['posts:read']);

    proofMake($member);
    $this->put('/user/api-tokens/'.$token->id, ['permissions' => ['posts:read', 'messages:read']])->assertSessionHasNoErrors();
    expect($token->fresh()?->abilities)->toBe(['posts:read', 'messages:read']);
})->with('kinds of account');

test('a page without the proof goes to the confirmation of the password, or gets the words of a new sign-in', function () {
    $this->actingAs(proofMember(ActionProof::PASSWORD))
        ->post('/user/api-tokens', ['name' => 'Script'])->assertRedirect(route('password.confirm'));

    newBrowser();
    $member = proofMember(ActionProof::SIGN_IN_LINK, 'other@example.com');
    $this->actingAs($member)->post('/user/api-tokens', ['name' => 'Script'])
        ->assertSessionHasErrors(['proof' => 'Confirm with a sign-in link first: we send it to your email address.']);
});

test('deleting an API token asks for nothing', function () {
    $member = proofMember(ActionProof::PASSWORD);
    $token = $member->tokens()->create(['name' => 'Script', 'token' => hash('sha256', 'x'), 'abilities' => ['posts:read']]);

    $this->actingAs($member)->delete('/user/api-tokens/'.$token->id)->assertStatus(303);
    expect($member->tokens()->count())->toBe(0);
});

test('an old proof is refused', function (string $kind) {
    $member = proofMember($kind);
    $this->actingAs($member);
    proofMake($member);

    $this->travel($kind === ActionProof::PASSWORD ? config()->integer('auth.password_timeout') + 1 : 301)->seconds();
    $this->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);
    expect($member->tokens()->count())->toBe(0);
})->with('kinds of account');

test('the creation and the change of the API tokens have a limit per account', function () {
    $member = proofMember(ActionProof::PASSWORD);
    $this->actingAs($member)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    for ($i = 0; $i < Constants::API_TOKEN_CHANGES_PER_MINUTE; $i++) {
        $this->post('/user/api-tokens', ['name' => 'Script '.$i])->assertSessionHasNoErrors();
    }
    $this->post('/user/api-tokens', ['name' => 'One more'])->assertTooManyRequests();
    $this->put('/user/api-tokens/'.$member->tokens()->firstOrFail()->id, ['permissions' => []])->assertTooManyRequests();
    expect($member->tokens()->count())->toBe(Constants::API_TOKEN_CHANGES_PER_MINUTE);
});

test('the API tokens page gives the kind of proof and until when the proof of the session holds', function (string $kind) {
    $member = proofMember($kind);
    $this->actingAs($member);

    $this->get('/user/api-tokens')->assertInertia(fn ($page) => $page
        ->where('actionProof.kind', $kind)
        ->where('actionProof.proved_until', null));

    proofMake($member);
    $this->get('/user/api-tokens')->assertInertia(fn ($page) => $page->where('actionProof.proved_until', fn (?string $until): bool => is_string($until)));
})->with('kinds of account');

// ---------------------------------------------------------------------------------------------------------------------
// The proofs of a new sign-in
// ---------------------------------------------------------------------------------------------------------------------

test('a new sign-in at the provider is recorded in the session, not on the account, and brings the member back', function () {
    $member = proofMember(ActionProof::SIGN_IN);
    $this->actingAs($member);
    $authTime = now()->getTimestamp() - 5;

    proofWithProvider(['auth_time' => $authTime])->assertRedirect(route('api-tokens.index'));

    expect(session(ActionProof::SESSION_KEY))->toBe(['at' => $authTime, 'by' => ActionProof::SIGN_IN, 'user' => $member->cuid])
        ->and($member->fresh()?->deletion_signed_in_at)->toBeNull();
});

test('the page starts the new sign-in with an Inertia request: the browser leaves for the provider by a visit, not by a form', function () {
    $this->actingAs(proofMember(ActionProof::SIGN_IN));

    $response = $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])->post('/auth/oidc/confirm', ['return' => 'profile']);

    // 409 with the address: Inertia opens it as a page visit, which the form-action policy does not check
    $response->assertStatus(409);
    expect((string) $response->headers->get('X-Inertia-Location'))->toStartWith(PROOF_ISSUER.'/authorize?');
});

test('a sign-in at the provider that is not new, or of another account of the provider, proves nothing', function (array $claims) {
    $member = proofMember(ActionProof::SIGN_IN);
    $this->actingAs($member);

    proofWithProvider($claims)->assertRedirect(route('api-tokens.index'))->assertSessionHas('action_proof_error');

    expect(session(ActionProof::SESSION_KEY))->toBeNull();
    $this->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);
})->with([
    'an old sign-in' => [['auth_time' => now()->getTimestamp() - 3600]],
    'no time of the sign-in' => [['auth_time' => null]],
    'another account' => [['sub' => 'subject-of-somebody-else']],
]);

test('only the kind of proof of the account proves its actions', function () {
    // A connected account without a password needs the provider: a sign-in link is not its proof
    $member = proofMember(ActionProof::SIGN_IN);
    $this->actingAs($member)->post('/user/confirm-with-link', ['return' => 'profile'])->assertSessionHasErrors('proof');
    Mail::assertNothingQueued();
    $this->withSession([ActionProof::SESSION_KEY => ['at' => now()->getTimestamp(), 'by' => ActionProof::SIGN_IN_LINK, 'user' => $member->cuid]])
        ->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);

    // An account with a password confirms its password
    newBrowser();
    $other = User::factory()->withUserProfile()->create();
    $this->actingAs($other)->post('/auth/oidc/confirm', ['return' => 'profile'])->assertRedirect(ActionProof::pageUrl())->assertSessionHas('action_proof_error');
    $this->withSession([ActionProof::SESSION_KEY => ['at' => now()->getTimestamp(), 'by' => ActionProof::SIGN_IN, 'user' => $other->cuid]])
        ->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);
});

test('a sign-in link of another account proves nothing and is not used up', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $other = User::factory()->withUserProfile()->create(['email' => 'other@example.com']);
    $other->forceFill(['password' => null])->save();

    $this->actingAs($other)->post('/user/confirm-with-link');
    $token = null;
    Mail::assertQueued(ProofLink::class, function (ProofLink $mail) use (&$token): bool {
        $token = $mail->token;

        return true;
    });

    newBrowser();
    $this->actingAs($member)->post('/login/link/'.$token)->assertRedirect(route('dashboard'));
    expect(session(ActionProof::SESSION_KEY))->toBeNull();

    newBrowser();
    $this->actingAs($other->fresh())->post('/login/link/'.$token)->assertRedirect(route('profile.show'));
    expect(session(ActionProof::SESSION_KEY))->toMatchArray(['by' => ActionProof::SIGN_IN_LINK]);
});

test('a sign-in with a link records the proof of the new session', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $this->post('/login/link', ['email' => 'member@example.com']);
    $token = null;
    Mail::assertQueued(MagicLink::class, function (MagicLink $mail) use (&$token): bool {
        $token = $mail->token;

        return true;
    });

    $this->post('/login/link/'.$token)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($member);
    $this->postJson('/user/api-tokens', ['name' => 'Script'])->assertRedirect();
    expect($member->tokens()->count())->toBe(1);
});

test('the proof of one session proves nothing for another session of the account', function () {
    $member = proofMember(ActionProof::SIGN_IN);
    $this->actingAs($member);
    proofWithProvider()->assertRedirect(route('api-tokens.index'));

    newBrowser();
    $this->actingAs($member)->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);
});

// ---------------------------------------------------------------------------------------------------------------------
// The address, the provider accounts, the other sessions
// ---------------------------------------------------------------------------------------------------------------------

test('an account without a password changes its address only with the proof', function (string $kind) {
    $member = proofMember($kind);
    $this->actingAs($member);

    $this->put('/user/profile-information', ['name' => 'Ada', 'email' => 'new@example.com'])
        ->assertSessionHasErrorsIn('updateProfileInformation', ['email']);
    expect($member->fresh()?->pending_email)->toBeNull();

    // The other fields need no proof
    $this->put('/user/profile-information', ['name' => 'Ada L.', 'email' => 'member@example.com'])->assertSessionHasNoErrors();
    expect($member->fresh()?->name)->toBe('Ada L.');

    proofMake($member);
    $this->put('/user/profile-information', ['name' => 'Ada', 'email' => 'new@example.com'])->assertSessionHasNoErrors();
    expect($member->fresh()?->pending_email)->toBe('new@example.com');
})->with([
    'connected to the provider' => [ActionProof::SIGN_IN],
    'without a connection' => [ActionProof::SIGN_IN_LINK],
]);

test('connecting a provider account asks for the proof first', function (string $kind) {
    $member = proofMember($kind);
    $this->actingAs($member);

    $this->postJson('/auth/oidc/connect')->assertStatus(423);
    expect(session('oidc.flow'))->toBeNull();

    proofMake($member);
    $this->post('/auth/oidc/connect')->assertRedirectContains(PROOF_ISSUER.'/authorize?');
})->with([
    'with a password' => [ActionProof::PASSWORD],
    'without a password and without a connection' => [ActionProof::SIGN_IN_LINK],
]);

test('disconnecting a provider account from a session asks for the proof first', function (string $kind) {
    $member = proofMember($kind);
    $identity = UserIdentity::factory()->create(['user_id' => $member->id, 'issuer' => 'https://older.example.com']);
    $this->actingAs($member);
    $address = ApiRoutes::path(ApiRoutes::USER_IDENTITY, [ApiRoutes::PARAM_IDENTITY_CUID => $identity->cuid]);

    proofStateful()->deleteJson($address)->assertUnprocessable()->assertJsonPath('metadata.proof_url', ActionProof::pageUrl());
    expect($identity->fresh())->not->toBeNull();

    proofMake($member);
    proofStateful()->deleteJson($address)->assertNoContent();
    expect($identity->fresh())->toBeNull();
})->with('kinds of account');

test('a token disconnects with its ability for an account with a password, and is sent to the page without one', function () {
    $member = proofMember(ActionProof::PASSWORD);
    $identity = UserIdentity::factory()->create(['user_id' => $member->id, 'issuer' => PROOF_ISSUER]);
    Sanctum::actingAs($member, ['identities:write']);
    $this->deleteJson(ApiRoutes::path(ApiRoutes::USER_IDENTITY, [ApiRoutes::PARAM_IDENTITY_CUID => $identity->cuid]))->assertNoContent();

    newBrowser();
    $without = proofMember(ActionProof::SIGN_IN, 'without@example.com');
    $connected = $without->identities()->firstOrFail();
    Sanctum::actingAs($without, ['identities:write']);
    $this->deleteJson(ApiRoutes::path(ApiRoutes::USER_IDENTITY, [ApiRoutes::PARAM_IDENTITY_CUID => $connected->cuid]))
        ->assertUnprocessable()
        ->assertJsonPath('message', ActionProof::tokenRefusedMessage())
        ->assertJsonPath('metadata.proof_url', ActionProof::pageUrl());
    expect($connected->fresh())->not->toBeNull();
});

test('an account without a password logs out its other browser sessions with the proof', function (string $kind) {
    $member = proofMember($kind);
    $this->actingAs($member);

    $this->delete('/user/other-browser-sessions')->assertSessionHasErrors('proof');
    expect($member->fresh()?->session_version)->toBe(0);

    proofMake($member);
    $this->delete('/user/other-browser-sessions')->assertSessionHasNoErrors()->assertStatus(303);
    expect($member->fresh()?->session_version)->toBe(1);
})->with([
    'connected to the provider' => [ActionProof::SIGN_IN],
    'without a connection' => [ActionProof::SIGN_IN_LINK],
]);

test('the profile page gives the kind of proof of the account', function (string $kind) {
    $this->actingAs(proofMember($kind))->get('/user/profile')->assertInertia(fn ($page) => $page
        ->where('actionProof.kind', $kind)
        ->where('actionProof.proved_until', null));
})->with('kinds of account');

// ---------------------------------------------------------------------------------------------------------------------
// The link of a proof
// ---------------------------------------------------------------------------------------------------------------------

/**
 * The token of the last link of a proof that went to the address
 */
function proofLastLinkToken(): ?string
{
    $mail = Mail::queued(ProofLink::class)->last();

    return $mail instanceof ProofLink ? $mail->token : null;
}

test('the answer of a request of a link is true: sent, or a link went less than a minute ago, or the cap of the day', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $this->actingAs($member);

    $this->post('/user/confirm-with-link', ['return' => 'profile'])
        ->assertSessionHas(ActionProof::FLASH_STATUS, fn (string $words): bool => str_starts_with($words, 'We sent a link to your email address.'));
    Mail::assertQueued(ProofLink::class, 1);

    $this->post('/user/confirm-with-link', ['return' => 'profile'])
        ->assertSessionHas(ActionProof::FLASH_STATUS, 'A link went to your address less than a minute ago: use that one.');
    Mail::assertQueued(ProofLink::class, 1);

    // The account got all its links of a proof of the day
    $this->travel(61)->seconds();
    for ($i = 1; $i < Constants::ACCOUNT_MAILS_PER_ADDRESS_PER_DAY; $i++) {
        AccountMailCaps::takeProofLink($member);
    }
    $this->post('/user/confirm-with-link', ['return' => 'profile'])
        ->assertSessionHas(ActionProof::FLASH_ERROR, 'Your account got all the confirmation links that we send in a day. Please try again in a few hours.')
        ->assertSessionMissing(ActionProof::FLASH_STATUS);
    Mail::assertQueued(ProofLink::class, 1);
});

test('the link of a proof has its own minute and its own cap of the day: the public form of the sign-in link spends neither', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $links = app(SendsMagicLinks::class);

    // The public form sent a link a moment ago: the proof goes at once
    $links->send(['email' => $member->email]);
    Mail::assertQueued(MagicLink::class, 1);
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_SENT);

    // The address got all the sign-in links of the day: the proof still goes
    for ($i = 1; $i < Constants::ACCOUNT_MAILS_PER_ADDRESS_PER_DAY; $i++) {
        AccountMailCaps::take(AccountMailCaps::SIGN_IN_LINK, $member->email);
    }
    $this->travel(61)->seconds();
    $links->send(['email' => $member->email]);
    Mail::assertQueued(MagicLink::class, 1);
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_SENT);
    Mail::assertQueued(ProofLink::class, 2);
});

test('the links of a proof spend neither the minute nor the cap of the day of the public form of the sign-in link', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $links = app(SendsMagicLinks::class);

    for ($i = 1; $i < Constants::ACCOUNT_MAILS_PER_ADDRESS_PER_DAY; $i++) {
        expect(AccountMailCaps::takeProofLink($member))->toBeTrue();
    }
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_SENT);

    $links->send(['email' => $member->email]);
    Mail::assertQueued(MagicLink::class, 1);
});

test('the cap of the links of a proof counts per account, also after a change of its address; after the 10th of a day one more goes every 3 hours', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $other = proofMember(ActionProof::SIGN_IN_LINK, 'other@example.com');
    $links = app(SendsMagicLinks::class);

    for ($i = 1; $i <= Constants::ACCOUNT_MAILS_PER_ADDRESS_PER_DAY; $i++) {
        expect($links->sendProof($member))->toBe(MagicLinks::PROOF_SENT);
        $this->travel(61)->seconds();
    }
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_DAILY_CAP);
    $member->forceFill(['email' => 'new-address@example.com'])->save();
    $this->travel(61)->seconds();
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_DAILY_CAP)
        ->and($links->sendProof($other))->toBe(MagicLinks::PROOF_SENT);

    $this->travel(Constants::ACCOUNT_MAILS_OVER_THE_CAP_GAP_HOURS)->hours();
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_SENT);
    $this->travel(61)->seconds();
    expect($links->sendProof($member))->toBe(MagicLinks::PROOF_DAILY_CAP);
});

test('the 3 hours after the cap of the day count apart for each kind of link and for each account', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $other = proofMember(ActionProof::SIGN_IN_LINK, 'other@example.com');
    // Three lists of 10 places in one day, each with its own 3 hours
    $places = [
        fn (): bool => AccountMailCaps::take(AccountMailCaps::SIGN_IN_LINK, $member->email),
        fn (): bool => AccountMailCaps::takeProofLink($member),
        fn (): bool => AccountMailCaps::takeProofLink($other),
    ];
    foreach ($places as $take) {
        foreach (range(1, Constants::ACCOUNT_MAILS_PER_ADDRESS_PER_DAY) as $i) {
            expect($take())->toBeTrue();
        }
    }
    $this->travel(Constants::ACCOUNT_MAILS_OVER_THE_CAP_GAP_HOURS * 3600 + 1)->seconds();
    foreach ($places as $take) {
        expect($take())->toBeTrue()->and($take())->toBeFalse();
    }
});

test('the request of a link has its own limit per account: other accounts and the public form do not spend it', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $other = proofMember(ActionProof::SIGN_IN_LINK, 'other@example.com');

    // The public form of the sign-in link, from the same IP address, spends nothing of it
    for ($i = 0; $i < 5; $i++) {
        $this->post('/login/link', ['email' => 'nobody'.$i.'@example.com']);
    }
    for ($i = 0; $i < Constants::PROOF_LINKS_PER_MINUTE; $i++) {
        $this->actingAs($member)->post('/user/confirm-with-link')->assertRedirect();
    }
    $this->actingAs($member)->post('/user/confirm-with-link')->assertTooManyRequests();

    newBrowser();
    $this->actingAs($other)->post('/user/confirm-with-link')->assertRedirect();
});

test('the mail and the page of a link of a proof say what it is for, and it never signs a person in', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $this->actingAs($member)->post('/user/confirm-with-link', ['return' => 'api-tokens']);
    $token = proofLastLinkToken();
    expect($token)->toBeString();

    $this->get('/login/link/'.$token)->assertOk()
        ->assertInertia(fn ($page) => $page->component('Auth/MagicLink')->where('purpose', 'proof')->where('valid', true)->where('signedIn', true));

    // Another browser without a session: no sign-in, and the link is not used up
    newBrowser();
    $this->get('/login/link/'.$token)->assertInertia(fn ($page) => $page->where('purpose', 'proof')->where('signedIn', false));
    $this->post('/login/link/'.$token)->assertRedirect(route('login'))->assertSessionHas('status');
    $this->assertGuest();

    // The session of the member uses it
    newBrowser();
    $this->actingAs($member->fresh() ?? $member)->post('/login/link/'.$token)->assertRedirect(route('profile.show'));
    expect(session(ActionProof::SESSION_KEY))->toMatchArray(['by' => ActionProof::SIGN_IN_LINK, 'user' => $member->cuid]);
});

test('a link that does not work leads a signed-in person back to the page of the action', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $this->actingAs($member)->post('/user/confirm-with-link', ['return' => 'api-tokens']);

    $this->get('/login/link/'.str_repeat('x', 64))
        ->assertRedirect(route('api-tokens.index'))
        ->assertSessionHas(ActionProof::FLASH_ERROR, 'This link expired or was already used. Ask for a new one.');
});

test('the proof of a session counts only for the account that made it', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $other = proofMember(ActionProof::SIGN_IN_LINK, 'other@example.com');

    $this->actingAs($member)
        ->withSession([ActionProof::SESSION_KEY => ['at' => now()->getTimestamp(), 'by' => ActionProof::SIGN_IN_LINK, 'user' => $other->cuid]])
        ->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);
    $this->withSession([ActionProof::SESSION_KEY => ['at' => now()->getTimestamp(), 'by' => ActionProof::SIGN_IN_LINK]])
        ->postJson('/user/api-tokens', ['name' => 'Script'])->assertStatus(423);
    expect($member->tokens()->count())->toBe(0);
});

test('the pages read the state of the proof of the session from the server', function () {
    $member = proofMember(ActionProof::SIGN_IN_LINK);
    $this->actingAs($member);

    $this->getJson('/user/action-proof')->assertOk()->assertExactJson(['kind' => ActionProof::SIGN_IN_LINK, 'proved_until' => null]);
    proofWithLink()->assertRedirect(route('api-tokens.index'));
    $this->getJson('/user/action-proof')->assertOk()->assertJsonPath('proved_until', fn (?string $until): bool => is_string($until));
});

test('a provider that does not confirm a new sign-in gets the words of the way out: a password', function () {
    $this->actingAs(proofMember(ActionProof::SIGN_IN));

    proofWithProvider(['auth_time' => null])
        ->assertSessionHas(ActionProof::FLASH_ERROR, fn (string $words): bool => str_ends_with($words, ActionProof::NO_NEW_SIGN_IN_WAY_OUT));
});
