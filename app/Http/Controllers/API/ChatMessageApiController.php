<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Chat\MarksChatAsRead;
use App\Contracts\Chat\UpdatesChatMessages;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Space;
use App\Support\AuthorLinks;
use App\Support\ItemDeleteRights;
use App\Support\NotificationFollowStates;
use App\Support\TextKey;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The messages of a chat space and their threads (#1185). Cursor pagination for the feed (ADR 0011): the newest
 * messages first, then the older ones before a cursor.
 */
class ChatMessageApiController extends Controller
{
    use ApiResponses;

    /**
     * The first-level messages of a chat space, oldest first in the page. Without `before`, the newest page; with
     * `before` (a message cuid), the page of older messages before it. `metadata.has_more` says whether older ones exist.
     *
     * `can_open` of the `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    #[QueryParameter('before', description: 'The cuid of a message: return the messages before it', type: 'string')]
    final public function index(Request $request, Community $community, Space $space): JsonResponse
    {
        Gate::authorize('view', $space);
        self::assertChatSpace($space);

        $query = $space->chatMessages()->whereNull('parent_id')->with(['author', 'reactions']);
        $before = $request->query('before');
        if (is_string($before) && $before !== '') {
            $cursor = $space->chatMessages()->where('cuid', $before)->value('id');
            $query->where('id', '<', is_numeric($cursor) ? (int) $cursor : 0);
        }

        $items = $query->orderByDesc('id')->limit(Constants::CHAT_MESSAGES_PER_PAGE + 1)->get();
        $hasMore = $items->count() > Constants::CHAT_MESSAGES_PER_PAGE;
        $page = $items->take(Constants::CHAT_MESSAGES_PER_PAGE)->reverse()->values();
        // The follow state of the current member for the threads of the page, with one query (#1475)
        NotificationFollowStates::attach($request->user(), $page);
        ItemDeleteRights::attach($request->user(), $page);

        return self::success('Messages', ['has_more' => $hasMore], $page->toResourceCollection());
    }

    /**
     * One message (a live update loads it again).
     *
     * `can_open` of the `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    final public function show(Request $request, Community $community, Space $space, ChatMessage $message): JsonResponse
    {
        Gate::authorize('view', $space);
        NotificationFollowStates::attach($request->user(), [$message]);
        ItemDeleteRights::attach($request->user(), [$message]);

        return self::success('Message', null, $message->load(['author', 'reactions', 'parent'])->toResource());
    }

    /**
     * The thread of a message: the message and its replies, oldest first.
     *
     * `can_open` of the `author` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    final public function thread(Request $request, Community $community, Space $space, ChatMessage $message): JsonResponse
    {
        Gate::authorize('view', $space);
        if ($message->parent_id !== null) {
            throw new BusinessException('Threads start at a first-level message');
        }
        NotificationFollowStates::attach($request->user(), [$message]);
        $replies = $message->replies()->with(['author', 'reactions'])->get();
        // The answer names the first message of each reply: it is known
        $replies->each(static fn (ChatMessage $reply) => $reply->setRelation('parent', $message));
        ItemDeleteRights::attach($request->user(), [$message, ...$replies]);
        // The authors of the thread, with one query (#1586)
        AuthorLinks::preload($request, [$message, ...$replies]);

        return self::success('Thread', null, [
            'message' => $message->load(['author', 'reactions'])->toResource(),
            'replies' => $replies->toResourceCollection(),
        ]);
    }

    /**
     * Write a message, or a reply in a thread with `parent_cuid`.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Text of the message in Markdown (up to 10 000 characters)', required: true, type: 'string', example: 'Hello everyone!')]
    #[BodyParameter('parent_cuid', description: 'The first message of a thread: the new message is a reply in it', required: false, type: 'string')]
    final public function store(Request $request, TextKey $key, Community $community, Space $space): JsonResponse
    {
        $message = app(CreatesChatMessages::class)->create($request->user() ?? throw new AuthenticationException, $space, $request->only(['body', 'parent_cuid']), $key);

        NotificationFollowStates::attach($request->user(), [$message]);
        ItemDeleteRights::attach($request->user(), [$message]);

        return self::created($message->load(['author', 'reactions', 'parent'])->toResource(), 'Message sent');
    }

    /**
     * The author changes the text of their message.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'New text of the message in Markdown', required: true, type: 'string')]
    final public function update(Request $request, Community $community, Space $space, ChatMessage $message): JsonResponse
    {
        $message = app(UpdatesChatMessages::class)->update($request->user() ?? throw new AuthenticationException, $message, $request->only(['body']));

        NotificationFollowStates::attach($request->user(), [$message]);
        ItemDeleteRights::attach($request->user(), [$message]);

        return self::success('Message updated', null, $message->load(['author', 'reactions', 'parent'])->toResource());
    }

    /**
     * The author or a member who moderates the space deletes a message. It stays as a marker.
     * A person who deletes the message of another member must rank above them (403) and names the rule that it breaks: the
     * author reads the rule and the note in "Decisions about your content", without the name of the person who deleted it.
     * For your own message and the message of a deleted account, leave both out (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('ground', description: 'The rule that the message breaks, required for the message of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the author, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, ChatMessage $message): JsonResponse
    {
        app(DeletesChatMessages::class)->delete($request->user() ?? throw new AuthenticationException, $message, $request->only(['ground', 'note']));

        return self::success('Message deleted');
    }

    /**
     * Remember the last first-level message that the member read in the space (unread markers). With a reply, the mentions
     * of its thread up to it are read, and the marker of the space stays.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('message_cuid', description: 'The last first-level message that the member saw, or the last reply that they saw in a thread', required: true, type: 'string')]
    final public function read(Request $request, Community $community, Space $space): JsonResponse
    {
        app(MarksChatAsRead::class)->markAsRead($request->user() ?? throw new AuthenticationException, $space, $request->only(['message_cuid']));

        return self::success('Read');
    }

    private static function assertChatSpace(Space $space): void
    {
        if ($space->type !== KnowiiSpaceType::Chat) {
            throw new BusinessException('Messages only exist in chat spaces');
        }
    }
}
