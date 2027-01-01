<?php

namespace App\Http\Controllers\API;

use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Space;
use App\Support\CommentThread;
use App\Support\ItemDeleteRights;
use App\Support\TextKey;
use App\Support\UnseenOnPage;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Comments on the resources of resources spaces, with one level of replies (#1034). Same actions as the comments on
 * posts (ADR 0006).
 */
class CommunityResourceCommentApiController extends Controller
{
    use ApiResponses;

    /**
     * The comments of a resource, oldest first, each with its replies (oldest first).
     * Paged with `limit` and `offset` (at most 100 comments in one answer, the replies counted, default 100): a page that
     * starts inside a thread has its top-level comment again, with the next replies only. With `comment`, the answer is the
     * page that holds this comment (404 when the list does not hold it). `metadata.totalCount` counts
     * every comment of the item. `metadata.unseenNotifications` holds the lines of your notifications that you did not see
     * and whose last comment is on this page (`cuid` and `updated_at`): send them to `POST /notifications/seen` when the
     * page is on screen. It is empty for a visitor, and for a token without the ability `notifications:read`.
     *
     * `can_open` of an `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    #[QueryParameter('limit', description: 'Comments per answer, the replies counted (1 to 100, default 100)', type: 'int', example: 100)]
    #[QueryParameter('offset', description: 'Comments to skip, the replies counted (default 0)', type: 'int', example: 0)]
    #[QueryParameter('comment', description: 'The cuid of a comment: the answer is the page that holds it, and `offset` does not count', type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    final public function index(Request $request, Community $community, Space $space, CommunityResource $resource): JsonResponse
    {
        Gate::authorize('view', $resource);
        $page = CommentThread::page($resource, CommentThread::pagination($request, $resource), $request->user());

        return self::success('Comments', [...$page['metadata'], 'unseenNotifications' => UnseenOnPage::ofComments($request, $resource, $page['shown'])], $page['items']->toResourceCollection());
    }

    /**
     * Comment a resource, or reply to a comment (parent_cuid). In a public space (`visibility` public), anyone on the
     * internet can read the comment without an account, with the name, the username and the picture of its author.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Comment in Markdown (up to 10,000 characters). In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Worth reading!')]
    #[BodyParameter('parent_cuid', description: 'The comment to reply to. A reply to a reply goes to its top-level comment (one level only)', required: false, type: 'string')]
    final public function store(Request $request, TextKey $key, Community $community, Space $space, CommunityResource $resource): JsonResponse
    {
        $comment = app(CreatesComments::class)->create($request->user() ?? throw new AuthenticationException, $resource, $request->only(['body', 'parent_cuid']), $key);
        ItemDeleteRights::attachToComments($request->user(), [$comment]);

        return self::created($comment->load(['author', 'parent', 'reactions'])->toResource(), 'Comment published');
    }

    /**
     * Edit a comment (author only).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Comment in Markdown', required: true, type: 'string')]
    final public function update(Request $request, Community $community, Space $space, CommunityResource $resource, Comment $comment): JsonResponse
    {
        $comment = app(UpdatesComments::class)->update($request->user() ?? throw new AuthenticationException, $comment, $request->only(['body']));
        ItemDeleteRights::attachToComments($request->user(), [$comment]);

        return self::success('Comment updated', null, $comment->load(['author', 'parent', 'reactions'])->toResource());
    }

    /**
     * Delete a comment (author or moderator, #1565). A comment that has replies of other people stays as a marker, with
     * every reply: the answer is 200, and the list shows "This comment was deleted." in its place. Any other comment goes
     * with its replies: the answer is 204. `delete_replies` (moderators only, 403 for the others) deletes the comment and
     * every reply under it, a marker too. A marker cannot be deleted again without it (403).
     * A person who deletes the comment of another member must rank above them (403) and names the rule that it breaks: the
     * author reads the rule and the note in "Decisions about your content", without the name of the person who deleted it.
     * For your own comment, a marker and the comment of a deleted account, leave both out (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('delete_replies', description: 'Also delete every reply, the replies of other people too (moderators of the space only). Without it, a comment that has replies of other people stays as a marker', required: false, type: 'bool', example: false)]
    #[BodyParameter('ground', description: 'The rule that the comment breaks, required for the comment of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the author, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, CommunityResource $resource, Comment $comment): JsonResponse|Response
    {
        $marker = app(DeletesComments::class)->delete($request->user() ?? throw new AuthenticationException, $comment, $request->only(['delete_replies', 'ground', 'note']));

        return $marker === null ? self::deleted() : self::success('Comment deleted, its replies stay');
    }
}
