<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the browser and the caches between keep of a page. Two rules, for each full page and each Inertia answer:
 *
 * 1. A page for a person who is signed in is never stored (`no-store`): "Back" to a page that loaded in full asks the server
 *    again, and the server decides who reads it. The pages that the application changes by itself are in the history of the
 *    tab, encrypted (App\Support\BrowserHistory).
 * 2. An answer with a part of a page is another answer than the full page (`Vary`), also for a visitor.
 *
 * A file, an image, the JSON of the API and the page of a visitor keep the rules of their own answer. First in the web group:
 * the page of an error that another middleware gives comes back through it too.
 */
class KeepPagesOutOfTheBrowserCache
{
    /**
     * What a request asks of a page, in a visit of the application
     */
    private const array PARTS_OF_A_PAGE = [Header::INERTIA, Header::PARTIAL_COMPONENT, Header::PARTIAL_ONLY, Header::PARTIAL_EXCEPT];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // An answer that names no type is a page: it gets `text/html` when it is sent (the page of an error comes so)
        $isPage = str_starts_with($response->headers->get('Content-Type') ?? 'text/html', 'text/html');
        if (! $isPage && ! $response->headers->has(Header::INERTIA)) {
            return $response;
        }

        $named = $response->getVary();
        $response->setVary(array_values(array_filter(self::PARTS_OF_A_PAGE, static fn (string $header): bool => ! in_array($header, $named, true))), false);
        if (self::isSignedIn($request)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Without a question to the database: the page of its failure comes here too
     */
    private static function isSignedIn(Request $request): bool
    {
        $guard = Auth::guard('web');

        return $guard->hasUser() || ($request->hasSession() && $request->session()->has($guard->getName()));
    }
}
