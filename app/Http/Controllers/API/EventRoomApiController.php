<?php

namespace App\Http\Controllers\API;

use App\Contracts\Rooms\JoinsRooms;
use App\Contracts\Rooms\ModeratesRooms;
use App\Contracts\Rooms\RunsRooms;
use App\Exceptions\MediaServerException;
use App\Http\Controllers\Controller;
use App\Http\Resources\RoomPlaceResource;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use App\Traits\AnswersWithRoom;
use App\Traits\ApiResponses;
use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The live room of an event (#1931, ADR 0092 and 0093). Every address answers 404 to a person who may neither be in the room nor run
 * it, as for an event that does not exist, and 503 when the media server does not answer. The changes are in the actions RunRoom,
 * JoinRoom and ModerateRoom (ADR 0006). A person who was removed from the open session gets the 404 on every address until it ends, and
 * the message says so while they see the event (#1934).
 */
class EventRoomApiController extends Controller
{
    use AnswersWithRoom, ApiResponses;

    public const string NO_ANSWER_MESSAGE = 'The rooms do not answer at the moment. Try again.';

    private const string MESSAGE = 'Room';

    /**
     * Get the live room of an event: whether it is open, since when, and who is there now. For the members who can join it (the
     * readers of the meeting address of the event) and the people who run it: the host, the owner and the admins. 404 for everybody
     * else, and for a person who was removed from the open session, until it ends: "The team removed you from this session." `people` is null while the media server does not
     * answer. `can_join`, `can_run` and `can_moderate` are about you. When you can moderate, each person has `can_remove`: whether you
     * can remove them from the session. `hand_raised_at` says since when the hand of a person is up, and null when it is down: the
     * earliest one asked first, and two are never alike.
     *
     * `turned_off` says what somebody of the team turned off for you in the last minute: `what`, `microphone` or `screen`,
     * and `at`, the moment of the last time. After a lost connection, leave it off, unless you turned it on again after you read
     * this moment. `access_ends_at` is when you cannot read the space any more, and null while one
     * of your ways to it has no end.
     *
     * `closes_at` and `closes_because` say when the open room closes by itself: `booked`, from 15 minutes before the rooms of the
     * instance are needed for another event, `too_long`, from 10 minutes before the end of the longest session, or `no_host`, while
     * people are there and none of them can run the room. Both are null before that, and again when the reason is gone.
     *
     * `ended_at` and `ended_because` say when and why the last session ended. Both are null while the room is open, and when it never
     * was. A session can end long before `opens_at`: a try of the host, or an event that moved to a later day.
     *
     * `groups` is there only while small groups are open, and only for you when you are in the session: `now` is the time of our server, and the
     * groups close at `closes_at`. `yours` is your group with its people, and null when you have none. Who can moderate the room reads `all` of
     * them. Each person says in `in_other_room` whether they are in another room than you: then nothing is said of their microphone, camera, screen and hand.
     *
     * `cannot_open` is there only when the plan of the community has no live rooms, the room is not open, and 2 hours after the end of
     * the event are not over. `message` says it to you, and `plan_url` is the page "Plan", for the owner and the admins only (a token
     * needs the ability `communities:read` for it).
     *
     * `recording` is there only on an instance with a recorder. `state` is `starting` (a countdown of 5 seconds), `running`, `stopping` (the recorder
     * has not said yet that it stopped) or null. `notice` is what a person reads before they say yes, with its version. `is_planned` says that the
     * event announces a replay. `your_answer` is what counts now of what you said, and nobody else reads it. With `place`, the `id` of your place, it is about
     * this place: null when nothing that you said counts for it. Without it, it is about the place that you got last.
     * `taken_out_by_team` says that the people who run the event took you out of the recording (#1941), until you say yes again. The people who
     * run the room also read `cannot_start`, `is_empty` (nobody said yes, so nothing is recorded), `has_no_answer` (we cannot reach the recorder at the
     * moment) and why the last recording ended.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('place', description: 'On an instance with a recorder: the id of your place. your_answer is about this place then', required: false, type: 'string', example: 'q8v2m5n1c7x4z9b3k6j0h2g8')]
    final public function show(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        RoomRights::assertKnows($user, $event);
        $place = $request->query('place');

        return self::success(self::MESSAGE, null, self::room($user, $event, RoomSessions::openOf($event))->forPlace(is_string($place) && $place !== '' ? $place : null));
    }

    /**
     * Open the live room of an event: the host, the owner and the admins, from 60 minutes before the start until 2 hours after
     * the end. 201 with the new session, and 200 when the room is open already. From 10 minutes before the start to 10 minutes after
     * the end it always opens. Before and after that, the rooms of the instance must be free. A room that is open never asks the plan
     * of the community.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'A person who may not run the room, or a token without the ability `rooms:run`. Or the room is not open, and '.EventApiController::NOT_IN_THE_PLAN, type: EventApiController::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'Outside of the time of the event, or the rooms of the instance are booked: "The rooms are free at 16:30. You can open this one then." metadata.free_from is this moment in UTC', type: 'array{message: string, metadata: array{free_from: string}|null}')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function open(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::ask(static function () use ($user, $event): JsonResponse {
            [$session, $isNew] = app(RunsRooms::class)->open($user, $event);
            $room = self::room($user, $event, $session);

            return $isNew ? self::created($room, self::MESSAGE) : self::success(self::MESSAGE, null, $room);
        });
    }

    /**
     * End the live room for everyone: the host, the owner and the admins. 204, also when it is not open. The people go out within
     * some seconds.
     *
     * @throws AuthenticationException
     */
    final public function end(Request $request, Community $community, Space $space, Event $event): Response
    {
        app(RunsRooms::class)->end($request->user() ?? throw new AuthenticationException, $event);

        return self::deleted();
    }

    /**
     * Get a place in the open live room, for yourself: the address of the media server, and a token that opens the room for two
     * minutes. Others see you there by your name. It counts as a person until it opens nothing any more, three minutes at most, and
     * leaving gives it back at once. It gives a microphone and no camera: ask for the camera when you are in the room. The place ends
     * with your access, your sign-in or your API token. 422 while the room is not open or is full, and for a person who runs the room
     * of an event for the members who said Yes, did not say Yes, and would take the place of one of them. A member who said Yes always
     * finds a place, up to 100 people. 409 when your sign-in or the room changed at the same moment: ask again.
     *
     * You have one place, and a new one ends the connection of the place before. A program that comes back by itself after a lost
     * connection sends `again` with its own word in `device`. When you went on with another device since, it gets a 409 with
     * `metadata.elsewhere` true, and no place.
     *
     * While small groups are open, `group` asks for a place in one of them, and null for one in the session. Send your word in `device` too: what you said
     * about the recording stays then, and your place in the session is free only when you left it. You can go to your own group, and to each one when you
     * can moderate the room. 409 when it is closed, or not for you: ask for the session. With `again`, you get the room where you were while it
     * is open, and the session otherwise. The answer says which one in `group`.
     *
     * On an instance with a recorder, `recorded` says whether you may be recorded, and nobody else reads it. When the session is recorded,
     * or its event announces it, a place without an answer is refused: 409 with `metadata.notice_version`. A yes needs its version in
     * `notice_version`. You can always answer no, and take part like everybody else. `id` is the name of your place, for a later answer.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('device', description: 'A word that your program makes for itself, to be known again, for example a random one. Needed with again', required: false, type: 'string', example: '5b1f0c9e')]
    #[BodyParameter('again', description: 'true: you come back by yourself after a lost connection. Never in place of another device', required: false, type: 'bool', example: false)]
    #[BodyParameter('group', description: 'The id of a small group (groups of the room), or null for the session. An id needs device', required: false, type: 'string')]
    #[BodyParameter('recorded', description: 'true: you may be recorded. false: not. Nothing: you are not, until you say yes', required: false, type: 'bool', example: false)]
    #[BodyParameter('notice_version', description: 'Needed with recorded true: the version of the notice that you read (recording.notice of the room)', required: false, type: 'string', example: '2-30')]
    #[OpenApiResponse(409, 'Your sign-in or the room changed at the same moment: ask again. With metadata.elsewhere, you went on with another device. With metadata.notice_version, the session is recorded and you have to answer first', type: 'array{message: string, metadata: array{elsewhere: bool}|array{notice_version: string}|null}')]
    #[OpenApiResponse(422, 'The room is not open yet, or it is full: "12 of 12 places are taken."', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function join(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $input = $request->only(['device', 'again', 'group', 'recorded', 'notice_version']);

        return self::ask(static fn (): JsonResponse => self::created(RoomPlaceResource::make(app(JoinsRooms::class)->join($user, $event, $input)), 'Place in the room'));
    }

    /**
     * Turn your camera or your shared screen on or off in the live room, or raise and lower your hand, one of them in a call. With `true`
     * for the camera or the screen, you get the right to send it, for this connection: send it within half a minute. With `false`,
     * somebody else can have it, also when you were not there. What you stop sending is free too. 422 when as many cameras are on as the
     * instance allows, and 404 when you are not in the room.
     *
     * Everybody in the room sees a raised hand, and the time of our server says who asked first. A second `true` keeps the first time.
     * The hand keeps its place in the line when you come back by yourself after a lost connection, or go on with another device. It goes
     * when you leave the room, with your access and with the session, and the people who moderate the room can lower it.
     *
     * One person shares a screen at a time, with the sound of a browser tab. While somebody else does, the answer is 409, and
     * `metadata.shared_by` names them. The same call with their cuid in `instead_of` ends their shared screen and gives you the right.
     * When a third person shares meanwhile, it is 409 again, with the new name.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('camera', description: 'true: you may send a camera. false: not any more. Send this, screen or hand', required: false, type: 'bool', example: true)]
    #[BodyParameter('screen', description: 'true: you may share a screen, with its sound. false: not any more. Send this, camera or hand', required: false, type: 'bool')]
    #[BodyParameter('hand', description: 'true: your hand is up. false: it is down, also when it was not up. Send this, camera or screen', required: false, type: 'bool')]
    #[BodyParameter('instead_of', description: 'With screen: the cuid of the person whose shared screen ends for yours', required: false, type: 'string')]
    #[OpenApiResponse(204, 'It is done: you may send it or not any more, and your hand is up or down')]
    #[OpenApiResponse(409, 'Somebody else shares the screen: "Ben Achterberg is sharing the screen."', type: 'array{message: string, metadata: array{shared_by: array{cuid: string, name: string}}}')]
    #[OpenApiResponse(422, 'The most cameras are on: "12 cameras are on, and that is the most. You can still speak and see the others."', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function change(Request $request, Community $community, Space $space, Event $event): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $input = $request->only(['camera', 'screen', 'hand', 'instead_of']);

        return self::ask(static function () use ($user, $event, $input): Response {
            app(JoinsRooms::class)->change($user, $event, $input);

            return self::deleted();
        });
    }

    /**
     * Leave the live room, on every device: your connection closes and your place opens nothing any more. 204, also when you are
     * not there. You can take a new place. With `device`, nothing changes when you went on with another device since.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('device', description: 'The word that came with the request for your place', required: false, type: 'string', example: '5b1f0c9e')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function leave(Request $request, Community $community, Space $space, Event $event): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $input = $request->only(['device']);

        return self::ask(static function () use ($user, $event, $input): Response {
            app(JoinsRooms::class)->leave($user, $event, $input);

            return self::deleted();
        });
    }

    /**
     * Give back a place that you did not use, so that it is free for others before its time is over. It opens nothing any more.
     * `expires_at` says which place: the one of the answer that gave it. 204, also when you have none. When you are in the room, on
     * this device or another one, or got a newer place since, nothing changes.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('expires_at', description: 'The `expires_at` that came with the place', required: true, type: 'string', format: 'date-time', example: '2026-11-18T17:02:00.000000Z')]
    #[OpenApiResponse(503, 'The media server does not answer. The place ends by itself', type: 'array{message: string}')]
    final public function giveBack(Request $request, Community $community, Space $space, Event $event): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $input = $request->only(['expires_at']);

        return self::ask(static function () use ($user, $event, $input): Response {
            app(JoinsRooms::class)->giveBack($user, $event, $input);

            return self::deleted();
        });
    }

    /**
     * Turn off the microphone or the shared screen of a person in the live room, or lower their hand: the host, the owner, the admins,
     * and the moderators of the space who can join. The person can turn the microphone on again, ask again for the right to share, and
     * raise the hand again. Nobody turns something of another person on: `true` is a field error. 404 when the person is not in the room.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('microphone', description: 'false: turn the microphone of the person off', required: false, type: 'bool', example: false)]
    #[BodyParameter('screen', description: 'false: turn the shared screen of the person off, with its sound', required: false, type: 'bool', example: false)]
    #[BodyParameter('hand', description: 'false: lower the hand of the person', required: false, type: 'bool', example: false)]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function turnOff(Request $request, Community $community, Space $space, Event $event, string $userCuid): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $input = $request->only(['microphone', 'screen', 'hand']);

        return self::ask(static function () use ($user, $event, $userCuid, $input): JsonResponse {
            app(ModeratesRooms::class)->turnOff($user, $event, $userCuid, $input);

            return self::success(self::MESSAGE, null, self::room($user, $event, RoomSessions::openOf($event)));
        });
    }

    /**
     * Remove a person from the live room until the session ends: they go out within some seconds, and neither join nor run this
     * session any more. The host, the owner, the admins, and the moderators of the space who can join, for a person with a lower role
     * (403 otherwise, and for yourself). A host removes every person whose role is member. Only the owner and the admins remove the
     * host. 404 when the person is not in the room.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function remove(Request $request, Community $community, Space $space, Event $event, string $userCuid): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::ask(static function () use ($user, $event, $userCuid): Response {
            app(ModeratesRooms::class)->remove($user, $event, $userCuid);

            return self::deleted();
        });
    }

    /**
     * Lower the hands of everybody in the live room: the host, the owner, the admins, and the moderators of the space who can join.
     * 204, also when no hand is up. Send the `hand_raised_at` of the newest hand that you saw in `until`: a hand that came after it stays up.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('until', description: 'Only the hands that were up at this moment: the latest hand_raised_at that you saw. Without it, every hand', required: false, type: 'string', format: 'date-time', example: '2026-11-18T17:24:09.042000Z')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function lowerHands(Request $request, Community $community, Space $space, Event $event): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $input = $request->only(['until']);

        return self::ask(static function () use ($user, $event, $input): Response {
            app(ModeratesRooms::class)->lowerHands($user, $event, $input);

            return self::deleted();
        });
    }

    /**
     * Open small groups in the live room: the host, the owner and the admins, while they are in the session. Our server puts everybody who is
     * there in a group, and you only with `includes_me`. The sizes differ by one at most, and nobody is alone. It avoids repeats: people who
     * were in a group together come together again only when it cannot be otherwise. 201 with the room, whose `groups` says who is where, and
     * 200 when groups are open already: nothing changes then.
     *
     * Nobody goes by themselves: each person takes a place in their group (`group` of the place), or stays in the session. Nothing of a small
     * group is recorded: a recording stops now.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('size', description: 'People in each group, 2 to 8. Send this or groups. With more than 10 groups, the groups get larger', required: false, type: 'int', example: 4)]
    #[BodyParameter('groups', description: 'How many groups, 2 to 10', required: false, type: 'int')]
    #[BodyParameter('minutes', description: 'How long, 1 to 60. The groups close 5 minutes before the session at the latest', required: true, type: 'int', example: 10)]
    #[BodyParameter('includes_me', description: 'true: you go to a group too. Else you stay in the session, and can go to each group', required: false, type: 'bool', example: false)]
    #[BodyParameter('together', description: 'The cuids of two people who stay together, for example a person and their interpreter', required: false, type: 'array')]
    #[OpenApiResponse(422, 'You are not in the session, fewer than 4 people would go to the groups, or the session closes soon', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function openGroups(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $input = $request->only(['size', 'groups', 'minutes', 'includes_me', 'together']);

        return self::ask(static function () use ($user, $event, $input): JsonResponse {
            $isNew = app(RunsRooms::class)->openGroups($user, $event, $input);
            $room = self::room($user, $event, RoomSessions::openOf($event));

            return $isNew ? self::created($room, self::MESSAGE) : self::success(self::MESSAGE, null, $room);
        });
    }

    /**
     * Close the small groups now, in the same way as you open them. 204, also when none is open. Nobody gets a place in a group from now on,
     * and the rooms of the groups end 15 seconds later: each page goes back to the session.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(422, 'You are not in the session', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'The media server does not answer. Try again', type: 'array{message: string}')]
    final public function closeGroups(Request $request, Community $community, Space $space, Event $event): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::ask(static function () use ($user, $event): Response {
            app(RunsRooms::class)->closeGroups($user, $event);

            return self::deleted();
        });
    }

    /**
     * @template T of JsonResponse|Response
     *
     * @param  Closure(): T  $call
     * @return T|JsonResponse
     */
    private static function ask(Closure $call): JsonResponse|Response
    {
        try {
            return $call();
        } catch (MediaServerException|LockTimeoutException) {
            return self::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], self::NO_ANSWER_MESSAGE);
        }
    }
}
