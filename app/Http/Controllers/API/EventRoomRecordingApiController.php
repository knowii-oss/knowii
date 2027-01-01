<?php

namespace App\Http\Controllers\API;

use App\Contracts\Rooms\RecordsRooms;
use App\Exceptions\MediaServerException;
use App\Exceptions\RecordingException;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Support\Rooms\RoomSessions;
use App\Traits\AnswersWithRoom;
use App\Traits\ApiResponses;
use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The recording of the live room of an event (#1939, ADR 0094, 0095 and 0101). The addresses exist on an instance with a recorder only, and
 * answer 404 to a person who may neither be in the room nor run it. The changes are in the action RecordRoom (ADR 0006).
 */
class EventRoomRecordingApiController extends Controller
{
    use AnswersWithRoom, ApiResponses;

    private const string MESSAGE = 'Room';

    /**
     * Record the open live room of an event: the host, the owner and the admins. Everybody in the room is asked, and only the people who
     * say yes are stored. It begins after a countdown of 5 seconds. 201 with the room, whose `recording` says how far it is, and 200 when a
     * recording runs already.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(422, 'The room is not open, the storage of the community is full, the server has too little space, or the recording before is not over yet', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'The recording did not start. The session goes on', type: 'array{message: string}')]
    final public function start(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::ask(static function () use ($user, $event): JsonResponse {
            [, $isNew] = app(RecordsRooms::class)->start($user, $event);
            $room = self::room($user, $event, RoomSessions::openOf($event));

            return $isNew ? self::created($room, self::MESSAGE) : self::success(self::MESSAGE, null, $room);
        });
    }

    /**
     * Stop the recording of the open live room: the host, the owner and the admins. 200 with the room, also when nothing is recorded.
     * While `recording.state` is `stopping`, the recorder has not said yet that it stopped.
     *
     * @throws AuthenticationException
     */
    final public function stop(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::ask(static function () use ($user, $event): JsonResponse {
            app(RecordsRooms::class)->stop($user, $event);

            return self::success(self::MESSAGE, null, self::room($user, $event, RoomSessions::openOf($event)));
        });
    }

    /**
     * Say "Not this time" about the recording that the event plans: the host, the owner and the admins. Nobody of them is reminded any more, the
     * door asks nobody, and everybody in the room reads that the session is not recorded (`recording.is_skipped`). After the session, the members
     * read that there is no replay. Nothing changes while a recording runs, and the next recording takes it back.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(422, 'The room is not open', type: 'array{message: string}')]
    final public function skip(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::ask(static function () use ($user, $event): JsonResponse {
            app(RecordsRooms::class)->skip($user, $event);

            return self::success(self::MESSAGE, null, self::room($user, $event, RoomSessions::openOf($event)));
        });
    }

    /**
     * Say whether you may be recorded, from your place in the live room. Nobody else reads your answer, and without one you are not
     * recorded. An answer counts for one place: a new place asks again.
     *
     * With `recorded` false, the answer 200 comes after the recorder said that it does not store you any more. Until then, treat what you
     * send as recorded: a 503 says that it is not confirmed yet, and you ask again with a higher `number`. What was recorded before stays.
     *
     * With `recorded` true, `notice_version` says which notice you read (`recording.notice` of the room). 409 with `metadata.notice_version` when the words
     * changed since, and 409 with `metadata.elsewhere` when you went on with another device. `data.in_recording` is null while nothing is recorded.
     *
     * A shared screen needs a word of its own: `screen` with the recording and the tracks on the media server. Your program sends it only
     * when the pictures of the other people are not on the shared screen. Each answer is whole: without `screen`, no screen is stored.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('recorded', description: 'true: you may be recorded. false: not, or not any more', required: true, type: 'bool', example: false)]
    #[BodyParameter('place', description: 'The `id` that came with your place', required: true, type: 'string', example: 'q8v2m5n1c7x4z9b3k6j0h2g8')]
    #[BodyParameter('number', description: 'Which answer of this place it is, from 1 on. The highest one counts, in whatever order they arrive', required: true, type: 'int', example: 1)]
    #[BodyParameter('notice_version', description: 'Needed with a yes: the version of the notice that you read', required: false, type: 'string', example: '2-30')]
    #[BodyParameter('again', description: 'With a yes, true: your program repeats the yes of this place by itself, and nobody pressed anything. 409 with metadata.notice_version when it does not count any more, for example after a no on another device: ask the person', required: false, type: 'bool', example: false)]
    #[BodyParameter('screen', description: 'With a yes: the shared screen that may be stored. `recording`: the id of the recording. `track` and `sound`: the ids of the tracks', required: false, type: 'array{recording: string, track: string, sound: string|null}')]
    #[OpenApiResponse(409, 'The notice changed, you went on with another device, or a newer answer counts already', type: 'array{message: string, metadata: array{elsewhere: bool}|array{notice_version: string}|null}')]
    #[OpenApiResponse(503, 'The recorder did not confirm it yet. Ask again', type: 'array{message: string}')]
    final public function answer(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $input = $request->only(['recorded', 'place', 'number', 'notice_version', 'again', 'screen']);

        return self::ask(static fn (): JsonResponse => self::success('Answer', null, ['in_recording' => app(RecordsRooms::class)->answer($user, $event, $input)]));
    }

    /**
     * @param  Closure(): JsonResponse  $call
     */
    private static function ask(Closure $call): JsonResponse
    {
        try {
            return $call();
        } catch (RecordingException $exception) {
            return self::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], $exception->getMessage());
        } catch (MediaServerException|LockTimeoutException) {
            return self::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], EventRoomApiController::NO_ANSWER_MESSAGE);
        }
    }
}
