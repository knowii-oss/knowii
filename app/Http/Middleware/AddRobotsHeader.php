<?php

namespace App\Http\Middleware;

use App\Support\Robots;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * X-Robots-Tag on every response (#104): noindex on the API, on the pages of a signed-in member, on the whole
 * instance when it does not allow indexing, and on the pages of a community unless a visitor reads them in a public
 * space of a community that allows indexing (#1487). Never on a page whose address holds a token, nor on an error page.
 * Search engines read it even when they ignore robots.txt.
 */
class AddRobotsHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (! $response->headers->has('X-Robots-Tag')) {
            // One place decides (Robots::forRequest), the meta tag of the page asks it too. An answer that is not a success (an
            // error page, a redirect) is never indexed
            $directive = $response->isSuccessful() ? Robots::forRequest($request) : Robots::forFailure();
            $response->headers->set('X-Robots-Tag', $directive);
        }

        return $response;
    }
}
