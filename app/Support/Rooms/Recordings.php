<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Enums\KnowiiRecordingEnd;
use App\Enums\KnowiiRecordingState;
use App\Exceptions\BusinessException;
use App\Exceptions\MediaServerException;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRejectedException;
use App\Exceptions\RecordingException;
use App\Exceptions\RoomChangedException;
use App\Exceptions\RoomRefusedException;
use App\Jobs\AdvanceRecording;
use App\Jobs\CheckRecordingParts;
use App\Models\Community;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Features;
use App\Support\Films\MediaDisk;
use App\Support\PlanGate;
use App\Support\RightOfNow;
use App\Support\StorageUse;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Visus\Cuid2\Cuid2;

/**
 * The recordings of the live rooms (#1939, ADR 0094, 0095 and 0101): the one owner of a recording and of its mark. The recorder stores,
 * RoomAnswers knows who said yes, and RecorderList tells the recorder.
 *
 * The order of a start: the row, the countdown on every screen, start(), the first list, the mark on every screen, and only then
 * store(). Each start is a new row with a new name: the recorder never begins a name again. store() names the number of the first list,
 * which was taken after start() had answered: without that number there is no store().
 *
 * The order of an end: the row is `stopping`, the recorder says that it stopped, the mark goes, and only then the row is over. While
 * nobody can say it, the mark stays. There are two ways to stop: the recorder itself, and out of the room through the media server.
 *
 * Every step can run twice, in a request, in a job and in `rooms:settle`. The rows change with a condition, and only one run at a time
 * makes a step. A no never waits for that: it only sends a list.
 */
final class Recordings
{
    /**
     * WARNING: aligned with COUNTDOWN_SECONDS (room-recording.ts)
     */
    public const int COUNTDOWN_SECONDS = 5;

    /**
     * A recording that has not begun after this time does not begin any more
     */
    public const int BEGINS_WITHIN_SECONDS = 15;

    /**
     * Without a person who can run the room, a recording stops after this time
     */
    public const int WITHOUT_HOST_SECONDS = 60;

    /**
     * How long a no waits for the recorder, before our server takes it out of the room: the pauses, and the end of the last try
     */
    private const int TRIES_FOR_SECONDS = 3;

    /**
     * How often a yes gets a new list, when newer ones overtake it
     */
    private const int YES_TRIES = 3;

    private const array TRY_AGAIN_MS = [0, 250, 750, 1000];

    /**
     * Longer than the calls of one step
     */
    private const int LOCK_SECONDS = 60;

    private const int LOCK_WAIT_SECONDS = 3;

    public const string DID_NOT_START_MESSAGE = 'The recording did not start. The session goes on.';

    public const string STILL_ENDING_MESSAGE = 'The recording before is not over yet. Try again in a moment.';

    public const string NOT_NOW_MESSAGE = 'Nothing can be recorded at this moment. Try again in some minutes.';

    public const string NO_SPACE_MESSAGE = 'The server has too little space to record now.';

    public const string NO_RECORDER_MESSAGE = 'The recorder does not work at the moment, so this session cannot be recorded. We ask it again each minute.';

    /**
     * What the recorder said last, when it cannot record (`askRecorder`)
     */
    private const string RECORDER_KEY = 'rooms:recorder-cannot';

    public const string STORAGE_FULL_MESSAGE = 'Your storage is full. This session cannot be recorded. Free some space first.';

    /**
     * Whether this instance records its live rooms. Without it, nothing of a room is different
     */
    public static function exist(): bool
    {
        return Features::exists(KnowiiFeature::Recordings);
    }

    public static function activeOf(RoomSession $session): ?Recording
    {
        return Recording::query()->active()->where('room_session_id', $session->id)->first();
    }

    /**
     * The last recording of the session, also one that is over
     */
    public static function lastOf(RoomSession $session): ?Recording
    {
        return Recording::query()->where('room_session_id', $session->id)->orderByDesc('id')->first();
    }

