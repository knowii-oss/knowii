<?php

namespace App\Http\Controllers\API;

use App\Contracts\Pages\SetsFreePreviews;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Traits\ApiResponses;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The mark "Free preview" of a lesson or a page (#1881, ADR 0086). The people who manage the spaces and read this one set it
 * and take it away: it says who reads the page.
 */
class PageFreePreviewApiController extends Controller
{
    use ApiResponses;

    /**
     * Make a lesson or a page a free preview.
     *
     * Every member of the community then reads it with its files, also without access to its space, and learns the name of the
     * space. A repeat changes nothing. 422 for a page of a space that every member reads already, for a section, and when the
     * space has 20 free previews.
     *
     * @throws AuthenticationException
     */
    final public function update(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        return self::set($request, $page, true);
    }

    /**
     * Take the free preview away.
     *
     * The page is closed at the next request of a member without access to its space. What the members marked as done stays. A
     * repeat changes nothing.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        return self::set($request, $page, false);
    }

    /**
     * @throws AuthenticationException
     */
    private static function set(Request $request, Page $page, bool $isFree): JsonResponse
    {
        app(SetsFreePreviews::class)->set($request->user() ?? throw new AuthenticationException, $page, $isFree);

        return self::success($isFree ? 'The page is a free preview' : 'The page is not a free preview', null, $page->refresh()->load('author')->toResource()->withLargeFields());
    }
}
