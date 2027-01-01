<?php

namespace App\Actions\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\RecordsRooms;
use App\Enums\KnowiiRecordingEnd;
use App\Exceptions\ConflictException;
use App\Exceptions\MediaServerException;
use App\Exceptions\RecorderException;
use App\Exceptions\RecordingException;
use App\Exceptions\RecordingNoticeException;
use App\Exceptions\RoomElsewhereException;
use App\Exceptions\RoomRefusedException;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RecordedScreen;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomAnswers;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The recording of a live room (#1939, ADR 0094, 0095 and 0101): EventPolicy::runRoom for the start and the stop, and EventPolicy::joinRoom
 * for the answer of a person about themselves. No log line says who answered.
 */
class RecordRoom implements RecordsRooms
{
    public const string NOT_CONFIRMED_MESSAGE = 'We could not take you out of the recording yet.';

    public const string NOT_REACHED_MESSAGE = 'You are not in the recording. Try again.';

    public const string NEWER_MESSAGE = 'A newer answer counts already.';

    /**
     * The name of a track on the media server, as RecordedPerson takes it
     */
    private const string TRACK_RULE = 'regex:/^[A-Za-z0-9_-]{1,64}$/D';

    final public function start(User $user, Event $event): array
    {
        RoomRights::assertRuns($user, $event);

        return Recordings::start($user, $event);
    }

    final public function stop(User $user, Event $event): void
    {
        RoomRights::assertRuns($user, $event);
        $session = RoomSessions::openOf($event);
        if ($session !== null) {
            Recordings::stop($session, KnowiiRecordingEnd::Asked);
        }
    }

    final public function skip(User $user, Event $event): void
    {
        RoomRights::assertRuns($user, $event);
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(RoomPlaces::NOT_OPEN_MESSAGE);
        Recordings::skip($session);
    }

    final public function answer(User $user, Event $event, array $input): ?bool
    {
        $saidAt = now();
        $session = RoomSessions::openOf($event);
        $canJoin = Gate::forUser($user)->allows('joinRoom', $event);
        // A person whose access ended a moment ago still takes their yes back
        if (! $canJoin && ($session === null || RoomAnswers::of($session, $user->cuid) === null)) {
            RoomRights::assertJoins($user, $event);
        }
        /** @var array{recorded: bool|int|string, place: string, number: int|string, notice_version?: string|null, again?: bool|int|string|null, screen?: array{recording: string, track: string, sound?: string|null}|null} $validated */
        $validated = Validator::make($input, [
            'recorded' => ['required', 'boolean'],
            'place' => ['required', 'string', 'max:64'],
            'number' => ['required', 'integer', 'min:1', 'max:'.RoomAnswers::MOST_ANSWERS],
            'notice_version' => ['nullable', 'required_if_accepted:recorded', 'string', 'max:16'],
            'again' => ['nullable', 'boolean'],
            'screen' => ['nullable', Rule::prohibitedIf(static fn (): bool => ! filter_var($input['recorded'] ?? false, FILTER_VALIDATE_BOOLEAN) && isset($input['screen'])), 'array:recording,track,sound'],
            'screen.recording' => ['required_with:screen', 'string', 'max:64'],
            'screen.track' => ['required_with:screen', 'string', self::TRACK_RULE],
            'screen.sound' => ['nullable', 'string', self::TRACK_RULE],
        ])->validate();
        $number = (int) $validated['number'];
        $isYes = filter_var($validated['recorded'], FILTER_VALIDATE_BOOLEAN);
        if ($session === null) {
            // The session is over, and the recorder can still be in its room for a moment
            throw_if(! $isYes && ! Recordings::confirmNoAfterTheEnd($event, $saidAt), new RecordingException(self::NOT_CONFIRMED_MESSAGE));

            return null;
        }
        if (! $isYes) {
            return self::no($session, $user, $validated['place'], $number, $saidAt);
        }
        RoomRights::assertJoins($user, $event);
        throw_if(($validated['notice_version'] ?? '') !== RecordingNotice::version(), RecordingNoticeException::make());
        $screen = $validated['screen'] ?? null;

        return self::yes($session, $user, $validated['place'], $number, $screen === null ? null : new RecordedScreen($screen['recording'], $screen['track'], $screen['sound'] ?? null), filter_var($validated['again'] ?? false, FILTER_VALIDATE_BOOLEAN), $saidAt);
    }

    /**
     * @throws RecordingException The recorder did not confirm it
     * @throws RoomElsewhereException The person went on with another place, and said yes there
     */
    private static function no(RoomSession $session, User $user, string $place, int $number, CarbonInterface $saidAt): false
    {
        // Another place that they got since and do not use gives way to this no
        $isNewest = RoomAnswers::say($session, $user->cuid, $place, $number, false, isThere: rescue(static fn (): bool => self::isThere($session, $user, $place), false, report: false));
        $answer = RoomAnswers::of($session, $user->cuid)?->for($place);
        // A late one: the person said yes after it, in the same place
        throw_if(! $isNewest && $answer !== null && $answer->number > $number && $answer->isYes === true, new ConflictException(self::NEWER_MESSAGE));
        throw_if(! Recordings::confirmNo($session, $saidAt), new RecordingException(self::NOT_CONFIRMED_MESSAGE));
        // "Not stored any more" is said to nobody who is stored
        $now = RoomAnswers::of($session, $user->cuid);
        throw_if($now !== null && $now->place !== $place && $now->mayBeRecorded(), RoomElsewhereException::make());

        return false;
    }

    /**
     * @throws RecordingException|RoomElsewhereException|ConflictException
     * @throws RecordingNoticeException The yes to repeat does not count any more: the person is asked first
     */
    private static function yes(RoomSession $session, User $user, string $place, int $number, ?RecordedScreen $screen, bool $isAgain, CarbonInterface $saidAt): ?bool
    {
        $isThere = self::isThere($session, $user, $place);
        throw_if(! $isThere && RoomAnswers::of($session, $user->cuid)?->place !== $place, RoomElsewhereException::make());
        if (! RoomAnswers::say($session, $user->cuid, $place, $number, true, $screen, $isThere, $isAgain)) {
            $counts = RoomAnswers::of($session, $user->cuid)?->for($place)?->mayBeRepeated() === true;
            throw $isAgain && ! $counts ? RecordingNoticeException::make() : new ConflictException(self::NEWER_MESSAGE);
        }
        try {
            return Recordings::tellYes($session, $user->cuid);
        } catch (RecorderException) {
            // The list can have arrived all the same: the next one is without this person
            RoomAnswers::takeBack($session, $user->cuid, $place, $number);
            throw_if(! Recordings::confirmNo($session, $saidAt), new RecordingException(self::NOT_CONFIRMED_MESSAGE));
            throw new RecordingException(self::NOT_REACHED_MESSAGE);
        }
    }

    /**
     * Whether the person is in the room with this place, while our server has another one of them
     *
     * @throws MediaServerException
     */
    private static function isThere(RoomSession $session, User $user, string $place): bool
    {
        return RoomAnswers::of($session, $user->cuid)?->place !== $place
            && array_any(app(MediaServer::class)->people($session->room_name), static fn (MediaPerson $person): bool => $person->identity === $user->cuid && $person->place === $place);
    }
}