    /**
     * Whether the people are asked at the door: a recording runs or begins, or the event says that there will be a replay of it, and the
     * team did not say "Not this time"
     */
    public static function asksAtTheDoor(Event $event, ?RoomSession $session): bool
    {
        return self::exist() && ((self::isPlanned($event) && $session?->recording_skipped_at === null) || ($session !== null && self::activeOf($session) !== null));
    }

    public static function isPlanned(Event $event): bool
    {
        return self::exist() && $event->replay_expected && RoomSessions::isInRoom($event) && Features::allows($event->community, KnowiiFeature::Recordings);
    }

    /**
     * Why nobody can record this event now, in the words for a person who runs the room. Null: they can. The recorder is not asked here:
     * what it said last counts
     *
     * @return array{message: string, plan_url?: string}|null
     */
    public static function refusal(Event $event, User $reader): ?array
    {
        $recorder = Cache::get(self::RECORDER_KEY);

        return PlanGate::cannotRecord($event->community, $reader)
            ?? (StorageUse::isFull($event->community) ? ['message' => self::STORAGE_FULL_MESSAGE] : null)
            ?? (is_string($recorder) ? ['message' => $recorder] : null);
    }

    /**
     * Whether a recording of this session began to store
     */
    public static function began(RoomSession $session): bool
    {
        return Recording::query()->where('room_session_id', $session->id)->whereNotNull('started_at')->exists();
    }

    /**
     * Whether the files of an earlier session of the event are there: a test before the start, or the part before a break. The film is of all
     */
    public static function beganBefore(Event $event, ?RoomSession $session): bool
    {
        return $event->recordingsWithSomething()->whereNull('parts_deleted_at')
            ->when($session, static fn (Builder $recordings, RoomSession $now): Builder => $recordings->where('room_session_id', '!=', $now->id))->exists();
    }

    /**
     * "Not this time": the team does not record this session, and everybody in the room reads it. Nothing happens while a recording runs, and
     * the next "Record" takes it back
     *
     * @throws BusinessException|AuthorizationException|ModelNotFoundException<Community>|ModelNotFoundException<Event>
     */
    public static function skip(User $user, Event $event): void
    {
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(RoomPlaces::NOT_OPEN_MESSAGE);
        $isNew = DB::transaction(static function () use ($user, $event, $session): bool {
            // The right of now (RightOfNow). The row of the event is shared: "Record" holds the session, and its new row needs this one
            $community = RightOfNow::hold($event->community);
            $now = Event::query()->whereKey($event->id)->lock('for share')->firstOrFail()->setRelation('community', $community);
            RoomRights::assertRuns(RightOfNow::person($user), $now);
            // The lock of "Record": of two people who press at the same moment, the second one reads what the first one did
            $open = RoomSession::query()->open()->whereKey($session->id)->lockForUpdate()->first();

            return $open !== null && $open->recording_skipped_at === null && self::activeOf($open) === null && $open->update(['recording_skipped_at' => now()]);
        });
        if ($isNew) {
            self::showSkipped($session);
        }
    }

    /**
     * The pages ask our server when this text changes. Without it, they ask within a minute. "Record" of another person waits until the media
     * server has it, so the mark of a recording always comes after it
     */
    private static function showSkipped(RoomSession $session): void
    {
        DB::transaction(static function () use ($session): void {
            $open = RoomSession::query()->open()->whereKey($session->id)->whereNotNull('recording_skipped_at')->lockForUpdate()->first();
            if ($open !== null) {
                rescue(static fn () => app(MediaServer::class)->markRoom($open->room_name, self::SKIPPED_MARK), report: false);
            }
        });
    }

    /**
     * Whether somebody who is there may be recorded: "Nobody is in the recording." otherwise
     *
     * @param  list<MediaPerson>  $people
     */
    public static function holdsSomebody(RoomSession $session, array $people): bool
    {
        $answers = RoomAnswers::ofAll($session, MediaPerson::counted($people));

        return array_any($people, static fn (MediaPerson $person): bool => $person->place !== '' && ($answers[$person->identity] ?? null)?->for($person->place)?->mayBeRecorded() === true);
    }

