<?php

namespace App\Http\Middleware;

use App\Support\SecretAddresses;
use App\Support\Sessions\SharedSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session middleware of the application, which keeps no address that holds a link token or a signature as the
 * previous address of the session (`_previous.url`): the rule is App\Support\SecretAddresses (ADR 0064). So the address
 * of an invite link (#1391, ADR 0062), a sign-in link, a password reset, a signed link of a mail, the callback of the
 * OpenID Connect provider and an address near one of them never stay in the session. AppServiceProvider binds it in place
 * of the middleware of the framework, with the same arguments, so that the web group and the first-party requests of the
 * API (Sanctum) use it.
 *
 * An answer also never takes the place of a session that the browser got meanwhile (ADR 0102): a request whose session was replaced sends
 * no session cookie, no `XSRF-TOKEN`, and leaves the cookie of "Remember me" alone. Everything else is the middleware of the framework.
 */
class StartSessionWithoutTokenAddresses extends StartSession
{
    protected function storeCurrentUrl(Request $request, $session): void
    {
        if (SecretAddresses::holdsASecret($request)) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }

    protected function handleStatefulRequest(Request $request, $session, Closure $next): Response
    {
        /** @var Response $response */
        $response = parent::handleStatefulRequest($request, $session, $next);

        if ($session instanceof SharedSession && $session->wasReplaced()) {
            foreach ($response->headers->getCookies() as $cookie) {
                if (in_array($cookie->getName(), [$session->getName(), 'XSRF-TOKEN'], true)) {
                    $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
                }
            }
            // The "Remember me" of the new session stays too
            Cookie::unqueue(Auth::guard('web')->getRecallerName());
        }

        return $response;
    }
}
