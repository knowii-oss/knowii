<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Chat\UpdatesChatMessages;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use App\Support\AuthorLinks;
use App\Support\ItemDeleteRights;
use App\Support\SessionChat;
use App\Support\TextKey;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The chat of the live sessions of an event (#1935, ADR 0103), in the form of the chat of a space (ChatMessageApiController). It is
 * read when no session is open, and also when the live rooms are switched off on the instance.
 */
class EventMessageApiController extends Controller
{
    use ApiResponses;

    /**
     * The first-level messages of the sessions of an event, oldest first in the page. Without a parameter, the newest page; with
     * `before` (a message cuid), the page of older messages before it. To read from the start on: `start=first`, then `after` with the
     * last message of each page. `start` with a message begins the page there. `metadata.has_more` says whether older ones exist, and
     * `metadata.has_newer` whether newer ones do.
     *
     * For the members of the community who can open the event, with or without a replay; everybody else gets a 404. While a session
     * is open, a person who may not join it gets the messages of the sessions before it.
     *
     * `session` of a message names its live session: `cuid` and `opened_at`.
     *
     * `can_open` of the `author` says whether the member page of this person opens; a token needs the ability `communities:read` for
     * it. Without it, the field is absent.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('before', description: 'The cuid of a message: return the messages before it', type: 'string')]
    #[QueryParameter('after', description: 'The cuid of a message: return the messages after it', type: 'string')]
    #[QueryParameter('start', description: '`first`, or the cuid of a first-level message: the page begins there', type: 'string')]
    final public function index(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $reader = self::reader($request, $community, $space, $event);

        // Only what this person reads: a message of a session that they may not join is no cursor, and no older or newer one
        $messages = SessionChat::messagesFor($reader, $event)->whereNull('parent_id');
        $query = $messages->clone()->with(['author', 'reactions']);
        $cursor = null;
        foreach (['start' => '>=', 'after' => '>', 'before' => '<'] as $name => $side) {
            $cuid = $request->query($name);
            if (is_string($cuid) && $cuid !== '') {
                $cursor = $name;
                if ($cuid !== 'first' || $name !== 'start') {
                    $id = $messages->clone()->where('cuid', $cuid)->value('id');
                    is_numeric($id) ? $query->where('id', $side, (int) $id) : $query->whereRaw('false');
                }
                break;
            }
        }

        $readsOn = $cursor === 'start' || $cursor === 'after';
        $items = $query->orderBy('id', $readsOn ? 'asc' : 'desc')->limit(Constants::CHAT_MESSAGES_PER_PAGE + 1)->get();
        $goesOn = $items->count() > Constants::CHAT_MESSAGES_PER_PAGE;
        $page = $items->take(Constants::CHAT_MESSAGES_PER_PAGE)->sortBy('id')->values();
        self::attach($reader, $event, $page);
        $isBeyond = fn (string $side, ?ChatMessage $end): bool => $end !== null && $messages->clone()->where('id', $side, $end->id)->exists();

        return self::success('Messages', [
            'has_more' => $readsOn ? $isBeyond('<', $page->first()) : $goesOn,
            'has_newer' => $readsOn ? $goesOn : $cursor === 'before' && $isBeyond('>', $page->last()),
        ], $page->toResourceCollection());
    }

    /**
     * One message (a live update loads it again). A message of the open session is a 404 for a person who may not join it.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community, Space $space, Event $event, ChatMessage $message): JsonResponse
    {
        $reader = self::reader($request, $community, $space, $event, $message);
        self::attach($reader, $event, [$message]);

        return self::success('Message', null, $message->load(['author', 'reactions', 'parent'])->toResource());
    }

    /**
     * The thread of a message: the message and its replies, oldest first. A message of the open session is a 404 for a person who
     * may not join it.
     *
     * @throws AuthenticationException
     */
    final public function thread(Request $request, Community $community, Space $space, Event $event, ChatMessage $message): JsonResponse
    {
        $reader = self::reader($request, $community, $space, $event, $message);
        if ($message->parent_id !== null) {
            throw new BusinessException('Threads start at a first-level message');
        }
        $replies = $message->replies()->with(['author', 'reactions'])->get();
        // The answer names the first message of each reply: it is known
        $replies->each(static fn (ChatMessage $reply) => $reply->setRelation('parent', $message));
        self::attach($reader, $event, [$message, ...$replies]);
        // The authors of the thread, with one query (#1586)
        AuthorLinks::preload($request, [$message, ...$replies]);

        return self::success('Thread', null, [
            'message' => $message->load(['author', 'reactions'])->toResource(),
            'replies' => $replies->toResourceCollection(),
        ]);
    }

    /**
     * Write a message in the chat of the open session, or a reply in a thread of it with `parent_cuid`. The people who are in the
     * room write. A person who may not join gets a 404, whether a session is open or not.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'Text of the message in Markdown (up to 10 000 characters)', required: true, type: 'string', example: 'Hello everyone!')]
    #[BodyParameter('parent_cuid', description: 'The first message of a thread of the open session: the new message is a reply in it', required: false, type: 'string')]
    #[OpenApiResponse(422, 'No session is open: "The room is not open yet." or "The session is over.". The person is not in the room: "Join the session to write in its chat."', type: 'array{message: string}')]
    final public function store(Request $request, TextKey $key, Community $community, Space $space, Event $event): JsonResponse
    {
        self::in($community, $space, $event);
        $author = $request->user() ?? throw new AuthenticationException;
        $message = app(CreatesChatMessages::class)->create($author, $event, $request->only(['body', 'parent_cuid']), $key);
        self::attach($author, $event, [$message]);

        return self::created($message->load(['author', 'reactions', 'parent'])->toResource(), 'Message sent');
    }

    /**
     * The author changes the text of their message while its session is open and they are in the room.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('body', description: 'New text of the message in Markdown', required: true, type: 'string')]
    #[OpenApiResponse(422, 'No session is open: "The session is over.". The person is not in the room: "Join the session to write in its chat."', type: 'array{message: string}')]
    final public function update(Request $request, Community $community, Space $space, Event $event, ChatMessage $message): JsonResponse
    {
        self::of(self::in($community, $space, $event), [$message]);
        $author = $request->user() ?? throw new AuthenticationException;
        $message = app(UpdatesChatMessages::class)->update($author, $message, $request->only(['body']));
        self::attach($author, $event, [$message]);

        return self::success('Message updated', null, $message->load(['author', 'reactions', 'parent'])->toResource());
    }

    /**
     * The author or a member who moderates the space deletes a message, at any time. It stays as a marker. The host of the event has no
     * right of their own over the messages of others.
     * A person who deletes the message of another member must rank above them (403) and names the rule that it breaks: the
     * author reads the rule and the note in "Decisions about your content", without the name of the person who deleted it.
     * For your own message and the message of a deleted account, leave both out (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('ground', description: 'The rule that the message breaks, required for the message of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the author, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, Event $event, ChatMessage $message): JsonResponse
    {
        self::of(self::in($community, $space, $event), [$message]);
        app(DeletesChatMessages::class)->delete($request->user() ?? throw new AuthenticationException, $message, $request->only(['ground', 'note']));

        return self::success('Message deleted');
    }

    /**
     * The person who reads, after the check that they may
     *
     * @throws AuthenticationException
     */
    private static function reader(Request $request, Community $community, Space $space, Event $event, ?ChatMessage $message = null): User
    {
        $reader = $request->user() ?? throw new AuthenticationException;
        self::of(self::in($community, $space, $event), $message === null ? [] : [$message]);
        SessionChat::assertReads($reader, $event, $message);

        return $reader;
    }

    /**
     * What an answer says about each message to this person: its session, and whether they may delete it
     *
     * @param  iterable<ChatMessage>  $messages
     */
    private static function attach(User $person, Event $event, iterable $messages): void
    {
        $known = self::of($event, $messages);
        ItemDeleteRights::attach($person, $known);
        SessionChat::nameSessions($event, $known);
    }

    /**
     * The policies read the space and the community of the event: they are known
     */
    public static function in(Community $community, Space $space, Event $event): Event
    {
        $space->setRelation('community', $community);

        return $event->setRelation('space', $space)->setRelation('community', $community);
    }

    /**
     * The policies read the event of the message: it is known
     *
     * @param  iterable<ChatMessage>  $messages
     * @return list<ChatMessage>
     */
    public static function of(Event $event, iterable $messages): array
    {
        $known = [];
        foreach ($messages as $message) {
            $known[] = $message->setRelation('event', $event)->setRelation('community', $event->community);
        }

        return $known;
    }
}