    /**
     * Start to record the open session of the event. The caller asked for the right to run the room
     *
     * @return array{Recording, bool} The recording, and whether it is new: two people who press "Record" get the same one
     *
     * @throws BusinessException It cannot be recorded now
     * @throws RecordingException It did not start
     * @throws LockTimeoutException
     */
    public static function start(User $user, Event $event): array
    {
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(RoomPlaces::NOT_OPEN_MESSAGE);
        $active = self::activeOf($session);
        if ($active !== null) {
            return self::same($active);
        }
        throw_if(StorageUse::isFull($event->community), new BusinessException(self::STORAGE_FULL_MESSAGE));
        self::assertRecorder();

        $recording = DB::transaction(static function () use ($user, $event, $session): Recording {
            // A new recording only: the one that runs goes on, also when the plan ends
            $gate = PlanGate::lockForPlan($event->community);
            $gate->recording($user);
            // The event before its session, as the small groups do. Two people at the same moment, and the end of the session, wait for this lock
            Event::query()->whereKey($event->id)->lock('for key share')->first(['id']);
            $open = RoomSession::query()->open()->whereKey($session->id)->lockForUpdate()->first() ?? throw new RoomRefusedException(RoomPlaces::NOT_OPEN_MESSAGE);
            throw_if(RoomRounds::openOf($open) !== null, new RoomChangedException(self::NOT_NOW_MESSAGE));

            $active = self::activeOf($open);
            if ($active !== null) {
                return $active;
            }
            $open->update(['recording_skipped_at' => null]);

            return Recording::query()->create([
                'community_id' => $open->community_id,
                'event_id' => $open->event_id,
                'room_session_id' => $open->id,
                'room_name' => $open->room_name,
                'state' => KnowiiRecordingState::Starting,
                'started_by_id' => $user->id,
            ]);
        });
        if (! $recording->wasRecentlyCreated) {
            return self::same($recording);
        }
        self::enter($recording, $session);

        return [$recording, true];
    }

    /**
     * Stop the recording of a session, for a person who runs the room or for a rule. The mark goes when the recorder has stopped
     */
    public static function stop(RoomSession $session, KnowiiRecordingEnd $reason): ?Recording
    {
        $recording = self::activeOf($session);
        if ($recording === null) {
            return null;
        }
        self::mark($recording, $reason);
        self::advance($recording);

        return $recording->refresh();
    }

    /**
     * Small groups open, in the transaction of the caller, which stops the recorder after its commit
     */
    public static function stopForGroups(RoomSession $session): void
    {
        $recording = self::activeOf($session);
        if ($recording !== null) {
            self::mark($recording, KnowiiRecordingEnd::Groups);
        }
    }

    /**
     * The session ends, in the transaction of the caller: its recording has to stop. The job that ends the room stops the recorder first
     */
    public static function endWith(RoomSession $session): void
    {
        $recording = self::activeOf($session);
        if ($recording === null) {
            return;
        }
        // The answers go with the session, and the media server is not asked in a transaction
        self::noteTheLast($recording, $session, []);
        Recording::query()->active()->where('room_session_id', $session->id)->whereNull('stop_reason')
            ->update(['state' => KnowiiRecordingState::Stopping, 'stop_reason' => KnowiiRecordingEnd::Session]);
    }

    /**
     * The recordings that the recorder can still hold, by their names
     *
     * @param  list<int>  $sessions
     * @return list<string>
     */
    public static function namesOf(array $sessions): array
    {
        return array_keys(self::roomsOf($sessions));
    }

    /**
     * The same, with the room of each
     *
     * @param  list<int>  $sessions
     * @return array<string, string>
     */
    public static function roomsOf(array $sessions): array
    {
        $rooms = [];
        foreach (Recording::query()->active()->whereIn('room_session_id', $sessions)->orderBy('id')->get(['cuid', 'room_name']) as $recording) {
            $rooms[$recording->cuid] = $recording->room_name;
        }

        return $rooms;
    }

