<?php

namespace App\Http\Controllers\API;

use App\Actions\Events\EventPublication;
use App\Actions\Pages\PageComments;
use App\Contracts\Reactions\TogglesReactions;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuthorResource;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Space;
use App\Support\SessionChat;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Reactions to posts, comments and messages (#1176, any emoji since #1204): toggle a reaction, list who reacted. The
 * comments of an event take reactions (#1516), the event itself does not.
 */
class ReactionApiController extends Controller
{
    use ApiResponses;

    private const string EMOJI_DESCRIPTION = 'An emoji of the picker (Unicode, skin tone included), for example 👍. A member reacts once with each emoji; an item takes at most 20 different emoji (422 above)';

    /**
     * Add or remove the reaction of the member to a post. Returns the new summary.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function togglePost(Request $request, Community $community, Space $space, Post $post): JsonResponse
    {
        return $this->toggle($request, $post);
    }

    /**
     * Add or remove the reaction of the member to a comment. Returns the new summary.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function toggleComment(Request $request, Community $community, Space $space, Post $post, Comment $comment): JsonResponse
    {
        return $this->toggle($request, $comment);
    }

    /**
     * Add or remove the reaction of the member to a comment on a resource (#1034). Returns the new summary.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function toggleResourceComment(Request $request, Community $community, Space $space, CommunityResource $resource, Comment $comment): JsonResponse
    {
        return $this->toggle($request, $comment);
    }

    /**
     * Who reacted to a comment on a resource, per emoji (#1034).
     */
    final public function listResourceComment(Community $community, Space $space, CommunityResource $resource, Comment $comment): JsonResponse
    {
        Gate::authorize('view', $comment);

        return self::whoReacted($comment);
    }

    /**
     * Add or remove the reaction of the member to a comment on an event (#1516). Returns the new summary. A space that the
     * person cannot read answers first (`SpaceAccess`). A person who may not see the event (a draft) gets 404, a person who
     * is not a member 403. There is no reaction on the event itself.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function toggleEventComment(Request $request, Community $community, Space $space, Event $event, Comment $comment): JsonResponse
    {
        self::ofEvent($community, $space, $event, $comment);

        return $this->toggle($request, $comment);
    }

    /**
     * Who reacted to a comment on an event, per emoji (#1516): a read, as the list of the comments. A space that the person
     * cannot read answers first (`SpaceAccess`). A person who may not see the event (a draft) gets 404; a signed-in person
     * who is not a member reads it in a public space, as for the comment of a resource.
     *
     * @throws AuthenticationException
     */
    final public function listEventComment(Request $request, Community $community, Space $space, Event $event, Comment $comment): JsonResponse
    {
        self::ofEvent($community, $space, $event, $comment);
        EventPublication::assertVisible($request->user() ?? throw new AuthenticationException, $event);
        Gate::authorize('view', $comment);

        return self::whoReacted($comment);
    }

    /**
     * Add or remove the reaction of the member to a comment on a lesson or a page (#1440). Returns the new summary. The refusals
     * are the ones of a new comment: 403 before the quiz of the lesson is answered and for a person who is not a member, 422 when
     * the comments are off. There is no reaction on the page itself.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function togglePageComment(Request $request, Community $community, Space $space, Page $page, Comment $comment): JsonResponse
    {
        self::ofPage($community, $space, $page, $comment);

        return $this->toggle($request, $comment);
    }

    /**
     * Who reacted to a comment on a lesson or a page, per emoji (#1440): a read, for the people who read the comments.
     *
     * @throws AuthenticationException
     */
    final public function listPageComment(Request $request, Community $community, Space $space, Page $page, Comment $comment): JsonResponse
    {
        self::ofPage($community, $space, $page, $comment);
        PageComments::assertReadable($request->user() ?? throw new AuthenticationException, $page);
        Gate::authorize('view', $comment);

        return self::whoReacted($comment);
    }

    /**
     * Who reacted to a post, per emoji.
     */
    final public function listPost(Community $community, Space $space, Post $post): JsonResponse
    {
        Gate::authorize('view', $post);

        return self::whoReacted($post);
    }

    /**
     * Who reacted to a comment, per emoji.
     */
    final public function listComment(Community $community, Space $space, Post $post, Comment $comment): JsonResponse
    {
        Gate::authorize('view', $comment);

        return self::whoReacted($comment);
    }

    /**
     * Add or remove a reaction of the current member on a chat message (#1185).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function toggleMessage(Request $request, Community $community, Space $space, ChatMessage $message): JsonResponse
    {
        return $this->toggle($request, $message);
    }

    /**
     * Who reacted to a chat message, per emoji (#1185).
     */
    final public function listMessage(Community $community, Space $space, ChatMessage $message): JsonResponse
    {
        Gate::authorize('view', $space);

        return self::whoReacted($message);
    }

    /**
     * Add or remove a reaction of the current member on a direct message (#1186).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function toggleDirectMessage(Request $request, Community $community, Conversation $conversation, ChatMessage $message): JsonResponse
    {
        return $this->toggle($request, $message);
    }

    /**
     * Who reacted to a direct message, per emoji (#1186).
     */
    final public function listDirectMessage(Community $community, Conversation $conversation, ChatMessage $message): JsonResponse
    {
        Gate::authorize('view', $conversation);

        return self::whoReacted($message);
    }

    /**
     * Add or remove a reaction of the current member on a message of the open session of an event (#1935), while they are in the room.
     * A person who may not join gets a 404, whether a session is open or not.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('emoji', description: self::EMOJI_DESCRIPTION, required: true, type: 'string', example: '👍')]
    final public function toggleEventMessage(Request $request, Community $community, Space $space, Event $event, ChatMessage $message): JsonResponse
    {
        EventMessageApiController::of(EventMessageApiController::in($community, $space, $event), [$message]);

        return $this->toggle($request, $message);
    }

    /**
     * Who reacted to a message of a session of an event, per emoji (#1935): for the people who read the message.
     *
     * @throws AuthenticationException
     */
    final public function listEventMessage(Request $request, Community $community, Space $space, Event $event, ChatMessage $message): JsonResponse
    {
        EventMessageApiController::of(EventMessageApiController::in($community, $space, $event), [$message]);
        SessionChat::assertReads($request->user() ?? throw new AuthenticationException, $event, $message);

        return self::whoReacted($message);
    }

    /**
     * The policies read the space and the community of the event, and the comment its event: they are known
     */
    private static function ofEvent(Community $community, Space $space, Event $event, Comment $comment): void
    {
        $space->setRelation('community', $community);
        $event->setRelation('space', $space);
        $event->setRelation('community', $community);
        $comment->setRelation('event', $event);
    }

    /**
     * As ofEvent()
     */
    private static function ofPage(Community $community, Space $space, Page $page, Comment $comment): void
    {
        $space->setRelation('community', $community);
        $page->setRelation('space', $space);
        $page->setRelation('community', $community);
        $comment->setRelation('page', $page);
    }

    /**
     * @throws AuthenticationException
     */
    private function toggle(Request $request, Post|Comment|ChatMessage $reactable): JsonResponse
    {
        $summary = app(TogglesReactions::class)->toggle($request->user() ?? throw new AuthenticationException, $reactable, $request->only(['emoji']));

        return self::successList('Reactions updated', $summary);
    }

    /**
     * The members per emoji, in the order of the first reaction with each emoji (#1204)
     */
    private static function whoReacted(Post|Comment|ChatMessage $reactable): JsonResponse
    {
        return self::successList('Reactions', $reactable->reactions()->with('user')->orderBy('created_at')->orderBy('id')->get()
            ->groupBy('emoji')
            ->map(fn (Collection $ofEmoji, $emoji) => [
                'emoji' => (string) $emoji,
                'members' => $ofEmoji->map(fn (Reaction $reaction) => $reaction->user->toResource(AuthorResource::class))->values()->all(),
            ])
            ->values()->all());
    }
}
