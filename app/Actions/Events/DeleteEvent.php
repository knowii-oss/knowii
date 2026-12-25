<?php

namespace App\Actions\Events;

use App\Actions\Reports\ModerationDecisions;
use App\Actions\Reports\TeamRemovals;
use App\Contracts\Events\DeletesEvents;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\RemovalReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Delete an event (#1513, ADR 0053): the host, and the moderators of the space who rank above the host. The database
 * deletes its answers, its comments, its upload usages and its notification rows by cascade; `uploads:prune` deletes the
 * images that nothing else uses.
 *
 * The delete of the event of another host names the rule and makes a decided case, or decides the open report on it (#1394,
 * TeamRemovals): the host reads a statement. An event without a host has nobody to tell.
 *
 * Cancel it first (#1516, design 7.2 point 3, decision 17): a published event whose end is not passed (an event that
 * happens now too) and that a member who can read the space today answered Yes or Replay only is refused, so that the
 * members are told by the cancel. The rule is read from the row of the event in a lock, as SetEventState does: a change
 * of state or an answer that runs at the same moment comes before or after it, never in between.
 */
class DeleteEvent implements DeletesEvents
{
    public const string CANCEL_FIRST_MESSAGE = 'Cancel it first, so members are told.';

    final public function delete(User $user, Event $event, array $input = []): void
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('delete', $event);
        // The host reads why (#1394)
        $reason = RemovalReason::forContent($input, $event->host_id !== null && $event->host_id !== $user->id);
        if ($reason === null) {
            self::apply($user, $event);

            return;
        }

        TeamRemovals::remove(
            $user, $event->community, KnowiiReportItemKind::Event, $event, $reason, KnowiiModerationContentAction::Removed, false,
            static fn (Event $locked) => self::apply($user, $locked),
        );
    }

    final public function removeByDecision(User $user, Event $event, ModerationCase $case): void
    {
        ModerationDecisions::assertRemoves($user, $case, $event);

        self::apply($user, $event);
    }

    /**
     * The broadcast leaves after the commit of the transaction around it: a decision that is refused sends nothing
     */
    private static function apply(User $user, Event $event): void
    {
        $broadcast = DB::transaction(static function () use ($event): ?SpaceContentChanged {
            // Another delete at the same moment ends first: this one then finds nothing (404)
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (self::mustCancelFirst($locked)) {
                throw new BusinessException(self::CANCEL_FIRST_MESSAGE);
            }
            // Built before the delete: it needs the space of the event. A draft sends nothing on the space channel
            $broadcast = $locked->isDraft() ? null : SpaceContentChanged::forEvent(SpaceContentChanged::EVENT_DELETED, $event);
            $locked->delete();

            return $broadcast;
        }, TeamRemovals::ATTEMPTS);

        Log::info('Event deleted', ['event' => $event->cuid, 'by' => $user->cuid]);
        if ($broadcast !== null) {
            event($broadcast);
        }
    }

    /**
     * Whether a delete of the event is refused: published, its end now or later, and a Yes or a Replay only answer of a
     * member who can read the space today. A No alone does not block it, nor the answer of a member who lost the access.
     */
    public static function mustCancelFirst(Event $event): bool
    {
        return $event->state === KnowiiEventState::Published
            && ! $event->isPast()
            && $event->answers()->ofReaders()->whereIn('answer', [KnowiiEventAnswer::Yes->value, KnowiiEventAnswer::Replay->value])->exists();
    }
}
