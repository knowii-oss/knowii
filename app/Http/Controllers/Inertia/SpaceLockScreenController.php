<?php

namespace App\Http\Controllers\Inertia;

use App\Actions\Spaces\UpdateSpaceLockScreen;
use App\Models\SpaceLockScreen;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The lock screen editor of a space (#1421, ADR 0082, design 6.4): the switch "Show this space to members without access,
 * with a lock" and the lock screen, for the people who write it (`SpacePolicy::manageLockScreen`). The page only reads:
 * the save goes through the API (`SpaceLockScreenApiController`).
 */
class SpaceLockScreenController extends Controller
{
    /**
     * The editor. The access to the space comes first (`SpaceAccess::forPage()`): a member who sees the space locked gets
     * the lock page, a member who cannot read it the refusal, a person who is not a member the answer of a space that
     * does not exist. A reader of the space who does not write its lock screen gets 403. No visit is written: the page is
     * a setting, not the space.
     */
    public function edit(Request $request, string $communitySlug, string $spaceSlug): Response
    {
        [$community, $space] = SpaceAccess::forPage($request, $communitySlug, $spaceSlug);

        Gate::authorize('manageLockScreen', $space);

        JsonResource::withoutWrapping();

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Spaces/LockScreenEditor.tsx)
        return Jetstream::inertia()->render($request, 'Spaces/LockScreenEditor', [
            'community' => $community->toResource()->withLargeFields(),
            // With `show_locked`: the reader manages the spaces
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            // As its writers read it: the Markdown source, the image upload, the switch and the date
            'lockScreen' => SpaceLockScreen::ofSpace($space)->toResource()->withLargeFields(),
            // False for a space that is not for access groups, or of a personal community: the text is then a draft
            'canShowLocked' => UpdateSpaceLockScreen::switchAllowed($space),
        ]);
    }
}
