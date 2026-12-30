<?php

use App\ApiRoutes;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\TwoFactorAuthenticationProvider as AppTwoFactorAuthenticationProvider;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Mail;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

/*
 * The check of a code of the authenticator app: a code passes once, and a code of an earlier time step is refused. When
 * the cache that keeps the time step of the last code fails, the code is refused: the request ends with an error, on every
 * place that checks a code.
 */

/**
 * An account with confirmed two-factor authentication: the account and its secret
 *
 * @return array{0: User, 1: string}
 */
function codeCheckTwoFactor(?User $user = null): array
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $user ??= User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user->fresh(), $secret];
}

/**
 * The code of the authenticator app for a time step: the current one, or one before or after it
 */
function codeCheckCode(string $secret, int $steps = 0): string
{
    $engine = app(Google2FA::class);

    return $engine->oathTotp($secret, $engine->getTimestamp() + $steps);
}

/**
 * From now on, the cache that the check of a code uses fails when it reads ("read") or writes ("write") the time step of
 * the last code of a secret; every other key works
 */
function codeCheckBrokenCache(string $failOn): void
{
    $store = new class($failOn) extends ArrayStore
    {
        public function __construct(private readonly string $failOn)
        {
            parent::__construct();
        }

        public function get($key)
        {
            if ($this->failOn === 'read' && str_starts_with((string) $key, 'fortify.2fa_timestep.')) {
                throw new RuntimeException('The cache is not available.');
            }

            return parent::get($key);
        }

        public function put($key, $value, $seconds)
        {
            if ($this->failOn === 'write' && str_starts_with((string) $key, 'fortify.2fa_timestep.')) {
                throw new RuntimeException('The cache is not available.');
            }

            return parent::put($key, $value, $seconds);
        }
    };

    app()->instance(CacheRepository::class, new Repository($store));
    app()->forgetInstance(TwoFactorAuthenticationProvider::class);
}

beforeEach(function () {
    Mail::fake();
});

test('the application checks the codes of the authenticator app with its own provider', function () {
    expect(app(TwoFactorAuthenticationProvider::class))->toBeInstanceOf(AppTwoFactorAuthenticationProvider::class);
});

test('a code passes once; the same code again and an earlier code are refused; the next code passes', function () {
    [, $secret] = codeCheckTwoFactor();
    $provider = app(TwoFactorAuthenticationProvider::class);

    expect($provider->verify($secret, codeCheckCode($secret)))->toBeTrue()
        ->and($provider->verify($secret, codeCheckCode($secret)))->toBeFalse()
        ->and($provider->verify($secret, codeCheckCode($secret, -1)))->toBeFalse()
        ->and($provider->verify($secret, codeCheckCode($secret, 1)))->toBeTrue()
        ->and($provider->verify($secret, codeCheckCode($secret, 1)))->toBeFalse()
        ->and($provider->verify($secret, '000000'))->toBeFalse();
});

test('a code that passed on the API sign-in is refused on the web challenge', function () {
    [$user, $secret] = codeCheckTwoFactor();
    $code = codeCheckCode($secret);

    $this->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => $user->email, 'password' => 'password', 'code' => $code])->assertOk();

    newBrowser();
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    $this->from('/two-factor-challenge')->post('/two-factor-challenge', ['code' => $code])
        ->assertRedirect('/two-factor-challenge')
        ->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('when the cache of the last code fails, the web challenge refuses a right code', function (string $failOn) {
    [$user, $secret] = codeCheckTwoFactor();
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');

    codeCheckBrokenCache($failOn);
    $this->from('/two-factor-challenge')->post('/two-factor-challenge', ['code' => codeCheckCode($secret)])
        ->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
    $this->assertGuest();
})->with(['read', 'write']);

test('when the cache of the last code fails, the API sign-in refuses a right code', function (string $failOn) {
    [$user, $secret] = codeCheckTwoFactor();

    codeCheckBrokenCache($failOn);
    $this->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => $user->email, 'password' => 'password', 'code' => codeCheckCode($secret), 'includeToken' => true])
        ->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR)
        ->assertJsonMissingPath('data.token');
    $this->assertGuest();
    expect($user->tokens()->count())->toBe(0);
})->with(['read', 'write']);

test('when the cache of the last code fails, the deletion of the account refuses a right code', function (string $failOn) {
    [$user, $secret] = codeCheckTwoFactor();

    codeCheckBrokenCache($failOn);
    expect(fn () => AccountDeletion::checkSecondFactor($user, codeCheckCode($secret)))->toThrow(RuntimeException::class, 'The cache is not available.');
})->with(['read', 'write']);

test('when the cache of the last code fails, the transfer of a community refuses a right code', function (string $failOn) {
    $c = communityWithMembers();
    [$owner, $secret] = codeCheckTwoFactor($c['owner']);

    codeCheckBrokenCache($failOn);
    $this->actingAs($owner)->postJson(
        ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid]),
        ['member' => $c['admin']->cuid, 'password' => 'password', 'code' => codeCheckCode($secret)],
    )->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);

    expect($c['community']->fresh()->owner_id)->toBe($owner->id);
})->with(['read', 'write']);
