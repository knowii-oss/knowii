<?php

namespace App\Http\Middleware;

use App\Support\InstanceValues;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * In production, an instance without an operator or a contact address answers nothing but a 503 that names the values
 * to set (#1653, ADR 0055). It runs before every middleware of the application: every address answers so, the health
 * address too, so that a deployment that waits for a healthy application fails instead of serving pages that name nobody.
 * The log gets the message once a minute, not once for each refused request.
 *
 * The same answer, in every environment except the local one, for an instance whose APP_URL is not a full address: the
 * application takes its own host name from it (AnswerOnlyForOwnHostNames).
 *
 * The same answer in production for an instance whose session cookie does not belong to its one host (ADR 0068): the name
 * of the cookie starts with "__Host-" and the session domain is empty. SESSION_ALLOW_DOMAIN_COOKIE=true turns this check
 * off, for an instance that must share its session with the other hosts of its domain.
 *
 * The same answer, in every environment, for an instance whose session cookie breaks the rules of its prefix: Symfony
 * refuses to build such a cookie, and every request would answer 500. A name with the prefix "__Host-" or "__Secure-"
 * needs SESSION_SECURE_COOKIE=true, and a name with the prefix "__Host-" also needs an empty SESSION_DOMAIN and the
 * SESSION_PATH "/". The switch of the domain does not turn these checks off.
 */
class RefuseUnconfiguredInstance
{
    /**
     * The answer for an instance whose APP_URL is empty or has no scheme
     */
    public const string NO_ADDRESS_MESSAGE = 'This instance is not configured. Set APP_URL to the full public address, for example https://app.example.com. See SELF_HOSTING.md.';

    /**
     * The answer for a production instance whose session cookie does not belong to its one host
     */
    public const string NO_ONE_HOST_COOKIE_MESSAGE = 'This instance is not configured. Set SESSION_COOKIE to a name that starts with __Host-, for example __Host-knowii_session, and leave SESSION_DOMAIN empty. See SELF_HOSTING.md, section "The cookies belong to one host".';

    /**
     * The answer for an instance whose session cookie has a name with a prefix that needs the flag "secure", without it
     */
    public const string NO_SECURE_COOKIE_MESSAGE = 'This instance is not configured. The name of SESSION_COOKIE starts with __Host- or __Secure-: set SESSION_SECURE_COOKIE=true, and serve the instance over https. See SELF_HOSTING.md, section "The cookies belong to one host".';

    /**
     * The answer for an instance whose session cookie has a name with the prefix "__Host-" and a domain
     */
    public const string HOST_COOKIE_DOMAIN_MESSAGE = 'This instance is not configured. The name of SESSION_COOKIE starts with __Host-: leave SESSION_DOMAIN empty, or use a name without the prefix. See SELF_HOSTING.md, section "The cookies belong to one host".';

    /**
     * The answer for an instance whose session cookie has a name with the prefix "__Host-" and a path other than "/"
     */
    public const string HOST_COOKIE_PATH_MESSAGE = 'This instance is not configured. The name of SESSION_COOKIE starts with __Host-: set SESSION_PATH=/, or use a name without the prefix. See SELF_HOSTING.md, section "The cookies belong to one host".';

    /**
     * The prefix of a cookie that a browser accepts only from the one host of the page, over https, without a domain
     */
    public const string ONE_HOST_COOKIE_PREFIX = '__Host-';

    /**
     * The prefixes of a cookie name that a browser accepts only with the flag "secure" (Symfony refuses to build such a
     * cookie without it). The letter case counts, as in Symfony
     */
    public const array SECURE_COOKIE_PREFIXES = [self::ONE_HOST_COOKIE_PREFIX, '__Secure-'];

    /**
     * @param  Closure(Request): Response  $next
     */
    final public function handle(Request $request, Closure $next): Response
    {
        $message = self::reason();
        if ($message === null) {
            return $next($request);
        }

        if (self::firstOfTheMinute()) {
            Log::critical($message);
        }

        return response($message, 503, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * The text for the operator when the instance is not configured, or null when it is
     */
    private static function reason(): ?string
    {
        $missing = InstanceValues::missing();
        if ($missing !== []) {
            return InstanceValues::notConfiguredMessage($missing);
        }

        if (! app()->isLocal() && AnswerOnlyForOwnHostNames::ownName() === null) {
            return self::NO_ADDRESS_MESSAGE;
        }

        $name = config('session.cookie');
        $name = is_string($name) ? $name : '';

        if (! self::sessionCookieIsSecureEnough($name)) {
            return self::NO_SECURE_COOKIE_MESSAGE;
        }

        if (app()->isProduction() && ! self::sessionCookieBelongsToOneHost()) {
            return self::NO_ONE_HOST_COOKIE_MESSAGE;
        }

        if (str_starts_with($name, self::ONE_HOST_COOKIE_PREFIX)) {
            $domain = config('session.domain');
            if ($domain !== null && $domain !== '') {
                return self::HOST_COOKIE_DOMAIN_MESSAGE;
            }

            // Symfony reads no path as "/"
            $path = config('session.path');
            if ($path !== null && $path !== '' && $path !== '/') {
                return self::HOST_COOKIE_PATH_MESSAGE;
            }
        }

        return null;
    }

    /**
     * False when the name of the session cookie has a prefix that needs the flag "secure" and the session is not secure.
     * Only the value true is secure: without a value, the flag would follow the scheme of each request, and Symfony refuses
     * the value false
     */
    private static function sessionCookieIsSecureEnough(string $name): bool
    {
        foreach (self::SECURE_COOKIE_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return config('session.secure') === true;
            }
        }

        return true;
    }

    /**
     * True when the session cookie belongs to the one host of the instance: its name has the prefix and the session has
     * no domain. Also true when the operator chose a session cookie for more than one host
     */
    private static function sessionCookieBelongsToOneHost(): bool
    {
        if (config('session.allow_domain_cookie') === true) {
            return true;
        }

        $name = config('session.cookie');
        $domain = config('session.domain');

        return is_string($name) && str_starts_with($name, self::ONE_HOST_COOKIE_PREFIX) && ($domain === null || $domain === '');
    }

    /**
     * True for the first refused request of a minute. Without a cache that answers, every request is the first: the
     * message must reach the log
     */
    private static function firstOfTheMinute(): bool
    {
        try {
            return Cache::add('instance-values:refused', true, 60);
        } catch (Throwable) {
            return true;
        }
    }
}
