<?php

namespace App\Actions\Notifications;

use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceType;
use App\Events\Notifications\NotificationsChanged;
use App\Models\Community;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\EventReminders;
use App\Support\NotificationAccess;
use App\Support\SpaceNotificationLevels;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

/**
 * Who is told about an event that they answered, and how many at a time (#1482, ADR 0080, events design 8.2 to 8.5).
 * Notify holds the entry points; this class answers for one chunk of the answers of the event:
 *
 * - `event_changed` (level 1): Yes and Replay only, when the event moved, was cancelled or is back on; a new place or
 *   meeting address only for the members who see them. One row per member and event: a new change updates it ("New"
 *   again, also when it was read, and its age for the retention starts again).
 * - `event_reminder_24h`, `event_reminder_1h` (level 1): Yes.
 * - `event_replay` (level 1) for Replay only, `event_replay_yes` (level 2) for Yes.
 *
 * Never No, never a member without an answer, never the person who made the change, never an answer that does not count
 * (a member who left, or who cannot read the space: `EventAnswer::scopeOfReaders`), never a member who muted the space.
 * A block of the host does not stop these lines: they are about the own answer of the member and never name the host
 * (events design 7.7); they have no author (`actor_id` is null). Each chunk locks the row of the event and reads it again
 * first: a line is written only while its moment is still true. A chunk reads at most `$size` answers and runs a fixed
 * number of queries.
 */
final class EventAnswerFanOut
{
    /**
     * Whether the moment is still true when the job runs: the change is the current state of the event, the reminder is
     * due for the same start, the replay is published
     */
    final public function stillTrue(Event $event, KnowiiEventNotice $notice, ?KnowiiEventChange $change, string $startsAt): bool
    {
        if ($event->space->type !== KnowiiSpaceType::Events) {
            return false;
        }

        return match ($notice) {
            // An event that is over is not news any more
            KnowiiEventNotice::Changed => $change !== null && ! $event->isPast() && $event->state === ($change === KnowiiEventChange::Cancelled ? KnowiiEventState::Cancelled : KnowiiEventState::Published),
            KnowiiEventNotice::Reminder24h, KnowiiEventNotice::Reminder1h => $event->starts_at->equalTo(CarbonImmutable::parse($startsAt)) && EventReminders::isDue($event, $notice),
            KnowiiEventNotice::Replay => $event->state === KnowiiEventState::Published && $event->hasPublishedReplay(),
        };
    }

    /**
     * Tell one chunk of the members who answered.
     *
     * @param  int  $after  the id of the last member of the chunk before
     * @return ?int The cursor of the next chunk, or null when this was the last one
     */
    final public function chunk(Event $event, KnowiiEventNotice $notice, ?KnowiiEventChange $change, ?int $actorId, string $startsAt, int $after, int $size): ?int
    {
        // The check, the read of the answers and the write wait for the lock of the row of the event, which every change of
        // the event and every answer takes (UpdateEvent, SetEventState, AnswerEvent): a change that runs at the same
        // moment comes before the chunk (the chunk sees it) or after its commit (its prune sees the rows)
        return DB::transaction(fn (): ?int => $this->lockedChunk($event->id, $notice, $change, $actorId, $startsAt, $after, $size));
    }

    private function lockedChunk(int $eventId, KnowiiEventNotice $notice, ?KnowiiEventChange $change, ?int $actorId, string $startsAt, int $after, int $size): ?int
    {
        // The community first, as its deletion does: an insert takes this lock too, and after the row of the event it would
        // wait for a deletion that waits for the event
        Community::query()->whereKey(Event::query()->whereKey($eventId)->select('community_id'))->lock('for key share')->first(['id']);
        // The event as it is now: the moment may have changed since it was queued
        $event = Event::query()->with(['space', 'community'])->whereKey($eventId)->lockForUpdate()->first();
        if ($event === null || ! $this->stillTrue($event, $notice, $change, $startsAt)) {
            // A replay that was taken back or removed before anyone was told (#1936): the next publication tells the members
            if ($event !== null && $notice === KnowiiEventNotice::Replay && $after === 0) {
                Event::query()->whereKey($event->id)->toBase()->update(['replay_notified_at' => null]);
            }

            return null;
        }

        $answers = EventAnswer::query()
            ->where('event_id', $event->id)
            ->whereIn('answer', $notice->answers())
            ->ofReaders()
            ->where('user_id', '>', $after)
            ->orderBy('user_id')
            ->limit($size)
            ->get(['user_id', 'answer']);
        if ($answers->isEmpty()) {
            return null;
        }
        $next = $answers->count() >= $size ? $answers->last()->user_id : null;

        /** @var array<int, KnowiiEventAnswer> $byUser */
        $byUser = [];
        foreach ($answers as $answer) {
            if ($answer->user_id !== $actorId && $answer->answer !== null) {
                $byUser[$answer->user_id] = $answer->answer;
            }
        }
        $space = $event->space;
        $community = $event->community;
        foreach (SpaceNotificationLevels::mutedAmong($space, null, array_keys($byUser)) as $mutedId) {
            unset($byUser[$mutedId]);
        }

        if ($byUser !== []) {
            $users = User::query()->with(['communities', 'accessGroups'])->whereIn('id', array_keys($byUser))->get();
            $recipients = NotificationAccess::viewers($users, $community, $space)->keyBy('id');
            // A new place or meeting address is for the members who see them (events design 3.7): with `going`, the Yes
            // answers, the host, the owner and the admins (EventPolicy::viewLocation)
            if ($notice === KnowiiEventNotice::Changed && $change === KnowiiEventChange::Details && $event->location_visibility === KnowiiEventLocationVisibility::Going) {
                $recipients = CommunityRoles::withKnownAdmins($community, array_keys($byUser), static fn (): Collection => $recipients->filter(
                    static fn (User $user): bool => $byUser[$user->id] === KnowiiEventAnswer::Yes || $user->id === $event->host_id || CommunityRoles::isOwnerOrAdmin($user, $community),
                ));
            }
            $this->write($event, $notice, $change, $recipients, $byUser);
        }

        return $next;
    }