    /**
     * The sessions of these recordings are over, and the recorder has not said yet that it stopped
     */
    public static function finishEnded(): void
    {
        foreach (Recording::query()->active()->whereRelation('roomSession', 'ended_at', '!=', null)->orderBy('id')->get() as $recording) {
            self::mark($recording, KnowiiRecordingEnd::Session);
            self::advance($recording);
        }
    }

    /**
     * The recordings of the open sessions: each question keeps the recorder alive
     */
    public static function askActive(): void
    {
        foreach (Recording::query()->active()->whereRelation('roomSession', 'ended_at', '=', null)->orderBy('id')->get() as $recording) {
            self::advance($recording);
        }
    }

    /**
     * Before a room goes: the recorder closes its files. It can have no row any more, because its event was deleted
     *
     * @param  string  $room  The room that it is in
     */
    public static function letGo(string $name, string $room): void
    {
        if (! RecorderSettings::areSet()) {
            return;
        }
        $recording = Recording::query()->where('cuid', $name)->first();
        if ($recording !== null) {
            self::advance($recording);

            return;
        }
        try {
            app(Recorder::class)->stop($name);
        } catch (RecorderException) {
            // Out of the room, it stops by itself
            rescue(static fn () => app(MediaServer::class)->removePerson($room, $name), report: false);

            return;
        }
        RecordingParts::deleteFolder($name);
    }

    /**
     * The next step of a recording. A second run changes nothing more
     */
    public static function advance(Recording $recording): void
    {
        try {
            Cache::lock('rooms:recording:'.$recording->cuid, self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static function () use ($recording): void {
                $now = Recording::query()->active()->whereKey($recording->id)->first();
                if ($now === null) {
                    return;
                }
                if (! RecorderSettings::areSet()) {
                    // The operator took the recorder away: nobody can be asked, so it goes out of the room before the mark does
                    self::mark($now, KnowiiRecordingEnd::Off);
                    if (! Features::isConfigured(KnowiiFeature::Rooms) || self::takeOut($now)) {
                        self::close($now, null);
                    }

                    return;
                }
                if ($now->state === KnowiiRecordingState::Starting) {
                    self::begin($now);
                } elseif ($now->state === KnowiiRecordingState::Running) {
                    self::look($now);
                }
                if ($now->refresh()->state === KnowiiRecordingState::Stopping) {
                    self::finish($now);
                }
            });
        } catch (LockTimeoutException) {
            // Another run makes this step now, and `rooms:settle` the next one
        }
    }

    /**
     * The look of each minute, and of each time when somebody comes or goes: the recorder gets the people of now
     *
     * @param  list<MediaPerson>  $people  Who is there
     * @param  CarbonInterface|null  $withoutHostSince  Since when nobody there can run the room
     */
    public static function settle(RoomSession $session, array $people, ?CarbonInterface $withoutHostSince): void
    {
        $there = array_column($people, 'identity');
        if (self::exist()) {
            // Also before a recording: the answer at the door is the one that counts then
            RoomAnswers::keep($session, $there);
        }
        $recording = self::activeOf($session);
        if ($recording === null) {
            return;
        }
        $stopsAt = $withoutHostSince?->copy()->addSeconds(self::WITHOUT_HOST_SECONDS);
        if ($recording->stop_reason === null) {
            $reason = match (true) {
                ! self::exist() => KnowiiRecordingEnd::Off,
                $stopsAt?->isFuture() === false => KnowiiRecordingEnd::NoHost,
                $recording->room_name !== $session->room_name => KnowiiRecordingEnd::Connection,
                default => null,
            };
            if ($reason !== null) {
                self::mark($recording, $reason);
            }
        }
        self::advance($recording);

        $recording->refresh();
        if ($recording->state !== KnowiiRecordingState::Running && $recording->state !== KnowiiRecordingState::Starting) {
            return;
        }
        if ($stopsAt !== null && Cache::add("rooms:without-host:{$recording->cuid}:{$stopsAt->getTimestamp()}", true, self::WITHOUT_HOST_SECONDS * 2)) {
            AdvanceRecording::dispatch($recording->cuid)->delay($stopsAt);
        }
        self::notePeople($recording, $session, $there);
        // The first list has a number of its own, after the start
        if ($recording->first_list !== null) {
            try {
                RecorderList::send($recording, $session);
            } catch (RecorderException) {
                // The next look sends it again
            }
        }
    }

