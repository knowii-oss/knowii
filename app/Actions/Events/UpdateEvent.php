<?php

namespace App\Actions\Events;

use App\Constants;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiRoomEndReason;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Jobs\PruneUnviewableNotifications;
use App\Models\Event;
use App\Models\User;
use App\Rules\MaxMarkdownImages;
use App\Support\CommunityRoles;
use App\Support\EventReminders;
use App\Support\Markdown;
use App\Support\PlainText;
use App\Support\PlanGate;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSize;
use App\Support\Rooms\RoomSlots;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Change an event (#1513, ADR 0053): the owner, the admins and the host. Only the owner and the admins name another
 * member as the host (ADR 0053 point 5): a host who is neither keeps the event, and an admin gives the event of another
 * host away only with a rank above that host (EventPolicy::giveToAnotherHost, #1394). Every field of a create but the
 * state, each optional; the times are checked with the stored values of the fields that are absent. The slug stays.
 * `sequence` goes up when the start, the end, the meeting address or the place changes. The limit of places and "a replay will exist"
 * change here too (#1515): no answer is removed by a change. A live room (#1931) is another address: it moves `sequence` too.
 *
 * After the event (#1516): the notes. Notes that are not empty are accepted only when the event, after the change, is
 * published and its end is before now; an empty value (null or '') clears them at any time. They do not move `sequence`.
 * The replay has its own actions (#1936, SaveReplay and RemoveReplay). An event that was over and moves to a later time after its
 * replay was told is a new session (ADR 0080, point 11): its new replay tells its members, once.
 *
 * The members who answered Yes or Replay only are told (#1482, ADR 0080) when a published event that is not over moves
 * or gets another place or meeting address. A new start opens the reminders again. Another title, description, limit or
 * cover tells nobody.
 */
class UpdateEvent implements UpdatesEvents
{
    private const array SEQUENCE_FIELDS = ['starts_at', 'ends_at', 'meeting_url', 'has_room', 'place'];

    public const string HOST_RANK_MESSAGE = 'Only the host or a person with a higher role than the host gives this event to another host';

    public const string NOTES_TOO_EARLY_MESSAGE = 'Add the notes once the event is published and over.';

    public const string NOT_HAPPENED_MESSAGE = 'This event did not happen yet. Cancel it instead.';

    public const string MOVE_WITH_REPLAY_MESSAGE = 'Remove the replay and the notes before you move this event to a later time.';

    final public function update(User $user, Event $event, array $input): Event
    {
        Log::info('Processing request to update an event', ['event' => $event->cuid]);

        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('update', $event);

        PlainText::clean($input, ['title', 'place', 'cover_alt']);
        /** @var array{title?: string, body?: string|null, starts_at?: string, ends_at?: string, time_zone?: string, meeting_url?: string|null, has_room?: bool|int|string, place?: string|null, location_visibility?: string, cover_upload_cuid?: string|null, cover_alt?: string|null, capacity?: int|string|null, replay_expected?: bool|int|string, host_cuid?: string, notes?: string|null} $validated */
        $validated = Validator::make($input, [
            ...CreateEvent::rules(false),
            'host_cuid' => ['sometimes', 'string'],
            // After the event (#1516): not in the rules of a create, so a create and a duplicate ignore it
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_EVENT_NOTES, new MaxMarkdownImages],
        ])->validate();
        if ($validated === []) {
            return $event;
        }

        $community = $event->community;
        $newEndsAt = null;
        $changes = [];
        if (isset($validated['title'])) {
            $changes['title'] = trim($validated['title']);
        }
        if (array_key_exists('body', $validated)) {
            $body = (string) $validated['body'];
            $changes['body'] = $body;
            $changes['body_html'] = $body === '' ? '' : Markdown::render($body);
        }
        if (isset($validated['starts_at']) || isset($validated['ends_at']) || isset($validated['time_zone'])) {
            $times = CreateEvent::times($user, $community, $validated, $event);
            $changes['starts_at'] = $times['starts_at'];
            $changes['ends_at'] = $times['ends_at'];
            $newEndsAt = $times['ends_at'];
            $changes['time_zone'] = $times['time_zone'];
        }
        foreach (['meeting_url', 'place', 'cover_alt'] as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = CreateEvent::blankToNull($validated[$field]);
            }
        }
        // A live room or a meeting address (#1931): the one that comes takes the place of the other
        $hasRoom = CreateEvent::hasRoom($validated);
        if ($hasRoom !== null) {
            $changes['has_room'] = $hasRoom;
            if ($hasRoom) {
                $changes['meeting_url'] = null;
            }
        }
        if (isset($validated['location_visibility'])) {
            $changes['location_visibility'] = KnowiiEventLocationVisibility::from($validated['location_visibility']);
        }
        // A limit under the number of Yes answers is accepted: nobody is removed, and no new Yes passes
        if (array_key_exists('capacity', $validated)) {
            $changes['capacity'] = CreateEvent::capacity($validated['capacity']);
        }
        // Without a replay, the "Replay only" answers stay: their members choose again when they want
        if (array_key_exists('replay_expected', $validated)) {
            $changes['replay_expected'] = filter_var($validated['replay_expected'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('cover_upload_cuid', $validated)) {
            $changes['cover_upload_id'] = CreateEvent::coverId($community, $validated['cover_upload_cuid']);
        }
        // Another host (ADR 0053 point 5). The host of today is no change
        if (isset($validated['host_cuid'])) {
            if ($validated['host_cuid'] !== $event->host?->cuid) {
                self::assertMayGive($user, $event);
            }
            $changes['host_id'] = CreateEvent::host($event->space, $validated['host_cuid'])->id;
        }
        // The notes (#1516): an empty value clears; any other value needs a published event that ended. The check reads the
        // locked row (below)
        if (array_key_exists('notes', $validated)) {
            $notes = (string) $validated['notes'];
            $changes['notes'] = trim($notes) === '' ? '' : $notes;
            // Raw HTML escaped (ADR 0013), as the description: a mention is a link and tells nobody
            $changes['notes_html'] = $changes['notes'] === '' ? '' : Markdown::render($changes['notes']);
        }

        // The new notes, for the rules that read the locked row. Null: the request does not send them
        $notes = $changes['notes'] ?? null;

        // A live room, or a new time, can need the plan of the community (#1910). The fields of the request say it, and never the event that
        // was read before the lock: another request can have taken its room away meanwhile
        $mayNeedPlan = ($changes['has_room'] ?? false) === true || $newEndsAt !== null;

        // 3 attempts with this lock: the end of an account locks the same rows in another order, and the database then stops one of the
        // two. The lock of the event reads all its fields again. Without it, a second attempt would find nothing left to save
        [$change, $startMoved, $formerHostId, $isNewSession] = DB::transaction(function () use ($user, $event, $community, $changes, $newEndsAt, $notes, $mayNeedPlan): array {
            $isNewSession = false;
            // The community first, as its deletion and the end of its plan do
            $gate = $mayNeedPlan ? PlanGate::lockForPlan($community) : null;
            // A change of the limit waits for the answers that are being written, and they wait for it (#1515): the lock
            // of the row of the event, as in AnswerEvent. The times, the notes (#1516) and the replay (#1936) are decided
            // from the locked row: a change of state that runs at the same moment comes before or after, never between.
            // A change of the time, the meeting address or the place takes the lock too (#1482): the reminder guards and
            // the lines of the members are decided from the row as it is now, and the model takes its values, so that a
            // guard that the reminders command claimed after the load is opened again by a move.
            // A change of the host takes the lock too (#1394): the right to give the event away is the right on its host
            // of now. Who may join a live room takes the lock too (#1932): the Yes answers of now need their places
            if (array_intersect(['capacity', 'notes', 'host_id', 'location_visibility', ...self::SEQUENCE_FIELDS], array_keys($changes)) !== []) {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                if (array_key_exists('host_id', $changes) && $changes['host_id'] !== $locked->host_id) {
                    self::assertMayGive($user, $locked);
                }
                self::assertAfterTheEvent($locked, $newEndsAt, $notes);
                $event->setRawAttributes($locked->getAttributes(), true);
                // "There is no replay" was said of an event that was over
                if ($newEndsAt?->isPast() === false) {
                    $locked->replay()->where('state', KnowiiReplayState::None)->delete();
                    $event->unsetRelation('replay');
                    $isNewSession = $event->replay_notified_at !== null;
                    $event->replay_notified_at = null;
                }
            }
            $formerHostId = $event->host_id;
            $hadRoom = $event->has_room;
            $slotBefore = RoomSlots::of($event);
            $wasOver = $event->isPast();
            $event->fill($changes);
            // An event that gets a room, or a place in the calendar of the rooms that it did not have: one that is over and moves to a
            // new day. Its old place lasts some minutes longer than the event, and a later end for a session that still runs is no new
            // day. Every other change of an event with a room goes on without a question
            $isNewDay = RoomSlots::of($event) !== null && ($slotBefore === null || ($wasOver && $event->isDirty('starts_at')));
            if (($event->has_room && ! $hadRoom) || $isNewDay) {
                $gate?->room($user);
            }
            self::assertRoomHolds($event);
            if ($event->isDirty(self::SEQUENCE_FIELDS)) {
                $event->sequence++;
            }
            // What the members who answered are told (#1482): a new time first, else a new place or meeting address
            $change = match (true) {
                $event->isDirty(['starts_at', 'ends_at']) => KnowiiEventChange::Moved,
                $event->isDirty(['meeting_url', 'has_room', 'place']) => KnowiiEventChange::Details,
                default => null,
            };
            // A new start opens both reminders again, and skips the ones whose new time passed
            $startMoved = $event->isDirty('starts_at');
            if ($startMoved) {
                EventReminders::arm($event, true);
            }
            $syncUploads = $event->isDirty(['body', 'notes', 'cover_upload_id']);
            // A live room (#1931): who may join is another list now, or there is no room any more
            $losesRoom = $event->isDirty('has_room') && ! $event->has_room;
            $changesWhoJoins = $event->isDirty(['location_visibility', 'host_id']);
            $event->save();
            if ($losesRoom) {
                RoomSessions::endOf($event, KnowiiRoomEndReason::Event);
            } elseif ($changesWhoJoins) {
                RoomPlaces::checkOf($event);
            }

            if ($syncUploads) {
                $event->syncUploads();
            }
            // Another time, or "Room" on a published event (#1932). The last step of the transaction: a refusal takes the change back
            RoomSlots::book($event, $slotBefore);

            return [$change, $startMoved, $formerHostId, $isNewSession];
        }, $mayNeedPlan ? 3 : 1);

        Log::info('Event updated', ['event' => $event->cuid, 'fields' => array_keys($validated)]);
        // A draft sends nothing on the space channel
        EventPublication::broadcast(SpaceContentChanged::EVENT_UPDATED, $event, $user);
        // Another host (#1516): the rows "commented on your event" of the former host go; the new host gets the next ones
        if ($formerHostId !== null && $formerHostId !== $event->host_id) {
            app(PrunesNotifications::class)->forFormerHost($event, $formerHostId);
        }
        // A person decides on the reports about an event only with a rank above its host of today (#1480)
        if ($formerHostId !== $event->host_id) {
            PruneUnviewableNotifications::dispatch($event->community);
        }
        if ($isNewSession) {
            app(PrunesNotifications::class)->forEventReplay($event);
        }
        self::tellAnswers($user, $event, $change, $startMoved);

        return $event;
    }

    /**
     * @throws ValidationException
     */
    private static function assertMayGive(User $user, Event $event): void
    {
        if (! Gate::forUser($user)->allows('giveToAnotherHost', $event)) {
            throw ValidationException::withMessages(['host_cuid' => CommunityRoles::isOwnerOrAdmin($user, $event->community)
                ? self::HOST_RANK_MESSAGE
                : CreateEvent::HOST_MANAGERS_ONLY_MESSAGE]);
        }
    }

    /**
     * The size of the live room (#1932), for the fields that change now: another field never fails for it
     *
     * @throws BusinessException
     * @throws ValidationException
     */
    private static function assertRoomHolds(Event $event): void
    {
        if (! RoomSessions::isInRoom($event)) {
            return;
        }
        if ($event->isDirty(['capacity', 'has_room'])) {
            RoomSize::assertFits($event->capacity);
        }
        if ($event->isDirty(['location_visibility', 'has_room']) && ! $event->isPast()) {
            // The answers of now, and not what a read loaded before the lock
            $event->forgetAnswers();
            RoomSize::assertHoldsAnswers($event);
        }
    }

    /**
     * The lines of the members who answered (#1482, ADR 0080): a change of a published event that is not over (kind 26,
     * at once). A new start takes the reminders of the old start away
     */
    private static function tellAnswers(User $user, Event $event, ?KnowiiEventChange $change, bool $startMoved): void
    {
        if ($startMoved) {
            app(PrunesNotifications::class)->forEventReminders($event);
        }
        if ($change !== null && $event->state === KnowiiEventState::Published && ! $event->isPast()) {
            app(Notifies::class)->notifyAnswers($event, KnowiiEventNotice::Changed, $user->id, $change);
        }
    }

    /**
     * The rules of #1516, from the locked row and the values after the change:
     *
     * 1. A published event that did not start cannot get an end in the past: it did not happen (422). One that started
     *    may end earlier than planned.
     * 2. An event that is over and has a replay, published or not, or keeps notes cannot be moved so that it is not over any
     *    more (422), in every state.
     * 3. Notes that are not empty need a published event that is over (a field error).
     *
     * @param  ?string  $notes  The notes that the request sends, else null
     *
     * @throws BusinessException
     * @throws ValidationException
     */
    private static function assertAfterTheEvent(Event $locked, ?CarbonImmutable $newEndsAt, ?string $notes): void
    {
        $published = $locked->state === KnowiiEventState::Published;
        $over = ($newEndsAt ?? $locked->ends_at)->isPast();

        if ($newEndsAt !== null) {
            if ($published && $locked->starts_at->isFuture() && $over) {
                throw new BusinessException(self::NOT_HAPPENED_MESSAGE);
            }
            // In every state: a cancelled event moved to a later time and published again would hold a replay before it
            // happens
            if ($locked->isPast() && ! $over && ($locked->replay?->source !== null || ($notes ?? $locked->notes) !== '')) {
                throw new BusinessException(self::MOVE_WITH_REPLAY_MESSAGE);
            }
        }

        if ($notes !== null && $notes !== '' && ! ($published && $over)) {
            throw ValidationException::withMessages(['notes' => self::NOTES_TOO_EARLY_MESSAGE]);
        }
    }
}
