<?php

namespace App\Actions\Conversations;

use App\Actions\Chat\CreateChatMessage;
use App\Contracts\Conversations\StartsConversations;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ChatWrites;
use App\Support\TextKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Start a conversation of direct messages with 1 to 9 other members of the community, with a first message (#1186,
 * ADR 0028). Two members share one one-to-one conversation: writing again to the same member continues it. A group is
 * a new conversation each time. A conversation is not started when any two of its people have a block between them.
 */
class StartConversation implements StartsConversations
{
    public const string REFUSED_MESSAGE = 'You cannot write to one of these members';

    final public function start(User $user, Community $community, array $input, ?TextKey $key = null): Conversation
    {
        if (! $user->belongsToCommunity($community)) {
            throw new AuthorizationException('Only the members of the community write direct messages');
        }
        if (! $community->allowsDirectMessages()) {
            throw new BusinessException('Direct messages are turned off in this community');
        }

        /** @var array{participant_cuids: list<string>, body: string} $validated */
        $validated = Validator::make($input, [
            'participant_cuids' => ['required', 'array', 'min:1', 'max:'.(Conversation::MAX_PARTICIPANTS - 1)],
            'participant_cuids.*' => ['required', 'string', 'distinct'],
            ...CreateChatMessage::rules(),
        ])->validate();

        $others = self::members($user, $community, $validated['participant_cuids']);

        // A block between any two of the people refuses the conversation (ADR 0028 point 5): the starter and a member, or
        // two members of a group. The same words in every case: nothing tells who blocked whom
        $people = [$user->id, ...array_map(static fn (User $other): int => $other->id, $others)];
        if (DB::table('user_blocks')->whereIn('blocker_id', $people)->whereIn('blocked_id', $people)->exists()) {
            throw new BusinessException(self::REFUSED_MESSAGE);
        }

        $direct = count($others) === 1 ? $others[0] : null;
        $otherIds = array_map(static fn (User $other): int => $other->id, $others);

        $isSecondTry = false;
        $conversation = DB::transaction(function () use ($user, $community, $others, $otherIds, $direct, $validated, $key, &$isSecondTry) {
            ChatWrites::hold($user, $community->id, null, $otherIds);
            self::stillMembers($user, $community, $others);
            // The conversation of the first message of an earlier try, while the person is in it
            $first = $key?->first($user, $community, ChatMessage::query()->with('conversation')
                ->whereIn('conversation_id', $user->conversations()->where('conversations.community_id', $community->id)->select('conversations.id')), $validated, static fn (ChatMessage $message): ?string => $message->conversation?->cuid);
            $isSecondTry = $first?->conversation !== null;
            if ($isSecondTry) {
                return $first->conversation;
            }

            $conversation = $direct !== null
                ? $community->conversations()->where('direct_key', Conversation::directKey($user, $direct))->first()
                : null;

            if ($conversation === null) {
                $conversation = Conversation::create([
                    'community_id' => $community->id,
                    'created_by' => $user->id,
                    'direct_key' => $direct !== null ? Conversation::directKey($user, $direct) : null,
                ]);
                $conversation->participants()->attach([$user->id, ...$otherIds]);
            }

            SendDirectMessage::write($user, $conversation, $validated['body'], $otherIds, $key?->cuid);

            return $conversation;
        }, ChatWrites::ATTEMPTS);

        if (! $isSecondTry) {
            Log::info('Conversation started', ['conversation' => $conversation->cuid, 'participants' => count($others) + 1]);
        }

        return $conversation;
    }

    /**
     * A group conversation starts only between people who are members of the community when it is created: in the
     * transaction of the start, which holds the account rows, the membership rows of the people are read again and held (`for share`) until the
     * commit. The owner of the community has no membership row.
     *
     * @param  list<User>  $others
     *
     * @throws AuthorizationException When the starter is no longer a member
     * @throws ValidationException When another person is no longer a member
     */
    private static function stillMembers(User $user, Community $community, array $others): void
    {
        $people = [$user->id, ...array_map(static fn (User $other): int => $other->id, $others)];
        $ids = array_values(array_filter($people, static fn (int $id): bool => $id !== $community->owner_id));
        $members = $ids === [] ? [] : DB::table('community_members')
            ->where('community_id', $community->id)
            ->whereIn('user_id', $ids)
            ->sharedLock()
            ->pluck('user_id')
            ->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0)
            ->all();

        if ($user->id !== $community->owner_id && ! in_array($user->id, $members, true)) {
            throw new AuthorizationException('Only the members of the community write direct messages');
        }
        if (count(array_unique($members)) !== count($ids)) {
            throw ValidationException::withMessages(['participant_cuids' => 'Choose other members of this community']);
        }
    }

    /**
     * The other participants: members of the community, the author left out
     *
     * @param  list<string>  $cuids
     * @return list<User>
     */
    private static function members(User $user, Community $community, array $cuids): array
    {
        $cuids = array_values(array_diff($cuids, [$user->cuid]));

        $members = User::query()
            ->whereIn('cuid', $cuids)
            ->where(fn ($query) => $query
                ->where('id', $community->owner_id)
                ->orWhereHas('communities', fn ($communities) => $communities->whereKey($community->id)))
            ->get();

        if ($cuids === [] || $members->count() !== count($cuids)) {
            throw ValidationException::withMessages(['participant_cuids' => 'Choose other members of this community']);
        }

        /** @var list<User> $list */
        $list = array_values($members->all());

        return $list;
    }
}