    /**
     * Somebody took their yes back, or their place is over: true only when the recorder said that it does not store them, for each
     * recording of the session that is not over. It tries for some seconds. Then our server takes the recorder out of the room, and the
     * next question can be the one that is answered. The row keeps the moment of the first no that nobody could confirm: the film ends
     * there (ADR 0101)
     *
     * @param  CarbonInterface  $saidAt  When the request with the no came in. The person counts as out from here, whenever the recorder has it
     */
    public static function confirmNo(RoomSession $session, CarbonInterface $saidAt): bool
    {
        $isConfirmed = true;
        // The column has whole seconds: it is never later than the no
        $second = $saidAt->copy()->startOfSecond();
        $id = (string) new Cuid2;
        // Read after the answer was written: a recording that comes later reads the answer. One that ended since the no can hold the person
        $recordings = Recording::query()->where('room_session_id', $session->id)->where(static fn (Builder $query): Builder => $query->whereNull('ended_at')->orWhere('ended_at', '>=', $second))->get();
        foreach ($recordings as $recording) {
            // First without an end: when this process stops here, the no is one that nobody confirmed
            self::noteNo($recording, $id, $saidAt, null);
            if ($recording->ended_at !== null || self::sendUntilSettled($recording, $session)) {
                self::noteNo($recording, $id, $saidAt, now());

                continue;
            }
            $isConfirmed = false;
            // Two of them can cross: the first moment counts, and not the first that was given up
            Recording::query()->whereKey($recording->id)->where(static fn (Builder $query): Builder => $query->whereNull('unconfirmed_at')->orWhere('unconfirmed_at', '>', $second))->update(['unconfirmed_at' => $second]);
            self::mark($recording, KnowiiRecordingEnd::Answer);
            self::takeOut($recording);
        }

        return $isConfirmed;
    }

    /**
     * The same for an event whose session is over, while its recorder has not said yet that it stopped. The answers went with the
     * session, so nobody is in this list
     */
    public static function confirmNoAfterTheEnd(Event $event, CarbonInterface $saidAt): bool
    {
        return RoomSession::query()->where('event_id', $event->id)->whereIn('id', Recording::query()->active()->where('event_id', $event->id)->select('room_session_id'))->get()
            ->every(static fn (RoomSession $session): bool => self::confirmNo($session, $saidAt));
    }

    /**
     * This person is out from now on, and not by a word of theirs in the room: they were taken out of the event (#1941), or the host removed
     * them. Whatever they said is a no now, and the recorder gets a list without them. Without an answer of it, the next look sends the list
     * again: what the recorder stores until then has no yes that counts
     *
     * @param  bool  $isByTeam  Their page says who did it
     * @return CarbonImmutable|null When they said the last yes that ends here
     *
     * @throws LockTimeoutException
     */
    public static function drop(RoomSession $session, string $cuid, bool $isByTeam = false): ?CarbonImmutable
    {
        $saidAt = RoomAnswers::end($session, $cuid, $isByTeam);
        $recording = self::activeOf($session);
        if (self::exist() && $recording?->first_list !== null && $recording->stop_reason === null) {
            try {
                RecorderList::send($recording, $session);
            } catch (RecorderException) {
                // `settle`, within a minute
            }
        }

        return $saidAt;
    }

    /**
     * When a no came in and when the recorder had it, for the check of the files (RecordingParts). The row says no name, and it forgets
     * both moments with the check
     */
    private static function noteNo(Recording $recording, string $id, CarbonInterface $saidAt, ?CarbonInterface $heardAt): void
    {
        DB::update(
            "UPDATE recordings SET noes = coalesce(noes, '{}'::jsonb) || jsonb_build_object(?::text, jsonb_build_array(?::bigint, ?::bigint)), parts_checked_at = NULL WHERE id = ? AND parts_deleted_at IS NULL",
            [$id, $saidAt->getTimestampMs(), $heardAt?->getTimestampMs(), $recording->id],
        );
    }

