<?php

namespace App\Http\Controllers\API;

use App\Actions\Events\EventPublication;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Event;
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
 * Comments on the events of events spaces, with one level of replies (#1516, ADR 0053): the comments of posts and
 * resources, with the same actions (ADR 0006). A space that the person cannot read answers first (`SpaceAccess`: 404 for
 * a person who is not a member, 403 for a member). Every route then answers as the other routes of an event: 404 for an
 * event that the person may not see (a draft of another host), then 403 for a person who is not a member. A draft takes
 * no comment (422). There is no reaction on the event itself.
 */
class EventCommentApiController extends Controller
{
    use ApiResponses;

    /**
     * The comments of an event, oldest first, each with its replies (oldest first). A visitor reads the comments of a
     * published or cancelled event of a public space (404 elsewhere, and for a draft), as the event itself.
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
    final public function index(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        self::inSpace($community, $space, $event);
        // A reader who cannot see the event, a visitor too: the answer of an event that does not exist
        EventPublication::assertVisible($request->user(), $event);

        $page = CommentThread::page($event, CommentThread::pagination($request, $event), $request->user());

        return self::success('Comments', [...$page['metadata'], 'unseenNotifications' => UnseenOnPage::ofComments($request, $event, $page['shown'])], $page['items']->toResourceCollection());
    }

    /**
     * Comment an event, or reply to a comment (parent_cuid): the members of the community who can see the event, on a
     * published, cancelled or past event. A draft takes no comment (422). In a public space (`visibility` public), anyone
     * on the internet can read the comment without an account, with the name, the username and the picture of its author.
     * A first-level comment tells the host of the event.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Comment in Markdown (up to 10,000 characters). In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Thank you for the session!')]
    #[BodyParameter('parent_cuid', description: 'The comment to reply to. A reply to a reply goes to its top-level comment (one level only)', required: false, type: 'string')]
    final public function store(Request $request, TextKey $key, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        self::inSpace($community, $space, $event);
        $comment = app(CreatesComments::class)->create($user, $event, $request->only(['body', 'parent_cuid']), $key);
        ItemDeleteRights::attachToComments($request->user(), [$comment]);

        return self::created($comment->load(['author', 'parent', 'reactions'])->toResource(), 'Comment published');
    }

    /**
     * Edit a comment (author only, while a member who can read the space).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Comment in Markdown', required: true, type: 'string')]
    final public function update(Request $request, Community $community, Space $space, Event $event, Comment $comment): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        self::ofEvent($community, $space, $event, $comment);
        $comment = app(UpdatesComments::class)->update($user, $comment, $request->only(['body']));
        ItemDeleteRights::attachToComments($request->user(), [$comment]);

        return self::success('Comment updated', null, $comment->load(['author', 'parent', 'reactions'])->toResource());
    }

    /**
     * Delete a comment (author or moderator). A comment that has replies of other people stays as a marker, with every
     * reply: the answer is 200, and the list shows "This comment was deleted." in its place. Any other comment goes with
     * its replies: the answer is 204. `delete_replies` (moderators only, 403 for the others) deletes the comment and every
     * reply under it, a marker too. A marker cannot be deleted again without it (403).
     * A person who deletes the comment of another member must rank above them (403) and names the rule that it breaks: the
     * author reads the rule and the note in "Decisions about your content", without the name of the person who deleted it.
     * For your own comment, a marker and the comment of a deleted account, leave both out (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('delete_replies', description: 'Also delete every reply, the replies of other people too (moderators of the space only). Without it, a comment that has replies of other people stays as a marker', required: false, type: 'bool', example: false)]
    #[BodyParameter('ground', description: 'The rule that the comment breaks, required for the comment of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the author, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, Event $event, Comment $comment): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;
        self::ofEvent($community, $space, $event, $comment);
        $marker = app(DeletesComments::class)->delete($user, $comment, $request->only(['delete_replies', 'ground', 'note']));

        return $marker === null ? self::deleted() : self::success('Comment deleted, its replies stay');
    }

    /**
     * The policies read the space and the community of the event: they are known
     */
    private static function inSpace(Community $community, Space $space, Event $event): void
    {
        $space->setRelation('community', $community);
        $event->setRelation('space', $space);
        $event->setRelation('community', $community);
    }

    /**
     * The comment of this event (the scoped binding), with its event
     */
    private static function ofEvent(Community $community, Space $space, Event $event, Comment $comment): void
    {
        self::inSpace($community, $space, $event);
        $comment->setRelation('event', $event);
    }
}
