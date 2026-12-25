<?php

namespace App\Actions\Reports;

use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use App\Support\RemovalReason;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The core of a decision on a moderation case (#1394), shared by the queue (DecideModerationCase) and by a direct removal
 * of an item under an open report (TeamRemovals): who may decide, and what the case keeps.
 */
final class ModerationDecisions
{
    /**
     * The delete of an item for a decision: the case is open, it is the case of this item, and the person may decide on it
     *
     * @throws AuthorizationException
     */
    public static function assertRemoves(User $user, ModerationCase $case, Post|Comment|ChatMessage|CommunityResource|Event $item): void
    {
        $itemId = match (true) {
            $item instanceof Post => $case->post_id,
            $item instanceof Comment => $case->comment_id,
            $item instanceof ChatMessage => $case->chat_message_id,
            $item instanceof CommunityResource => $case->community_resource_id,
            $item instanceof Event => $case->event_id,
        };
        // A resource and an event leave no marker
        $isMarker = match (true) {
            $item instanceof CommunityResource, $item instanceof Event => false,
            $item instanceof ChatMessage => $item->isDeleted() || $item->isNotice(),
            default => $item->isDeleted(),
        };
        if ($itemId !== $item->id || $isMarker || ! $case->isOpen() || ! Gate::forUser($user)->allows('decide', $case)) {
            throw new AuthorizationException('This item can only be removed through a decision on its open report');
        }
    }

    /**
     * Writes the decision on the case. The caller holds the lock of the row and checked the right of the person
     * (ModerationCasePolicy::decide). A "keep" has no reason. Every decision goes through here, so the author and the
     * reporters are told from here, after the commit (#1480).
     */
    public static function save(ModerationCase $locked, User $user, KnowiiModerationContentAction $action, bool $memberRemoved, ?RemovalReason $reason): void
    {
        $locked->forceFill([
            'status' => KnowiiModerationCaseStatus::Decided,
            'content_action' => $action,
            'member_removed' => $memberRemoved,
            'ground' => $reason?->ground,
            'note' => $reason?->note,
            'decided_by' => $user->id,
            'decided_at' => now(),
            'closed_at' => now(),
        ])->save();
        app(Notifies::class)->notifyModeration([$locked->id]);
    }
}