    /**
     * Somebody said yes, or shared a screen: whether they are in the recording now. Null: nothing is recorded, or the recording has not
     * begun yet
     *
     * @throws RecorderException The recorder did not get it
     */
    public static function tellYes(RoomSession $session, string $cuid): ?bool
    {
        $recording = self::activeOf($session);
        if ($recording === null || $recording->first_list === null || $recording->stop_reason !== null) {
            return null;
        }
        for ($try = 1; $try <= self::YES_TRIES; $try++) {
            try {
                return in_array($cuid, RecorderList::send($recording, $session)[1], true);
            } catch (RecorderRejectedException $exception) {
                throw_if(! RecorderList::isSettledBy($exception), $exception);
                if ($exception->reason !== KnowiiRecorderRefusal::Newer) {
                    return null;
                }
                // Another list overtook this one: the next one says whether the person is in it
            }
        }

        throw $exception;
    }

    /**
     * The place of this person is over: whether they were there without a yes is written, and nothing about them
     */
    public static function placeEnded(RoomSession $session, ?RoomAnswer $answer): void
    {
        if ($answer?->mayBeRecorded() !== true) {
            Recording::query()->active()->where('room_session_id', $session->id)->whereNotNull('started_at')->update(['had_people_left_out' => true]);
        }
    }

    /**
     * In the place of the mark after "Not this time". It is no recording, and the page asks our server what it means
     */
    private const string SKIPPED_MARK = '{"recording":null}';

    /**
     * What everybody in the room reads: the name of the recording, and `starting` or `running`. No mark says that it stops: while the
     * recorder can store, the room says "Recorded". Our server says the rest (GET /room)
     */
    private static function markOf(Recording $recording, bool $isRunning): string
    {
        return json_encode(['recording' => ['id' => $recording->cuid, 'state' => ($isRunning ? KnowiiRecordingState::Running : KnowiiRecordingState::Starting)->value]], JSON_THROW_ON_ERROR);
    }

    /**
     * The recorder, before a new row
     *
     * @throws BusinessException|RecordingException
     */
    private static function assertRecorder(): void
    {
        $why = self::askRecorder();
        throw_if($why === self::NO_SPACE_MESSAGE, new BusinessException(self::NO_SPACE_MESSAGE));
        throw_if($why !== null, new RecordingException(self::DID_NOT_START_MESSAGE));
    }

    /**
     * Each minute, while a session is open: the people who run the room read before the press why they cannot record
     */
    public static function askBefore(): void
    {
        if (self::exist() && RoomSession::query()->open()->exists()) {
            self::askRecorder();
        }
    }

    /**
     * Why the recorder cannot record now, for the next minutes. Null: it can
     */
    private static function askRecorder(): ?string
    {
        try {
            $health = app(Recorder::class)->health();
            $isFitting = version_compare($health->version, RecorderCheck::LEAST_VERSION, '>=') && $health->listVersion === RecordingList::VERSION;
            $why = match (true) {
                ! $isFitting => self::NO_RECORDER_MESSAGE,
                $health->freeBytes < MediaDisk::MIN_FREE_BYTES => self::NO_SPACE_MESSAGE,
                default => null,
            };
            if (! $isFitting && ! Cache::has(self::RECORDER_KEY)) {
                Log::error('The recorder does not fit this version of the application: run php artisan media:check.', ['recorder' => $health->version]);
            }
        } catch (RecorderException) {
            $why = self::NO_RECORDER_MESSAGE;
        }
        $why === null ? Cache::forget(self::RECORDER_KEY) : Cache::put(self::RECORDER_KEY, $why, now()->addMinutes(3));

        return $why;
    }

    /**
     * @return array{Recording, false}
     *
     * @throws BusinessException
     */
    private static function same(Recording $recording): array
    {
        throw_if($recording->state === KnowiiRecordingState::Stopping, new BusinessException(self::STILL_ENDING_MESSAGE));

        return [$recording, false];
    }

