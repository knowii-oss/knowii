<?php

namespace App\Http\Controllers\API;

use App\Actions\Pages\PageComments;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Contracts\Pages\SetsCommentsClosed;
use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Page;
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

/**
 * Comments on the lessons of a course and on the pages of a pages space, with one level of replies (#1440, ADR 0097): the
 * comments of posts, resources and events, with the same actions (ADR 0006). A space that the person cannot read answers first
 * (`SpaceAccess`: 404 for a person who is not a member, 403 for a member, also for a free preview). Every route then answers in
 * this order: 404 for a section, 403 before the quiz of the lesson is answered (a quiz that gives a grade), 403 for a person who
 * is not a member, 422 for a new comment while the comments are off. There is no reaction on the page itself.
 */
class PageCommentApiController extends Controller
{
    use ApiResponses;

    /**
     * The comments of a lesson or a page, oldest first, each with its replies (oldest first).
     *
     * A visitor reads the comments of a
     * page of a public space (404 elsewhere). The comments of a lesson with a quiz that gives a grade are for the members who
     * answered the quiz once, and for the people who manage the lessons (403 for the others): they can give the answers away.
     * Comments that are off stay readable.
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
    final public function index(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        self::inSpace($community, $space, $page);
        PageComments::assertReadable($request->user(), $page);

        $comments = CommentThread::page($page, CommentThread::pagination($request, $page), $request->user());

        return self::success('Comments', [...$comments['metadata'], 'unseenNotifications' => UnseenOnPage::ofComments($request, $page, $comments['shown'])], $comments['items']->toResourceCollection());
    }

    /**
     * Comment a lesson or a page, or reply to a comment (parent_cuid): the members of the community who read its comments. The
     * posting policy of the space does not count: it says who writes the lessons. 422 while the comments are off, for the whole
     * space or for this page. In a public space (`visibility` public), anyone on the internet can read the comment without an
     * account, with the name, the username and the picture of its author.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Comment in Markdown (up to 10,000 characters). In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Does this also work for a short note?')]
    #[BodyParameter('parent_cuid', description: 'The comment to reply to. A reply to a reply goes to its top-level comment (one level only)', required: false, type: 'string')]
    final public function store(Request $request, TextKey $key, Community $community, Space $space, Page $page): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        self::inSpace($community, $space, $page);
        $comment = app(CreatesComments::class)->create($user, $page, $request->only(['body', 'parent_cuid']), $key);
        ItemDeleteRights::attachToComments($request->user(), [$comment]);

        return self::created($comment->load(['author', 'parent', 'reactions'])->toResource(), 'Comment published');
    }

    /**
     * Edit a comment (author only, while a member who can read the comments of the lesson). It works while the comments are off.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Comment in Markdown', required: true, type: 'string')]
    final public function update(Request $request, Community $community, Space $space, Page $page, Comment $comment): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        self::ofPage($community, $space, $page, $comment);
        $comment = app(UpdatesComments::class)->update($user, $comment, $request->only(['body']));
        ItemDeleteRights::attachToComments($request->user(), [$comment]);

        return self::success('Comment updated', null, $comment->load(['author', 'parent', 'reactions'])->toResource());
    }

    /**
     * Delete a comment (author or moderator). It works while the comments are off. A comment that has replies of other people
     * stays as a marker, with every reply: the answer is 200, and the list shows "This comment was deleted." in its place. Any
     * other comment goes with its replies: the answer is 204. `delete_replies` (moderators only, 403 for the others) deletes the
     * comment and every reply under it, a marker too. A marker cannot be deleted again without it (403).
     * A person who deletes the comment of another member must rank above them (403) and names the rule that it breaks: the
     * author reads the rule and the note in "Decisions about your content", without the name of the person who deleted it.
     * For your own comment, a marker and the comment of a deleted account, leave both out (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('delete_replies', description: 'Also delete every reply, the replies of other people too (moderators of the space only). Without it, a comment that has replies of other people stays as a marker', required: false, type: 'bool', example: false)]
    #[BodyParameter('ground', description: 'The rule that the comment breaks, required for the comment of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the author, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, Page $page, Comment $comment): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;
        self::ofPage($community, $space, $page, $comment);
        $marker = app(DeletesComments::class)->delete($user, $comment, $request->only(['delete_replies', 'ground', 'note']));

        return $marker === null ? self::deleted() : self::success('Comment deleted, its replies stay');
    }

    /**
     * Turn the comments of one lesson or page off.
     *
     * For the people who manage the pages of the space. Nobody adds a comment, a reply or a reaction then. The comments that are
     * there stay readable, and their authors change and delete them. The date of the page stays. A repeat changes nothing. 422 for
     * a section. The comments of the whole course or pages space are the field `comments_enabled` of the space.
     *
     * @throws AuthenticationException
     */
    final public function close(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        return self::set($request, $community, $space, $page, true);
    }

    /**
     * Turn the comments of one lesson or page on again.
     *
     * Members add comments when the ones of the space are on too (`comments_enabled`). A repeat changes nothing.
     *
     * @throws AuthenticationException
     */
    final public function open(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        return self::set($request, $community, $space, $page, false);
    }

    /**
     * @throws AuthenticationException
     */
    private static function set(Request $request, Community $community, Space $space, Page $page, bool $isClosed): JsonResponse
    {
        self::inSpace($community, $space, $page);
        app(SetsCommentsClosed::class)->set($request->user() ?? throw new AuthenticationException, $page, $isClosed);

        return self::success($isClosed ? 'The comments of the page are off' : 'The comments of the page are on', null, $page->refresh()->load('author')->toResource()->withLargeFields()->withComments());
    }

    /**
     * The policies read the space and the community of the page: they are known
     */
    private static function inSpace(Community $community, Space $space, Page $page): void
    {
        $space->setRelation('community', $community);
        $page->setRelation('space', $space);
        $page->setRelation('community', $community);
    }

    /**
     * The comment of this page (the scoped binding), with its page
     */
    private static function ofPage(Community $community, Space $space, Page $page, Comment $comment): void
    {
        self::inSpace($community, $space, $page);
        $comment->setRelation('page', $page);
    }
}
