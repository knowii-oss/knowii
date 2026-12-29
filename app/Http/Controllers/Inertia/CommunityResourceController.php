<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Notifications\TracksSpaceVisits;
use App\Enums\KnowiiResourceType;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Support\AuthorLinks;
use App\Support\CommentThread;
use App\Support\Markdown;
use App\Support\ProgramContext;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use App\Support\UnseenOnPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

class CommunityResourceController extends Controller
{
    /**
     * Show a resource of a resources space (ADR 0015).
     */
    public function show(Request $request, string $communitySlug, string $spaceSlug, string $resourceSlug): Response
    {
        // The access to the space comes first: the type of a space that the reader cannot read never leaves
        [$community, $space] = SpaceAccess::forPage($request, $communitySlug, $spaceSlug);
        abort_unless($space->type === KnowiiSpaceType::Resources, 404);

        // A member who opens the space has visited it: the dot of the navigation goes (#1476). Before the navigation is built
        if ($request->user() !== null) {
            app(TracksSpaceVisits::class)->visit($request->user(), $space);
        }

        // The data of the capture is for the members of the community only (ADR 0018), also in a public space: the same
        // cut as the API read (CommunityResourceApiController::show)
        $isMember = $request->user()?->belongsToCommunity($community) ?? false;
        $resource = $space->resources()->where('slug', $resourceSlug)->with($isMember ? ['curator', 'resource', 'capture', 'space'] : ['curator', 'resource', 'space'])->firstOrFail();

        $beside = ProgramContext::of($request->user(), $community, $resource, $request->query('program'));
        $beside->followVisit($request);

        JsonResource::withoutWrapping();
        $comments = CommentThread::page($resource, CommentThread::firstPage(), $request->user());
        // The authors of the page, with one query (#1586)
        AuthorLinks::preload($request, [$resource, ...$comments['items']]);

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Resources/Show.tsx)
        return Jetstream::inertia()->render($request, 'Resources/Show', [
            'community' => $community->toResource()->withLargeFields(),
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            // Not the large fields: the captured Markdown comes rendered, in 'article'
            'resource' => $resource->toResource(),
            // The captured article (#1247): members of the community only, never visitors (ADR 0018)
            'article' => $isMember ? $this->article($resource) : null,
            ...$beside->toProps(),
            // Comments on the resource (#1034)
            'comments' => $comments['items']->toResourceCollection(),
            // The pagination of the comments (ADR 0073): the page loads the next ones
            'commentsPagination' => $comments['metadata']['pagination'],
            // The lines about this page: the client marks them as seen when the tab is visible (#1393). A partial reload has none
            'unseenNotifications' => static fn (): array => UnseenOnPage::of($request->user(), $resource, $comments['shown']),
            'permissions' => [
                'canComment' => Gate::check('comment', $resource),
                'canModerate' => Gate::check('moderate', $space),
                // "Save a copy of the page" (ADR 0018)
                'canCapture' => Gate::check('capture', $resource),
                // Change the type and the level (#1246)
                'canUpdate' => Gate::check('update', $resource),
                'canDelete' => Gate::check('delete', $resource),
            ],
        ]);
    }

    /**
     * The captured article of an article resource, rendered on the server (ADR 0013: raw HTML escaped). Null for other
     * types and without a capture. For the members of the community only: the caller loads the capture for them alone.
     *
     * @return array{html: string, word_count: int, reading_time: int, source: string, captured_at: string}|null
     */
    private function article(CommunityResource $resource): ?array
    {
        $capture = $resource->capture;
        if ($capture === null || $resource->type !== KnowiiResourceType::Article) {
            return null;
        }

        return [
            // The lines of the article end where its source or the reader of the page cut them
            'html' => Markdown::render($capture->markdown, newLines: false),
            'word_count' => $capture->word_count,
            'reading_time' => $capture->reading_time,
            'source' => $capture->source->value,
            'captured_at' => $capture->captured_at->toIso8601String(),
        ];
    }
}
