<?php

namespace App\Http\Controllers\API;

use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Posts\PinsPosts;
use App\Contracts\Posts\UpdatesPosts;
use App\Http\Controllers\Controller;
use App\Http\Resources\NewestPostResource;
use App\Models\Community;
use App\Models\Post;
use App\Models\Space;
use App\Support\ModerationCases;
use App\Support\NotificationFollowStates;
use App\Support\Pagination;
use App\Support\PublicCommunity;
use App\Support\TextKey;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Posts of discussion spaces (#1174). Changes are delegated to the actions (ADR 0006).
 */
class PostApiController extends Controller
{
    use ApiResponses;

    /**
     * List the posts of a space: pinned first, then the newest. The markers of deleted posts are not listed. Offset pagination (ADR 0011).
     *
     * A list does not hold the full text: `body_html` is null, get one post to read it. Each post has an `excerpt` (the first
     * words as plain text, 200 characters at most, without the pictures, the videos and the code blocks), `images_count`,
     * `videos_count`, and `thumbnail_url` (the smallest version of its first picture, null when that picture is not an
     * upload of this instance).
     *
     * `can_open` of the `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    #[QueryParameter('limit', description: 'Number of posts (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of posts to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request, Community $community, Space $space): JsonResponse
    {
        Gate::authorize('view', $space);

        $page = Pagination::fromRequest($request)->apply($space->posts()->listed()->with(['author', 'space', 'reactions'])->withCount('comments')->forSpacePage());
        // The follow state of the current member, for the whole page with one query (#1475)
        NotificationFollowStates::attach($request->user(), $page['items']);

        return self::success('Posts', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * The newest posts of the public discussion spaces of a community (10 at most), for its public page (#1485, ADR 0044):
     * the title, an excerpt, the author (name, username, avatar), the space and the date of each. Never the posts of
     * a space that is not public, of a chat space or of another community, nor the marker of a deleted post. A visitor
     * and a signed-in person who is not a member get it when the community has a public space that is not a chat space:
     * 404 to a visitor and 403 to the signed-in person otherwise. A member gets the same list.
     *
     * `can_open` of the `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    final public function newest(Request $request, Community $community): JsonResponse
    {
        if (! PublicCommunity::isMember($request->user(), $community)) {
            PublicCommunity::ensureExists($community, $request);
        }

        return self::success('Newest posts', null, PublicCommunity::newestPosts($community)->toResourceCollection(NewestPostResource::class));
    }

    /**
     * Write a post in a discussion space. In a public space (`visibility` public), anyone on the internet can read the
     * post without an account, with the name, the username and the picture of its author.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: 'Title (3 to 200 characters). In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Welcome to the community')]
    #[BodyParameter('body', description: 'Body in Markdown (up to 50,000 characters). Raw HTML is escaped. In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Hello **everyone**!')]
    #[BodyParameter('notify_now', description: 'true: tell the members at Everything now, without the 5 minutes of waiting in which a deletion tells nobody. For the people who can moderate the space only (403 for the others). Default false', required: false, type: 'bool', example: false)]
    final public function store(Request $request, TextKey $key, Community $community, Space $space): JsonResponse
    {
        $post = app(CreatesPosts::class)->create($request->user() ?? throw new AuthenticationException, $space, $request->only(['title', 'body', 'notify_now']), $key);

        NotificationFollowStates::attach($request->user(), [$post]);

        return self::created(self::loaded($post)->toResource()->withLargeFields(), 'Post created');
    }

    /**
     * Get a post, with its HTML (`body_html`), the fields of the list and the number of its comments. A member of the
     * community also gets its Markdown source (`body`), which the editor needs; a visitor and a person who is not a member do
     * not (ADR 0044).
     *
     * `can_open` of the `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    final public function show(Request $request, Community $community, Space $space, Post $post): JsonResponse
    {
        Gate::authorize('view', $post);
        ModerationCases::attachRemovals($request->user(), [$post]);
        NotificationFollowStates::attach($request->user(), [$post]);

        return self::success('Post', null, self::loaded($post)->toResource()->withLargeFields());
    }

    /**
     * Edit a post (author only).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: 'Title (3 to 200 characters)', required: false, type: 'string')]
    #[BodyParameter('body', description: 'Body in Markdown', required: false, type: 'string')]
    final public function update(Request $request, Community $community, Space $space, Post $post): JsonResponse
    {
        $post = app(UpdatesPosts::class)->update($request->user() ?? throw new AuthenticationException, $post, $request->only(['title', 'body']));

        NotificationFollowStates::attach($request->user(), [$post]);

        return self::success('Post updated', null, self::loaded($post)->toResource()->withLargeFields());
    }

    /**
     * Delete a post (author or moderator, #1565). A post that has comments of other people stays as a marker, with every
     * comment: the answer is 200, and the post page shows "This post was deleted" with the discussion (the lists skip
     * it). Any other post goes with its comments: the answer is 204. `delete_comments` (moderators only, 403 for the
     * others) deletes the post and its whole discussion, a marker too. A marker cannot be deleted again without it (403).
     * A person who deletes the post of another member must rank above them (403) and names the rule that it breaks: the
     * author reads the rule and the note in "Decisions about your content", without the name of the person who deleted it.
     * For your own post, a marker and the post of a deleted account, leave both out (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('delete_comments', description: 'Also delete every comment and reply, the ones of other people too (moderators of the space only). Without it, a post that has comments of other people stays as a marker', required: false, type: 'bool', example: false)]
    #[BodyParameter('ground', description: 'The rule that the post breaks, required for the post of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the author, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, Post $post): JsonResponse|Response
    {
        $marker = app(DeletesPosts::class)->delete($request->user() ?? throw new AuthenticationException, $post, $request->only(['delete_comments', 'ground', 'note']));

        return $marker === null ? self::deleted() : self::success('Post deleted, its comments stay');
    }

    /**
     * Pin or unpin a post (moderators).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('pinned', description: 'true to pin the post at the top of the space, false to unpin it', required: true, type: 'bool')]
    final public function pin(Request $request, Community $community, Space $space, Post $post): JsonResponse
    {
        $post = app(PinsPosts::class)->pin($request->user() ?? throw new AuthenticationException, $post, $request->only(['pinned']));

        NotificationFollowStates::attach($request->user(), [$post]);

        return self::success($post->is_pinned ? 'Post pinned' : 'Post unpinned', null, self::loaded($post)->toResource()->withLargeFields());
    }

    /**
     * The post with all that an answer for one post holds. The list of a space puts this answer in the place of its own one
     * after a live update, so it holds the number of comments too (#1593)
     */
    private static function loaded(Post $post): Post
    {
        return $post->load(['author', 'space', 'reactions'])->loadCount('comments');
    }
}
