<?php

namespace App\Http\Controllers\Inertia;

use App\Constants;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\ModerationCases;
use App\Support\Pagination;
use App\Support\SpaceTree;
use App\Support\UnseenOnPage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The pages of the queue of the team (#1394, slice R4 of the reports design, 6.4): the queue of a community and the page
 * of one case, for the people who may decide (ModerationCasePolicy). The pages only read: the decision goes through the
 * API (`ModerationCaseApiController::decide`).
 */
class ModerationCasePageController extends Controller
{
    /**
     * The query parameter that chooses "Open" or "Closed". WARNING: aligned with MODERATION_CASES_STATUS_QUERY_PARAM
     * (constants.ts)
     */
    public const string STATUS_QUERY_PARAM = 'status';

    /**
     * The queue: the open cases, oldest first, or the closed ones (`?status=closed`), the latest close first; the first
     * page of each. 403 for a person without the right "delete content" in the community, as the API answers.
     */
    public function index(Request $request, string $communitySlug): Response
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        /** @var User $user */
        $user = $request->user();
        Gate::authorize('viewAny', [ModerationCase::class, $community]);

        $status = $request->query(self::STATUS_QUERY_PARAM) === 'closed' ? 'closed' : 'open';
        // Read once, by the props that ask for it: a partial reload of another prop does not read the queue
        $page = null;
        $firstPage = static function () use (&$page, $user, $community, $status): array {
            return $page ??= (new Pagination(Constants::MODERATION_CASES_PAGE_SIZE, 0))->apply(ModerationCases::queue($user, $community, $status));
        };

        JsonResource::withoutWrapping();

        // WARNING: aligned with the props of Pages/Moderation/Index.tsx
        return Jetstream::inertia()->render($request, 'Moderation/Index', [
            'community' => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $user, $request),
            'status' => $status,
            'cases' => static fn () => $firstPage()['items']->toResourceCollection(),
            // The offset of "Load more", null at the end of the list
            'nextOffset' => static fn () => $firstPage()['metadata']['pagination']['nextOffset'],
        ]);
    }

    /**
     * One case, with the form of the decision. A case that the person may not read, of another community or that does not
     * exist answers 404: the same answer for each.
     */
    public function show(Request $request, string $communitySlug, string $moderationCase): Response
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        /** @var User $user */
        $user = $request->user();
        $case = $community->moderationCases()->where('cuid', $moderationCase)->first();
        if ($case === null || ! Gate::forUser($user)->allows('view', $case)) {
            throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$moderationCase]);
        }

        JsonResource::withoutWrapping();

        // WARNING: aligned with the props of Pages/Moderation/Show.tsx
        return Jetstream::inertia()->render($request, 'Moderation/Show', [
            'community' => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $user, $request),
            // With `can_remove_member` and `next_case_cuid` for the reader, as the API gives them
            'moderationCase' => static fn () => $case->load(['author', 'space', 'decider', 'reports.reporter'])->loadCount('reports')->toResource()->withLargeFields(),
            // The line about this report that the person did not see yet (#1480)
            'unseenNotifications' => static fn (): array => UnseenOnPage::ofCase($user, $case),
        ]);
    }
}
