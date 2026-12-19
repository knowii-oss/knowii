<?php

namespace App\Actions\Conversations;

use App\Contracts\Conversations\LeavesConversations;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\Conversations;
use App\Support\LiveConnections;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * A participant leaves a group conversation (ADR 0028). Their participant row goes, so they no longer read it, count
 * it or get a live update of it, and their live connections end (ADR 0075) so that its channel closes. The others read
 * a line "<name> left the conversation" (a message with the notice `left`, without a text) and get it live. A group
 * stays a group, also with two people or one: it never becomes their one-to-one conversation. A one-to-one
 * conversation cannot be left: a block is its tool. Leaving works also when the community turned direct messages off.
 * When the last person leaves, nobody can read the conversation any more: it is deleted with its messages.
 *
 * The same rule takes a person who is no longer a member of the community out of its groups (forFormerMember), and a
 * deleted account out of every conversation (forDeletedAccount, without a line): one code path, takeOut().
 */
class LeaveConversation implements LeavesConversations
{
    public const string DIRECT_MESSAGE = 'A conversation between two members cannot be left. Block the member to stop their messages.';

    final public function leave(User $user, Conversation $conversation): void
    {
        Gate::forUser($user)->authorize('view', $conversation);

        if ($conversation->isDirect()) {
            throw new BusinessException(self::DIRECT_MESSAGE);
        }

        $deleted = self::takeOut($user, [$conversation->id], true);

        Log::info('Conversation left', ['conversation' => $conversation->cuid, 'user' => $user->cuid, 'deleted' => $deleted > 0]);
        LiveConnections::endFor($user);
    }

    final public function forFormerMember(User $user, Community $community): void
    {
        $groups = DB::table('conversation_participants')
            ->join('conversations', 'conversations.id', '=', 'conversation_participants.conversation_id')
            ->where('conversation_participants.user_id', $user->id)
            ->where('conversations.community_id', $community->id)
            ->whereNull('conversations.direct_key');

        self::takeOut($user, self::ids($groups, 'conversations.id'), true);
    }

    final public function forDeletedAccount(User $user): void
    {
        self::takeOut($user, self::ids(DB::table('conversation_participants')->where('user_id', $user->id), 'conversation_id'), false);
    }

    /**
     * The rule of a leave, for each conversation of the list, in one transaction (the one of the caller when there is
     * one): the row of the account and then the row of each conversation are locked, the participant row of the person goes, a conversation without a
     * participant goes with its messages, and the others of a conversation that stays read the line of a leave (when
     * `$withNotice`) and get it live. Returns the number of conversations that it deleted.
     *
     * @param  list<int>  $conversationIds
     */
    private static function takeOut(User $user, array $conversationIds, bool $withNotice): int
    {
        if ($conversationIds === []) {
            return 0;
        }

        /** @var array{list<ChatMessage>, int} $result */
        $result = DB::transaction(static function () use ($user, $conversationIds, $withNotice): array {
            // Every path locks the account row first, then the conversation rows. An account that is gone has no participant
            // row left
            if (User::query()->whereKey($user->id)->lock('for key share')->value('id') === null) {
                return [[], 0];
            }

            // The rows of the conversations, locked in the order of their ids: two last people who leave at the same moment
            // count one after the other, and two calls on several conversations take their locks in the same order
            // (with their community, for the live update of a line)
            $conversations = Conversation::query()->with('community')->whereIn('id', $conversationIds)->orderBy('id')->lockForUpdate()->get();

            $notices = [];
            $deleted = 0;
            foreach ($conversations as $conversation) {
                // Two requests of the same person leave once: the second deletes no row and writes no line
                $left = DB::table('conversation_participants')
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', $user->id)
                    ->delete();
                if ($left === 0) {
                    continue;
                }

                // The last person left: nobody can read the conversation any more, so it goes with its messages
                if (Conversations::deleteIfEmpty([$conversation->id]) > 0) {
                    $deleted++;

                    continue;
                }
                if (! $withNotice) {
                    continue;
                }

                $notice = ChatMessage::create([
                    'community_id' => $conversation->community_id,
                    'conversation_id' => $conversation->id,
                    'author_id' => $user->id,
                    'body' => '',
                    'body_html' => '',
                    'notice' => ChatMessage::NOTICE_LEFT,
                    // Explicit: the model does not read the database default after the insert
                    'reply_count' => 0,
                ]);
                $notice->setRelation('conversation', $conversation);
                $conversation->update(['last_message_at' => $notice->created_at]);
                $notices[] = $notice;
            }

            return [$notices, $deleted];
        });
        [$notices, $deleted] = $result;

        // The participants who stay: the person who left is no longer one of them. A conversation that went has nobody to
        // tell. The event goes after the commit of the outer transaction
        foreach ($notices as $notice) {
            ChatMessageEvents::dispatch(ChatMessageEvents::CREATED, $notice);
        }

        return $deleted;
    }

    /**
     * The conversation ids that the query reads, in its column `$column`
     *
     * @return list<int>
     */
    private static function ids(QueryBuilder $query, string $column): array
    {
        return array_values(array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, $query->pluck($column)->all()));
    }
}
