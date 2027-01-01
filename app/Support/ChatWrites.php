<?php

namespace App\Support;

use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;

/**
 * A write in a chat holds the rows that it needs until its commit, in the order of the deletes: the accounts, the community, the space,
 * the conversation or the event, then the message. So a delete waits for the write, or the write finds that the row is gone and says so.
 */
final class ChatWrites
{
    public const string GONE_MESSAGE = 'This chat is no longer there.';

    public const string DELETED_MESSAGE = 'This message was deleted.';

    /**
     * A deadlock starts the transaction again, this many times in all
     */
    public const int ATTEMPTS = 3;

    /**
     * Before the rights are read: the models hold the places that the rights ask for, so a delete that comes now takes none of them away
     *
     * @throws BusinessException The chat is gone
     */
    public static function assertThere(Space|Event|Conversation|ChatMessage $item): void
    {
        $places = array_keys(array_filter([
            'community' => true,
            'space.community' => $item instanceof Event || ($item instanceof ChatMessage && $item->space_id !== null),
            'event.space.community' => $item instanceof ChatMessage && $item->event_id !== null,
            'conversation.community' => $item instanceof ChatMessage && $item->conversation_id !== null,
        ]));
        $item->loadMissing($places);
        foreach ($places as $place) {
            if (data_get($item, $place) === null) {
                throw new BusinessException(self::GONE_MESSAGE);
            }
        }
    }

    /**
     * In the transaction of the write
     *
     * @param  list<int>  $others  more accounts that the write names
     * @return list<int> the ones of all these accounts that are still there
     *
     * @throws AuthenticationException The account of the writer is gone
     * @throws BusinessException The chat is gone
     */
    public static function hold(User $writer, int $communityId, ?int $spaceId = null, array $others = []): array
    {
        $accounts = array_values(User::query()->whereKey([$writer->id, ...$others])->orderBy('id')->lock('for key share')->get(['id'])
            ->map(static fn (User $user): int => $user->id)->all());
        if (! in_array($writer->id, $accounts, true)) {
            throw new AuthenticationException;
        }
        if (Community::query()->whereKey($communityId)->lock('for key share')->value('id') === null
            || ($spaceId !== null && Space::query()->whereKey($spaceId)->lock('for key share')->value('id') === null)) {
            throw new BusinessException(self::GONE_MESSAGE);
        }

        return $accounts;
    }

    /**
     * The message as it is now, held: nobody changes or deletes it, and nobody counts its replies, until the commit
     *
     * @throws BusinessException It is gone, or only its marker is there
     */
    public static function message(ChatMessage $message): ChatMessage
    {
        $now = ChatMessage::query()->whereKey($message->id)->lock('for no key update')->first();

        return $now === null || $now->isDeleted() ? throw new BusinessException(self::DELETED_MESSAGE) : $now;
    }

    /**
     * The count of the replies of a first message and the time of the last one. The row is held before the replies are counted: the count
     * sees each reply that another request wrote or deleted before
     */
    public static function countReplies(int $firstId): void
    {
        $first = ChatMessage::query()->whereKey($firstId)->lock('for no key update')->first();
        if ($first !== null) {
            $replies = $first->replies()->whereNull('deleted_at');
            $first->update(['reply_count' => $replies->count(), 'last_reply_at' => $replies->max('created_at')]);
        }
    }

    /**
     * Changes a message that is still there, and tells the open pages
     *
     * @param  RoomSession|null  $session  For a message of a session, what SessionChat::assertWrites() gave: it stays open until the commit
     * @param  Closure(): void  $write
     */
    public static function change(User $user, ChatMessage $message, ?RoomSession $session, string $change, Closure $write): void
    {
        DB::transaction(static function () use ($user, $message, $session, $change, $write): void {
            self::hold($user, $message->community_id, $message->spaceOfPlace()?->id);
            if ($session !== null) {
                SessionChat::assertStillOpen($session);
            }
            self::message($message);
            $message->refresh();
            $write();
            self::tell($change, $message);
        }, self::ATTEMPTS);
    }

    /**
     * Before the commit, while everything is there: the event goes out after it, and the answer needs these relations
     */
    public static function tell(string $change, ChatMessage $message): void
    {
        self::assertThere($message);
        ChatMessageEvents::dispatch($change, $message);
    }
}