    /**
     * One insert for the new rows. For a change, one update for the rows that exist (the line says "New" again with the
     * last change); a reminder or a replay row that exists is a retry and stays as it is.
     *
     * @param  Collection<int, User>  $recipients  by user id
     * @param  array<int, KnowiiEventAnswer>  $answers  by user id
     */
    private function write(Event $event, KnowiiEventNotice $notice, ?KnowiiEventChange $change, Collection $recipients, array $answers): void
    {
        if ($recipients->isEmpty()) {
            return;
        }

        $kinds = [];
        foreach ($recipients as $user) {
            $kind = $notice->kindFor($answers[$user->id]);
            if ($kind !== null) {
                $kinds[$user->id] = $kind;
            }
        }
        $kindValues = array_values(array_unique(array_map(static fn (KnowiiNotificationKind $kind): string => $kind->value, $kinds)));

        $existing = Notification::query()
            ->where('event_id', $event->id)
            ->whereIn('kind', $kindValues)
            ->whereIn('user_id', array_keys($kinds))
            ->get(['id', 'cuid', 'user_id', 'kind', 'read_at'])
            ->keyBy('user_id');

        $now = now();
        $changed = new Collection;
        if ($notice === KnowiiEventNotice::Changed && $existing->isNotEmpty()) {
            // The row is the line of the last change: its age for the retention starts again, read or not
            Notification::query()->whereIn('id', $existing->modelKeys())->toBase()->update([
                'event_change' => $change?->value,
                'seen_at' => null,
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $changed = $existing;
        }

        $fresh = array_diff_key($kinds, $existing->all());
        if ($fresh !== []) {
            // Only the accounts that still exist, locked until the commit as the insert does: an account that is deleted at
            // the same moment gets no row, and the other members get theirs
            $fresh = array_intersect_key($fresh, User::query()->whereKey(array_keys($fresh))->orderBy('id')->lock('for key share')->pluck('id', 'id')->all());
        }
        if ($fresh !== []) {
            $rows = [];
            foreach ($fresh as $userId => $kind) {
                $rows[] = [
                    'cuid' => (new Cuid2(24))->toString(),
                    'user_id' => $userId,
                    'community_id' => $event->community_id,
                    'space_id' => $event->space_id,
                    'kind' => $kind->value,
                    'actor_id' => null,
                    'post_id' => null,
                    'comment_id' => null,
                    'chat_message_id' => null,
                    'page_id' => null,
                    'event_id' => $event->id,
                    'event_change' => $notice === KnowiiEventNotice::Changed ? $change?->value : null,
                    'dedupe_key' => $kind->value.':event:'.$event->id,
                    'seen_at' => null,
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            // The unique index of the event rows makes a retry, or a second job for the same rows, harmless
            Notification::query()->insertOrIgnore($rows);
            $changed = $changed->merge(Notification::query()
                ->where('event_id', $event->id)
                ->whereIn('kind', $kindValues)
                ->whereIn('user_id', array_keys($fresh))
                ->get(['id', 'cuid', 'user_id']));
        }

        foreach ($changed as $row) {
            $user = $recipients->get($row->user_id);
            if ($user !== null) {
                NotificationsChanged::dispatch($user->cuid, $event->community->cuid, $row->cuid);
            }
        }
    }
}
