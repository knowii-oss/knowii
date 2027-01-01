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
use App\Support\ContentFiles;
use App\Support\RemovalReason;
use App\Support\RightOfNow;
use App\Support\Rooms\RoomSessions;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Delete an event (#1513, ADR 0053): the host, and the moderators of the space who rank above the host. The database
 * deletes its answers, its comments, its replay, its upload usages and its notification rows by cascade; the film of the replay
 * goes at once (ContentFiles), and `uploads:prune` deletes the images that nothing else uses.
 *
 * The delete of the event of another host names the rule and makes a decided case, or decides the open report on it (#1394,
 * TeamRemovals), and its author reads a statement. A person of the team who deletes an event with an open case about another
 * person names the rule too, also when the event is theirs now or has no host: the delete decides that case. This removal,
 * and the removal by a decision on a report, take one step.
 *
 * Cancel it first (#1516, design 7.2 point 3, decision 17), for a delete that names no rule: a published event whose end is
 * not passed (an event that happens now too) and that a member who can read the space today answered Yes or Replay only is
 * refused.
 *
 * Every rule is read from the row of the event in a lock, as SetEventState does: a change of the host or of the state and
 * an answer that run at the same moment come before or after the delete, never in between.
 */
class DeleteEvent implements DeletesEvents
{
    public const string CANCEL_FIRST_MESSAGE = 'Cancel it first, so members are told.';

    final public function delete(User $user, Event $event, array $input = []): void
    {
        EventPublication::assertVisible($user, $event);
        $reason = self::reason($user, $event, $input);
        if ($reason === null) {
            DB::transaction(static function () use ($user, $event, $input): void {
                $now = RightOfNow::lockEvent($user, $event, 'delete');
                self::apply($user, $event, static function (Event $locked) use ($user, $now, $input): void {
                    self::reason(RightOfNow::person($user), $now, $input);
                    if (self::isExpected($locked)) {
                        throw new BusinessException(self::CANCEL_FIRST_MESSAGE);
                    }
                });
            }, TeamRemovals::ATTEMPTS);

            return;
        }

        TeamRemovals::remove(
            $user, $event->community, KnowiiReportItemKind::Event, $event, $reason, KnowiiModerationContentAction::Removed, false,
            static fn (Event $item, ModerationCase $case) => self::apply($user, $item, static function (Event $locked) use ($user, $input, $case): void {
                Gate::forUser(RightOfNow::person($user))->authorize('delete', $locked);
                // The rule is for another person: the host of this moment, or the author of the case that was open under the
                // lock. A case that another person of the team decided meanwhile leaves no rule to name for an own event
                RemovalReason::forContent($input, self::isAnotherPerson($user, $locked->host_id) || self::isAnotherPerson($user, $case->author_id));
            }),
        );
    }

    final public function removeByDecision(User $user, Event $event, ModerationCase $case): void
    {
        // On the locked row: the right to decide also reads the host of today
        self::apply($user, $event, static fn (Event $locked) => ModerationDecisions::assertRemoves($user, $case, $locked));
    }

    /**
     * The person who reads why this user deletes the event: the author of its open case, when the delete decides that case,
     * else its host, when that is another person. Null: the delete names no rule, because nobody reads it
     */
    public static function reader(User $user, Event $event): ?User
    {
        $case = TeamRemovals::openCaseDecidedByDelete($user, $event);
        if ($case !== null) {
            return $case->author;
        }

        return self::isAnotherPerson($user, $event->host_id) ? $event->host : null;
    }

    /**
     * The right to delete the event, and the rule that it breaks: a delete that another person reads needs one, any other
     * delete takes none (#1394)
     *
     * @param  array<mixed>  $input
     */
    private static function reason(User $user, Event $event, array $input): ?RemovalReason
    {
        Gate::forUser($user)->authorize('delete', $event);

        return RemovalReason::forContent($input, self::reader($user, $event) !== null);
    }

    private static function isAnotherPerson(User $user, ?int $id): bool
    {
        return $id !== null && $id !== $user->id;
    }

    /**
     * The broadcast leaves after the commit of the transaction around it: a decision that is refused sends nothing
     *
     * @param  Closure(Event): void  $assertMayDelete  Reads the rules of this delete from the locked row
     */
    private static function apply(User $user, Event $event, Closure $assertMayDelete): void
    {
        $broadcast = DB::transaction(static function () use ($event, $assertMayDelete): ?SpaceContentChanged {
            // Another delete at the same moment ends first: this one then finds nothing (404)
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $assertMayDelete($locked);
            // Built before the delete: it needs the space of the event. A draft sends nothing on the space channel
            $broadcast = $locked->isDraft() ? null : SpaceContentChanged::forEvent(SpaceContentChanged::EVENT_DELETED, $event);
            // Under the lock and before the row goes: a film that is written at this moment is in the list, or finds no event
            $files = ContentFiles::ofEvent($locked);
            RoomSessions::endWith(Event::query()->whereKey($locked->id));
            $locked->delete();
            $files->go();

            return $broadcast;
        }, TeamRemovals::ATTEMPTS);

        Log::info('Event deleted', ['event' => $event->cuid, 'by' => $user->cuid]);
        if ($broadcast !== null) {
            event($broadcast);
        }
    }

    /**
     * Whether members still expect the event: it is published, its end is now or later, and a member who can read the space
     * today answered Yes or Replay only. A No alone does not count, nor the answer of a member who lost the access. A delete
     * that names no rule (reader() is null) is then refused: the person cancels the event first.
     */
    public static function isExpected(Event $event): bool
    {
        return $event->state === KnowiiEventState::Published
            && ! $event->isPast()
            && $event->answers()->ofReaders()->whereIn('answer', [KnowiiEventAnswer::Yes->value, KnowiiEventAnswer::Replay->value])->exists();
    }
}
