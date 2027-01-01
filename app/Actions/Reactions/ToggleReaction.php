<?php

namespace App\Actions\Reactions;

use App\Actions\Comments\CommentRefusals;
use App\Contracts\Reactions\TogglesReactions;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\ChatWrites;
use App\Support\Emoji;
use App\Support\SessionChat;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class ToggleReaction implements TogglesReactions
{
    /**
     * Add the reaction of the member, or remove it when it exists (one of each emoji per member and item, #1204).
     * An item takes at most Emoji::MAX_PER_ITEM different emoji. Returns the new summary of the item.
     *
     * @throws BusinessException
     */
    final public function toggle(User $user, Post|Comment|ChatMessage $reactable, array $input): array
    {
        if ($reactable instanceof ChatMessage) {
            ChatWrites::assertThere($reactable);
        }
        $session = null;
        if ($reactable instanceof Comment) {
            CommentRefusals::assertMayReact($user, $reactable);
        } elseif ($reactable instanceof ChatMessage && $reactable->event !== null) {
            $session = SessionChat::assertWrites($user, $reactable->event, $reactable);
        }
        Gate::forUser($user)->authorize('react', $reactable);

        /** @var array{emoji: string} $validated */
        $validated = Validator::make($input, [
            // An emoji of the allow-list (resources/emoji/allowed.json), never free text
            'emoji' => ['required', 'string', 'max:64', static function (string $attribute, mixed $value, Closure $fail) {
                if (! Emoji::isAllowed($value)) {
                    $fail('Choose an emoji from the picker.');
                }
            }],
        ])->validate();
        $emoji = $validated['emoji'];

        if ($reactable instanceof ChatMessage) {
            ChatWrites::change($user, $reactable, $session, ChatMessageEvents::REACTIONS, static fn () => self::write($user, $reactable, $emoji));
        } else {
            self::write($user, $reactable, $emoji);
            event(SpaceContentChanged::forReactions($reactable));
        }

        return $reactable->load('reactions')->reactionSummary($user);
    }

    private static function write(User $user, Post|Comment|ChatMessage $reactable, string $emoji): void
    {
        $existing = $reactable->reactions()->where('user_id', $user->id)->where('emoji', $emoji)->first();

        if ($existing !== null) {
            $existing->delete();

            return;
        }
        $isNewEmoji = ! $reactable->reactions()->where('emoji', $emoji)->exists();
        if ($isNewEmoji && $reactable->reactions()->distinct()->count('emoji') >= Emoji::MAX_PER_ITEM) {
            throw new BusinessException('This item already has '.Emoji::MAX_PER_ITEM.' different reactions. Add yours to one of them.');
        }
        // Two quick clicks must not fail on the unique index
        $reactable->reactions()->firstOrCreate(
            ['user_id' => $user->id, 'emoji' => $emoji],
            ['community_id' => $reactable->community_id],
        );
    }
}
