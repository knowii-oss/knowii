<?php

namespace App\Support;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The conversations of a member in a community, newest first, with their unread counts (#1186)
 */
final class Conversations
{
    /**
     * @return BelongsToMany<Conversation, covariant User>
     */
    public static function of(User $user, Community $community): BelongsToMany
    {
        return $user->conversations()
            ->where('conversations.community_id', $community->id)
            ->select('conversations.*')
            ->selectSub(self::unreadSubquery($user), 'unread_count')
            ->with(['participants', 'latestMessage.author'])
            ->orderByDesc('conversations.last_message_at')
            ->orderByDesc('conversations.id');
    }

    /**
     * Delete the conversations of the list that have no participant any more, with their messages (ADR 0028 point 6):
     * nobody can read them, and data that nobody can read is not kept. The messages, their reactions, mentions, upload
     * usages and notification rows go with the foreign keys. Returns the number of conversations deleted.
     *
     * @param  list<int>  $conversationIds
     */
    public static function deleteIfEmpty(array $conversationIds): int
    {
        if ($conversationIds === []) {
            return 0;
        }

        $deleted = Conversation::query()->whereIn('id', $conversationIds)->whereDoesntHave('participants')->delete();

        return is_int($deleted) ? $deleted : 0;
    }

    /**
     * The messages that the member did not read in all their conversations of the community
     */
    public static function unreadTotal(User $user, Community $community): int
    {
        return self::unreadMessages($user)->where('chat_messages.community_id', $community->id)->count();
    }

    /**
     * The conversations with messages that the member did not read, in every community (#1476): the "messages" number of the
     * tab title. It reads the same cursor (`last_read_message_id`) as the unread counts above: one source.
     */
    public static function unreadConversations(User $user): int
    {
        return self::unreadMessages($user)->distinct()->count('chat_messages.conversation_id');
    }

    /**
     * The messages after the read marker of the member in the conversations that they take part in, by the others. Only
     * in the communities of which the person is still a member (the owner, or a membership): a person who left or was
     * removed reads nothing of the conversation (ConversationPolicy::view), so nothing of it is counted for them.
     */
    private static function unreadMessages(User $user): QueryBuilder
    {
        return DB::table('chat_messages')
            ->join('conversation_participants', 'conversation_participants.conversation_id', '=', 'chat_messages.conversation_id')
            ->where('conversation_participants.user_id', $user->id)
            ->whereColumn('chat_messages.id', '>', 'conversation_participants.last_read_message_id')
            ->where(fn (QueryBuilder $query) => $query->whereNull('chat_messages.author_id')->orWhere('chat_messages.author_id', '!=', $user->id))
            ->where(fn (QueryBuilder $query) => $query
                ->whereIn('chat_messages.community_id', DB::table('communities')->select('id')->where('owner_id', $user->id))
                ->orWhereIn('chat_messages.community_id', DB::table('community_members')->select('community_id')->where('user_id', $user->id)))
            ->whereNull('chat_messages.deleted_at');
    }

    /**
     * For one conversation of the list: the messages after the read marker of the member, by the others
     */
    private static function unreadSubquery(User $user): QueryBuilder
    {
        return DB::table('chat_messages')
            ->selectRaw('count(*)')
            ->whereColumn('chat_messages.conversation_id', 'conversations.id')
            ->whereColumn('chat_messages.id', '>', 'conversation_participants.last_read_message_id')
            ->where(fn (QueryBuilder $query) => $query->whereNull('chat_messages.author_id')->orWhere('chat_messages.author_id', '!=', $user->id))
            ->whereNull('chat_messages.deleted_at');
    }
}
