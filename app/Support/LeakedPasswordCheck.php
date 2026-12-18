<?php

namespace App\Support;

use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Stringable;
use Illuminate\Validation\NotPwnedVerifier;

/**
 * The check of a new password against the public list of leaked passwords (ADR 0078, `Password::uncompromised()`): the
 * verifier of the framework, with a short wait (`auth.password_leaked_timeout`, 3 seconds). The service gets the first 5
 * characters of the SHA-1 hash of the password. When it does not answer, or answers with an error, the password is accepted
 * and the log gets one warning line, without the password or its hash.
 */
class LeakedPasswordCheck extends NotPwnedVerifier
{
    /**
     * @param  string  $hashPrefix
     * @return Collection<int, non-falsy-string>
     */
    protected function search($hashPrefix)
    {
        $body = '';
        try {
            $response = $this->factory->withHeaders(['Add-Padding' => 'true'])
                ->timeout($this->timeout)
                ->get('https://api.pwnedpasswords.com/range/'.$hashPrefix);
            if ($response->successful()) {
                $body = $response->body();
            } else {
                Log::warning('The check of leaked passwords got an error: the new password was accepted', ['status' => $response->status()]);
            }
        } catch (Exception) {
            Log::warning('The check of leaked passwords got no answer: the new password was accepted');
        }

        return (new Stringable($body))->trim()->explode("\n")->filter(static fn (string $line): bool => str_contains($line, ':'))->values();
    }
}