    /**
     * The countdown is on every screen, and the recorder comes in with an empty list. Nothing is stored
     *
     * @throws RecordingException
     */
    private static function enter(Recording $recording, RoomSession $session): void
    {
        try {
            throw_if(! app(MediaServer::class)->markRoom($recording->room_name, self::markOf($recording, false)), new RecordingException(self::DID_NOT_START_MESSAGE));
            app(Recorder::class)->start(new RecorderStart(
                $recording->cuid,
                app(MediaServer::class)->signRecorder($recording->room_name, $recording->cuid),
                RecorderSettings::minFreeBytes(),
                min(RecorderStart::MAX_SECONDS, (RoomsSettings::maxMinutes() + 60) * 60),
            ));
            // Its number is taken now, after the start has answered: store() names it
            [$number] = RecorderList::send($recording, $session);
            Recording::query()->whereKey($recording->id)->where('state', KnowiiRecordingState::Starting)->update(['first_list' => $number]);
        } catch (MediaServerException|RecorderException|RecordingException) {
            self::mark($recording, KnowiiRecordingEnd::NotStarted);
            self::advance($recording);
            throw new RecordingException(self::DID_NOT_START_MESSAGE);
        }
        $recording->refresh();
        AdvanceRecording::dispatch($recording->cuid)->delay(self::COUNTDOWN_SECONDS);
        Log::info('A recording starts', ['recording' => $recording->cuid, 'session' => $session->cuid]);
    }

    /**
     * The countdown is over: the mark, then the first track
     */
    private static function begin(Recording $recording): void
    {
        $age = (int) $recording->created_at?->diffInSeconds(now());
        if ($age < 0) {
            // The clock went back: it was created just now, and the countdown begins again
            Recording::query()->whereKey($recording->id)->update(['created_at' => now()]);
            AdvanceRecording::dispatch($recording->cuid)->delay(self::COUNTDOWN_SECONDS);

            return;
        }
        if ($age >= self::BEGINS_WITHIN_SECONDS) {
            self::mark($recording, KnowiiRecordingEnd::NotStarted);

            return;
        }
        if ($age < self::COUNTDOWN_SECONDS || $recording->first_list === null) {
            return;
        }
        try {
            if (! app(MediaServer::class)->markRoom($recording->room_name, self::markOf($recording, true))) {
                self::mark($recording, KnowiiRecordingEnd::NotStarted);

                return;
            }
            app(Recorder::class)->store($recording->cuid, $recording->first_list);
        } catch (MediaServerException|RecorderException) {
            // It can have begun without an answer: the end asks
            self::mark($recording, KnowiiRecordingEnd::NotStarted);

            return;
        }
        Recording::query()->whereKey($recording->id)->where('state', KnowiiRecordingState::Starting)
            ->update(['state' => KnowiiRecordingState::Running, 'started_at' => now(), 'unanswered_since' => null]);
        // Stopped meanwhile: the end asks for the time that it stored
        Recording::query()->whereKey($recording->id)->where('state', KnowiiRecordingState::Stopping)->whereNull('started_at')->update(['started_at' => now()]);
    }

    /**
     * A recording runs: this question keeps the recorder alive
     */
    private static function look(Recording $recording): void
    {
        try {
            $state = app(Recorder::class)->state($recording->cuid);
        } catch (RecorderException) {
            Recording::query()->whereKey($recording->id)->whereNull('unanswered_since')->update(['unanswered_since' => now()]);

            return;
        }
        if ($state === null || $state->phase !== KnowiiRecorderPhase::Recording) {
            self::mark($recording, KnowiiRecordingEnd::of($state?->end));

            return;
        }
        $recording->update(['unanswered_since' => null, 'stored_seconds' => intdiv($state->storedMs, 1000), 'size_bytes' => $state->bytes]);
    }

    /**
     * The recording has to stop. It is over only after a word of the recorder. The state is not asked for: each question keeps a
     * recorder alive that did not take the stop
     */
    private static function finish(Recording $recording): void
    {
        try {
            $last = app(Recorder::class)->stop($recording->cuid);
        } catch (RecorderException) {
            Recording::query()->whereKey($recording->id)->whereNull('unanswered_since')->update(['unanswered_since' => now()]);
            self::takeOut($recording);

            return;
        }
        self::close($recording, $last);
    }

