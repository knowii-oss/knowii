<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Notifications\TracksSpaceVisits;
use App\Support\AuthorLinks;
use App\Support\CommentThread;
use App\Support\ModerationCases;
use App\Support\NotificationFollowStates;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use App\Support\UnseenOnPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

class PostController extends Controller
{
    /**
     * Show a post of a discussion space.
     */
    public function show(Request $request, string $communitySlug, string $spaceSlug, string $postSlug): Response
    {
        // The access to the space comes before the post is read
        [$community, $space] = SpaceAccess::forPage($request, $communitySlug, $spaceSlug);
        $post = $space->posts()->with(['author', 'space', 'reactions'])->withCount('comments')->where('slug', $postSlug)->firstOrFail();

        // A member who opens the space has visited it: the dot of the navigation goes (#1476). Before the navigation is built
        if ($request->user() !== null) {
            app(TracksSpaceVisits::class)->visit($request->user(), $space);
        }

        JsonResource::withoutWrapping();
        ModerationCases::attachRemovals($request->user(), [$post]);
        // The follow control of the page has its state with the page (#1584)
        NotificationFollowStates::attach($request->user(), [$post]);
        $comments = CommentThread::page($post, CommentThread::firstPage(), $request->user());
        // The authors of the page, with one query (#1586)
        AuthorLinks::preload($request, [$post, ...$comments['items']]);

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Posts/Show.tsx)
        return Jetstream::inertia()->render($request, 'Posts/Show', [
            'community' => $community->toResource()->withLargeFields(),
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            // The Markdown source is for the reader who may edit the post (ADR 0044): every reader gets the HTML
            'post' => $post->toResource()->withLargeFields()->withSource(Gate::check('update', $post)),
            'comments' => $comments['items']->toResourceCollection(),
            // The pagination of the comments (ADR 0073): the page loads the next ones
            'commentsPagination' => $comments['metadata']['pagination'],
            // The lines about this page: the client marks them as seen when the tab is visible (#1393). A partial reload has none
            'unseenNotifications' => static fn (): array => UnseenOnPage::of($request->user(), $post, $comments['shown']),
            'permissions' => [
                'canManageSpaces' => Gate::check('manageSpaces', $community),
                'canContribute' => Gate::check('contribute', $space),
                'canModerate' => Gate::check('moderate', $space),
                'canUpdatePost' => Gate::check('update', $post),
                'canDeletePost' => Gate::check('delete', $post),
                // A moderator deletes the whole discussion, a marker too (#1565)
                'canDeletePostWithComments' => Gate::check('deleteWithComments', $post),
                'canPinPost' => Gate::check('pin', $post),
                'canComment' => Gate::check('comment', $post),
            ],
        ]);
    }
}
