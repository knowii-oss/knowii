<?php

namespace App\Support;

use Illuminate\Http\Request;
use Inertia\Support\Header;

/**
 * Whether a person opened a page with this request: only then does a page write what they did (#1864, #1866).
 */
final class Visit
{
    /**
     * A browser or a client that reads the page in advance, and a `HEAD`, write nothing
     */
    public static function isMade(Request $request): bool
    {
        return $request->isMethod('GET') && ! $request->prefetch();
    }

    /**
     * The whole page. A page that is open asks for some of its props again after a live event or a mark: an old tab does not
     * move the person
     */
    public static function isFull(Request $request): bool
    {
        return self::isMade($request) && ! $request->hasHeader(Header::PARTIAL_COMPONENT);
    }
}