    /**
     * Nothing is stored any more: the mark goes, then the row is over
     */
    private static function close(Recording $recording, ?RecorderState $last): void
    {
        $session = $recording->roomSession;
        if ($session->ended_at === null && $session->room_name === $recording->room_name) {
            try {
                self::noteTheLast($recording, $session, MediaPerson::counted(app(MediaServer::class)->people($recording->room_name)));
                app(MediaServer::class)->markRoom($recording->room_name, '');
            } catch (MediaServerException) {
                // The mark is still there, so the recording is not over: the next look tries again
                return;
            }
        }
        $state = match (true) {
            $recording->started_at === null => KnowiiRecordingState::Failed,
            $last === null => KnowiiRecordingState::Lost,
            default => KnowiiRecordingState::Stopped,
        };
        Recording::query()->active()->whereKey($recording->id)->update([
            'state' => $state,
            'ended_at' => now(),
            'unanswered_since' => null,
            ...($last === null || $recording->parts_deleted_at !== null ? [] : ['stored_seconds' => intdiv($last->storedMs, 1000), 'size_bytes' => $last->bytes]),
        ]);
        CheckRecordingParts::dispatch($recording->cuid);
        Log::info('A recording is over', ['recording' => $recording->cuid, 'state' => $state->value, 'reason' => $recording->stop_reason?->value]);
    }

    /**
     * The first reason to stop counts
     */
    private static function mark(Recording $recording, KnowiiRecordingEnd $reason): void
    {
        Recording::query()->active()->whereKey($recording->id)->whereNull('stop_reason')->update(['state' => KnowiiRecordingState::Stopping, 'stop_reason' => $reason]);
    }

    /**
     * The second way to stop: out of the room, the recorder stops by itself
     *
     * @return bool False: the media server does not answer, and the next look tries again
     */
    private static function takeOut(Recording $recording): bool
    {
        try {
            app(MediaServer::class)->removePerson($recording->room_name, $recording->cuid);
        } catch (MediaServerException) {
            return false;
        }

        return true;
    }

    private static function sendUntilSettled(Recording $recording, RoomSession $session): bool
    {
        $end = microtime(true) + self::TRIES_FOR_SECONDS;
        foreach (self::TRY_AGAIN_MS as $pause) {
            if (microtime(true) >= $end) {
                break;
            }
            Sleep::for($pause)->milliseconds();
            try {
                RecorderList::send($recording, $session);

                return true;
            } catch (RecorderException $exception) {
                if (RecorderList::isSettledBy($exception)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Who left since the last look had their last answer: one yes or no for the recording, and no name
     *
     * @param  list<string>  $there
     */
    private static function notePeople(Recording $recording, RoomSession $session, array $there): void
    {
        $key = 'rooms:in-recording:'.$recording->cuid;
        $stored = Cache::get($key);
        $before = array_values(array_filter(is_array($stored) ? $stored : [], is_string(...)));
        $gone = array_values(array_diff($before, $there));
        $answers = RoomAnswers::ofAll($session, $gone);
        foreach ($gone as $cuid) {
            self::placeEnded($session, $answers[$cuid] ?? null);
        }
        Cache::put($key, $there, RoomNote::MINUTES * 60);
    }

    /**
     * The recording is over: the people who are there have their last answer too
     *
     * @param  list<string>  $there
     */
    private static function noteTheLast(Recording $recording, RoomSession $session, array $there): void
    {
        if ($recording->started_at === null || $recording->had_people_left_out) {
            return;
        }
        $stored = Cache::get('rooms:in-recording:'.$recording->cuid);
        $before = array_values(array_filter(is_array($stored) ? $stored : [], is_string(...)));
        $there = array_values(array_unique([...$before, ...$there]));
        $answers = RoomAnswers::ofAll($session, $there);
        foreach ($there as $cuid) {
            self::placeEnded($session, $answers[$cuid] ?? null);
        }
    }
}
