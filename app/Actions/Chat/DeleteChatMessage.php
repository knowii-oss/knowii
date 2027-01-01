<?php

namespace App\Actions\Chat;

use App\Actions\Reports\ModerationDecisions;
use App\Actions\Reports\TeamRemovals;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\ChatMessageEvents;
use App\Support\ChatWrites;
use App\Support\RemovalReason;
use App\Support\SessionChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * The author, or a member who moderates the space, deletes a message (#1185). The message stays as a marker
 * ("This message was deleted"), so its thread keeps its place; its text, mentions, reactions and image usages go.
 *
 * The delete of the message of another person names the rule and makes a decided case, or decides the open report on it
 * (#1394, TeamRemovals): the author reads a statement.
 *
 * Nobody but its author deletes a direct message through its conversation. The team of the community removes one
 * reported direct message through its decision on the case only (#1394, ADR 0028 point 3 as amended by slice R2c of the
 * reports design): removeByDecision().
 */
class DeleteChatMessage implements DeletesChatMessages
{
    final public function delete(User $user, ChatMessage $message, array $input = []): void
    {
        ChatWrites::assertThere($message);
        if ($message->event !== null) {
            SessionChat::assertReads($user, $message->event, $message);
        }
        Gate::forUser($user)->authorize('delete', $message);
        // The author reads why (#1394). A deleted account has nobody to tell
        $authorId = $message->author_id;
        $reason = RemovalReason::forContent($input, $authorId !== null && $authorId !== $user->id);
        if ($reason === null || $authorId === null) {
            self::leaveMarker($message);

            return;
        }

        TeamRemovals::assertMayDecide($user, $message->community, KnowiiReportItemKind::ChatMessage, $authorId, $message->spaceOfPlace()?->id);
        TeamRemovals::remove(
            $user, $message->community, KnowiiReportItemKind::ChatMessage, $message, $reason, KnowiiModerationContentAction::Removed, false,
            static fn (ChatMessage $locked) => self::leaveMarker($locked),
        );
    }

    final public function removeByDecision(User $user, ChatMessage $message, ModerationCase $case): void
    {
        ModerationDecisions::assertRemoves($user, $case, $message);

        self::leaveMarker($message);
    }

    private static function leaveMarker(ChatMessage $message): void
    {
        DB::transaction(static function () use ($message): void {
            // The row of this attempt, held before the lines of the notifications (NotificationLines)
            $locked = ChatMessage::query()->whereKey($message->id)->lockForUpdate()->first()
                // Its space ended at the same moment, and took the message with it
                ?? throw new BusinessException(ChatWrites::GONE_MESSAGE);
            $locked->update(['body' => '', 'body_html' => '', 'deleted_at' => now()]);
            $locked->mentions()->delete();
            $locked->reactions()->delete();
            $locked->uploadUsages()->delete();

            if ($locked->parent_id !== null) {
                ChatWrites::countReplies($locked->parent_id);
            }

            // The message stays as a marker: its notifications go (#1474), the cascade does not cover a soft delete
            app(PrunesNotifications::class)->forChatMessage($message->id);
        }, TeamRemovals::ATTEMPTS);
        $message->refresh();

        Log::info('Chat message deleted', ['message' => $message->cuid]);
        ChatMessageEvents::dispatch(ChatMessageEvents::DELETED, $message);
    }
}
