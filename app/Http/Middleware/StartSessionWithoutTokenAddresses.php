<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Inertia\InviteLinkController;
use App\Support\SecretAddresses;
use App\Support\Sessions\SharedSession;
use App\Support\Sessions\SharedSessions;
use Closure;
use Illuminate\Contracts\Session\Session;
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
 * no session cookie, no `XSRF-TOKEN`, and leaves the cookie of "Remember me" alone. An answer can also be written before a sign-in and arrive
 * after it. So a browser that has the two cookies of its session gets them again only when a twelfth of their time is over.
 *
 * A session with a sign-in has a cookie with a name of its own (SharedSessions::accountCookie()), which is read first. So the answer to a
 * visitor, for example a first visit in another tab, ends no sign-in. A browser that has both gets rid of the other one with its next answer.
 * Everything else is the middleware of the framework.
 */
class StartSessionWithoutTokenAddresses extends StartSession
{
    /**
     * When the browser got the cookies of this session the last time
     */
    private const string COOKIES_SENT_AT = 'knowii.cookies_sent_at';

    public function getSession(Request $request): Session
    {
        $session = $this->manager->driver();
        if ($session instanceof Session && $session instanceof SharedSession) {
            $isAccount = is_string($request->cookies->get(SharedSessions::accountCookie()));
            $session->setName($isAccount ? SharedSessions::accountCookie() : config()->string('session.cookie'));
        }

        return parent::getSession($request);
    }

    protected function startSession(Request $request, $session): Session
    {
        $session = parent::startSession($request, $session);
        $other = $session instanceof SharedSession ? $request->cookies->get(self::otherCookie($session)) : null;
        if (is_string($other) && $session->getName() === SharedSessions::accountCookie()) {
            // The link that this browser opened as a visitor, while the person signed in with another tab
            /** @var Session $visitor */
            $visitor = (new SharedSessions(app()))->driver();
            $visitor->setId($other);
            $visitor->start();
            $link = $visitor->get(InviteLinkController::SESSION_KEY);
            if ($link !== null) {
                $session->put(InviteLinkController::SESSION_KEY, $link);
            }
        }

        return $session;
    }

    protected function storeCurrentUrl(Request $request, $session): void
    {
        if (SecretAddresses::holdsASecret($request)) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }

    protected function handleStatefulRequest(Request $request, $session, Closure $next): Response
    {
        $hasCookies = false;
        /** @var Response $response */
        $response = parent::handleStatefulRequest($request, $session, function (Request $request) use ($next, $session, &$hasCookies): Response {
            /** @var Response $response */
            $response = $next($request);
            if ($session instanceof SharedSession) {
                $session->setName($session->signsIn() ? SharedSessions::accountCookie() : config()->string('session.cookie'));
                $hasCookies = $this->hasCookiesOf($session, $request);
            }
            if (! $hasCookies) {
                $session->put(self::COOKIES_SENT_AT, now()->getTimestamp());
            }

            return $response;
        });
        $wasReplaced = $session instanceof SharedSession && $session->wasReplaced();

        if ($hasCookies || $wasReplaced) {
            foreach ($response->headers->getCookies() as $cookie) {
                if (in_array($cookie->getName(), [$session->getName(), 'XSRF-TOKEN'], true)) {
                    $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
                }
            }
        } elseif ($session instanceof SharedSession && $request->cookies->has(self::otherCookie($session))) {
            $response->headers->setCookie(Cookie::forget(self::otherCookie($session)));
        }
        if ($wasReplaced) {
            // The "Remember me" of the new session stays too
            Cookie::unqueue(Auth::guard('web')->getRecallerName());
        }

        return $response;
    }

    /**
     * Whether the browser sent both cookies of this session and no other one, and has them for most of their time still
     */
    private function hasCookiesOf(Session&SharedSession $session, Request $request): bool
    {
        $sentAt = $session->get(self::COOKIES_SENT_AT);

        return $request->cookies->get($session->getName()) === $session->getId() && $request->cookies->get('XSRF-TOKEN') === $session->token()
            && ! $request->cookies->has(self::otherCookie($session))
            && is_int($sentAt) && now()->getTimestamp() - $sentAt < $this->getSessionLifetimeInSeconds() / 12;
    }

    /**
     * The name that the cookie of this session does not have
     */
    private static function otherCookie(Session&SharedSession $session): string
    {
        $visitor = config()->string('session.cookie');

        return $session->getName() === $visitor ? SharedSessions::accountCookie() : $visitor;
    }
}
