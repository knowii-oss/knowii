<?php

namespace App\Exceptions;

use App\Http\Resources\LockedSpaceResource;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceLockScreen;
use App\Models\User;
use App\Support\AccessReasonFor;
use App\Support\PreviewAccess;
use App\Support\SpaceTree;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Jetstream\Jetstream;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The lock page (#1421, ADR 0082): a member of the community who sees a space locked (`SpacePolicy::viewLocked`) opens a page
 * under that space. The answer stays a 403, with the page `Spaces/Locked`, in every environment. Thrown by
 * `SpaceAccess::forPage()` only, before any item of the space is read, so the page is the same for every address under the
 * space. Never for a request that expects JSON: it keeps the answer of before.
 *
 * The props hold the community, the navigation, the locked shape of the space and its lock screen as a member without
 * access reads it (the answer of `GET .../lock-screen`), its free previews (#1881), the own access of the reader to it (#1452),
 * and nothing else of the space.
 */
final class LockedSpaceException extends AccessDeniedHttpException
{
    public function __construct(private readonly Community $community, private readonly Space $space)
    {
        parent::__construct('This space is open to some members only');
    }

    public function render(Request $request): Response
    {
        JsonResource::withoutWrapping();

        $space = $this->space;
        $reader = $request->user();

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Spaces/Locked.tsx)
        return Jetstream::inertia()->render($request, 'Spaces/Locked', [
            'community' => $this->community->toResource()->withLargeFields(),
            // The navigation holds this space too, locked: its entry is the current one (design 6.1)
            'spaceGroups' => SpaceTree::forNavigation($this->community, $request->user(), $request),
            'space' => $space->toResource(LockedSpaceResource::class),
            // Without the large fields: never the source, the switch or a date, also for a reader who writes it elsewhere
            'lockScreen' => SpaceLockScreen::ofSpace($space)->toResource(),
            // The free lessons of the space (#1881, ADR 0086): their titles and their addresses, and no word of another one
            'freePreviews' => $reader instanceof User ? PreviewAccess::ofSpace($reader, $space) : [],
            // The groups that open the space and that the reader had, or that open for them later (#1452)
            'access' => $reader instanceof User ? AccessReasonFor::ofLockedSpace($reader, $space) : [],
        ])->toResponse($request)->setStatusCode(Response::HTTP_FORBIDDEN);
    }
}
