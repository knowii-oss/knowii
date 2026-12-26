<?php

namespace App\Support;

use App\ApiRoutes;
use App\Enums\KnowiiNoAccessKind;
use App\Exceptions\LockedSpaceException;
use App\Exceptions\NoAccessException;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Policies\PagePolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;

/**
 * The one place that decides what a reader learns of a space that they cannot read (`SpacePolicy::view`), for every route
 * under a space: the API (the binding of `{space}`) and the pages (`forPage()`). It runs before any item of the space is
 * read, so no answer tells anything of what is in the space.
 *
 * 1. A visitor and a signed-in person who is not a member get the answer of a space that does not exist: 404 on the API and
 *    for a request that expects JSON. On a page, a visitor goes to the sign-in page (ADR 0044 point 4) and a person who is
 *    not a member gets the page without access (#1561), for a space that does not exist too.
 * 2. A member of the community who cannot read the space (outside its access groups) gets the refusal (403): they may know
 *    that the space exists, never what is in it. When the managers show the space locked (`SpacePolicy::viewLocked`,
 *    #1421, ADR 0082), the refusal of a page is the lock page (`LockedSpaceException`), and `{lockedSpace}` lets the member
 *    read the lock screen. The API under `{space}` and a request that expects JSON keep the refusal.
 * 3. One thing of a closed space can be open: a free preview, at the address of its page (`forPageOfSpace`, #1881, ADR 0086)
 *    and under `/free-previews` in the API (PreviewAccess). The space stays closed.
 */
final class SpaceAccess
{
    /**
     * The binding of `{space}` on the API: the space of the community of the route, when this reader may read it. The
     * explicit bindings run before the implicit ones, so no item of the space is read before this check
     *
     * @throws AuthorizationException
     */
    public static function bindRoute(string $cuid, Route $route): Space
    {
        $community = self::communityOf($route);

        return self::readable(request(), $community, $community->spaces()->where('cuid', $cuid)->first(), $cuid);
    }

    /**
     * The binding of `{lockedSpace}`, the space of the lock screen routes only (#1421, ADR 0082): the space when the reader
     * reads it or sees it locked (`SpacePolicy::viewLocked`), else exactly the answer of bindRoute()
     *
     * @throws AuthorizationException
     */
    public static function bindLocked(string $cuid, Route $route): Space
    {
        $community = self::communityOf($route);
        $space = $community->spaces()->where('cuid', $cuid)->first();
        $reader = request()->user();

        if ($space !== null && $reader !== null) {
            $space->setRelation('community', $community);
            if (Gate::forUser($reader)->allows('viewLocked', $space)) {
                return $space;
            }
        }

        return self::readable(request(), $community, $space, $cuid);
    }

    /**
     * The community of the route. The community is then known: the implicit binding does not read it again
     */
    private static function communityOf(Route $route): Community
    {
        $parameter = $route->parameter(ApiRoutes::PARAM_COMMUNITY);
        $community = $parameter instanceof Community ? $parameter : (is_string($parameter) ? Community::query()->where('cuid', $parameter)->first() : null);
        if ($community === null) {
            throw (new ModelNotFoundException)->setModel(Community::class, [is_string($parameter) ? $parameter : '']);
        }
        $route->setParameter(ApiRoutes::PARAM_COMMUNITY, $community);

        return $community;
    }

    /**
     * The community and the space of a page, when this reader may read the space. A community that does not exist answers
     * 404 (the sign-in page for a visitor)
     *
     * @return array{0: Community, 1: Space}
     *
     * @throws AuthorizationException
     */
    public static function forPage(Request $request, string $communitySlug, string $spaceSlug): array
    {
        $community = Community::query()->where('slug', $communitySlug)->firstOrFail();

        return [$community, self::readable($request, $community, $community->spaces()->where('slug', $spaceSlug)->first(), $spaceSlug, page: true)];
    }

    /**
     * As forPage(), for the page of a lesson or of a page (#1881, ADR 0086, design 5.2): the third value is the page itself
     * when a member who does not read the space reads this one as a free preview, else null. A page that is not free and one
     * that does not exist go on to the answer of forPage(), with the same queries
     *
     * @return array{0: Community, 1: Space, 2: Page|null}
     *
     * @throws AuthorizationException
     */
    public static function forPageOfSpace(Request $request, string $communitySlug, string $spaceSlug, string $pageSlug): array
    {
        $community = Community::query()->where('slug', $communitySlug)->firstOrFail();
        $space = $community->spaces()->where('slug', $spaceSlug)->first();
        $reader = $request->user();

        if ($space !== null && $reader !== null) {
            $space->setRelation('community', $community);
            if (PagePolicy::canHoldPreviews($space)) {
                // Who reads the space gets the page of the space, also for a free one
                $free = Gate::forUser($reader)->allows('view', $space) ? null : PreviewAccess::bySlug($reader, $space, $pageSlug);
                if ($free !== null) {
                    return [$community, $space, $free];
                }
            }
        }

        return [$community, self::readable($request, $community, $space, $spaceSlug, page: true), null];
    }

    /**
     * @throws AuthorizationException
     */
    private static function readable(Request $request, Community $community, ?Space $space, string $identifier, bool $page = false): Space
    {
        $reader = $request->user();

        if ($space !== null) {
            // The policies of the space and of its items read the community: it is known
            $space->setRelation('community', $community);
            $response = Gate::forUser($reader)->inspect('view', $space);
            if ($response->allowed()) {
                return $space;
            }
            // A member may learn that the space exists, and nothing of what is in it
            if (PublicCommunity::isMember($reader, $community)) {
                // A page of a space that its managers show locked: the lock page, the same for every address under the space
                if ($page && $reader !== null && ! $request->expectsJson() && ! $request->is('api/*') && Gate::forUser($reader)->allows('viewLocked', $space)) {
                    throw new LockedSpaceException($community, $space);
                }
                $response->authorize();
            }
        }

        // A visitor and a person who is not a member: the answer of a space that does not exist
        if (NoAccess::appliesTo($request, $community)) {
            throw new NoAccessException($community, KnowiiNoAccessKind::Space);
        }

        throw (new ModelNotFoundException)->setModel(Space::class, [$identifier]);
    }
}
