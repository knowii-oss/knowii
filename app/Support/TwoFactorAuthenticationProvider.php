<?php

namespace App\Support;

use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTwoFactorAuthenticationProvider;
use RuntimeException;

/**
 * The check of a code of the authenticator app, for every place that checks one (the challenge of the web sign-in, the API
 * sign-in, the deletion of the account, the transfer of a community, the confirmation of the second factor). Bound in the
 * place of the provider of Fortify (App\Providers\FortifyServiceProvider).
 *
 * A code passes once: the cache keeps, for each secret, the time step of the last code that passed, and a code of that
 * step or of an earlier one is refused. A failure of the cache is not caught: the request ends with an error, and the code
 * is not accepted.
 *
 * verify() follows the one of Fortify step by step. tests/Unit/TwoFactorAuthenticationProviderTest.php fails when an update
 * of Fortify changes its verify().
 */
class TwoFactorAuthenticationProvider extends FortifyTwoFactorAuthenticationProvider
{
    /**
     * Verify the given code: true when it is right and newer than the last code that passed for this secret
     *
     * @param  string  $secret
     * @param  string  $code
     * @return bool
     *
     * @throws RuntimeException When the provider has no cache
     */
    public function verify(#[\SensitiveParameter] $secret, #[\SensitiveParameter] $code)
    {
        $cache = $this->cache ?? throw new RuntimeException('The check of a two-factor code needs the cache.');

        if (is_int($customWindow = config('fortify-options.two-factor-authentication.window'))) {
            $this->engine->setWindow($customWindow);
        }

        $appKey = config('app.key');
        $key = 'fortify.2fa_timestep.'.hash_hmac('sha256', $secret, is_string($appKey) ? $appKey : '');

        // A failure of the cache is not caught: the request ends with an error, and the code is not accepted
        $lastTimestep = $cache->get($key);
        $timestamp = $this->engine->verifyKeyNewer($secret, $code, is_numeric($lastTimestep) ? (int) $lastTimestep : 0);

        if ($timestamp === false) {
            return false;
        }

        $cache->put($key, $timestamp, ($this->engine->getWindow() * 2 + 1) * $this->engine->getKeyRegeneration());

        return true;
    }
}
