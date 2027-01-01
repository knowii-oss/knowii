<?php

namespace App\Http\Controllers\API;

use App\Actions\Events\EventPublication;
use App\Actions\Events\ReplayChange;
use App\Contracts\Events\AsksAboutReplays;
use App\Contracts\Events\MakesNextReplays;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Enums\KnowiiReplayState;
use App\Exceptions\ConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventReplayResource;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use App\Support\Films\FilmResponse;
use App\Support\Films\FilmsThatGo;
use App\Traits\ApiResponses;
use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The replay of an event (#1936, ADR 0096): what the members read, and for the people who run the event, the replay itself,
 * published or not. The changes are in the actions SaveReplay and RemoveReplay (ADR 0006).
 */
class EventReplayApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'Replay';

    private const string EXPECTED_VERSION = 'The `team.version` that you read before the change. The request answers 409 when the replay is another one now, and nothing is changed. Without it, the request changes whatever is there';

    private const string EXPECTED_NEXT_VERSION = 'The `team.next.version` that you read before the change: it is about the newer replay and the replay of now. The request answers 409 when one of them changed, and nothing is changed';

    private const string CONFLICT = 'The replay is not the one of the `expected_version`: nothing was changed, the message says what is there now, and `data` holds the replay of now';

    private const string NEXT_CONFLICT = 'The replay of now or the newer one changed since the `expected_version`: nothing was changed, the message says so, and `data` holds the replay of now';

    /**
     * Get the replay of an event, for the members of the community who can see the event (403 for a person who is not a
     * member). `state` is what the members read: `published`, `again` (it is
     * made again, and they have it when it is published), `planned` (a replay will exist), `unavailable` (the team
     * said that there is none, the planned one did not come in 7 days, or its film failed) or `absent`. `url`, `video`, `film`,
     * `source` and `published_at` hold a published replay only. `video` is there for a link of one of the two video hosts of
     * lessons, `film` for a film of this server: ask its `url` for the bytes, part by part.
     * A cancelled event gives no replay (`absent`). `team` is for the host, the owner and the admins, null for the others: the
     * replay as it is, published or not, with its `version` for the next change. For the film of a recording it says what happens now
     * (#1940): `state` `waiting` or `making` with its `progress`, `failed` with its `reason`, how long the recording stays
     * (`recording_until`), and for a film that is ready the time in which something is missing (`missing_ms`) and who is in it
     * (#1941): `people`, null for a token without `events:read` that changes the replay. `has_unwatched_session` says that a session of the film could not be
     * read: nobody has watched it, so a person publishes the film that is made again with it. `requests` has the people who say that they are in it and did
     * not agree. `next` is a newer replay, when a session was recorded after this one: with `can_be_made`, `POST …/replay/next` makes it. With
     * `is_full`, this one has as many parts as a replay can have, and a later session cannot get in. `mine` is about
     * you alone: your row of `GET /user/recordings` when you went out, while the replay is made again, when you are in it and it is published or you run
     * the event, and when you can say that you did not agree or did. Else null, and with a token without `user:read`.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('viewReplay', $event);

        return self::success(self::MESSAGE, null, self::whole($event));
    }

    /**
     * Get the stored film of a replay (MP4), whole or a part of it (`Range`): the members who can see the event once the
     * replay is published, and before that the host, the owner and the admins. Every other person gets the answer of an event
     * without a film (404). The addresses are in `film` and `team.film` of the replay: their `film` names the film, and an
     * address of a film that was there before answers 404. The access is checked at each request. A part can be shorter than
     * the `Range` asks: read `Content-Range`, then ask for the next one.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('film', description: 'Which film, as the addresses of the replay say it. Without it: the film of now', required: false, type: 'string', example: '9c1d5b7e20f4a836')]
    #[QueryParameter('download', description: '1: a file to save, named as the event. For the host, the owner and the admins (403 for the others)', required: false, type: 'boolean', example: '1')]
    #[OpenApiResponse(200, 'The film', mediaType: 'video/mp4', type: 'string', format: 'binary')]
    #[OpenApiResponse(206, 'A part of the film: `Content-Range` says which one', mediaType: 'video/mp4', type: 'string', format: 'binary')]
    #[OpenApiResponse(404, 'No film for this person, or another film than the one of the address', type: 'array{message: string}')]
    #[OpenApiResponse(416, 'The part begins after the end of the film', mediaType: 'video/mp4', type: 'string')]
    #[OpenApiResponse(503, 'The place of this film does not answer. The film can be there, and `Retry-After` says when to ask again. `metadata.reason` is `storage_unavailable`', type: 'array{message: string, metadata: array{reason: string}}')]
    final public function film(Request $request, Community $community, Space $space, Event $event): SymfonyResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('viewReplay', $event);
        $isTeam = Gate::forUser($user)->check('manageReplay', $event);
        $isDownload = $request->boolean('download');
        if ($isDownload && ! $isTeam) {
            throw new AuthorizationException;
        }

        $version = $request->query('film');
        // A newer film has the address of its own name alone, for the team
        $next = $isTeam && is_string($version) && $event->nextReplay !== null && FilmResponse::isVersion($event->nextReplay, $version) ? $event->nextReplay : null;
        $film = $next ?? ($isTeam ? $event->replay : $event->publishedReplay());
        if ($film === null || $film->state !== KnowiiReplayState::Ready || $film->path === null || FilmsThatGo::isOver($film) || ($version !== null && ! (is_string($version) && FilmResponse::isVersion($film, $version)))) {
            abort(404);
        }

        return FilmResponse::of($request, $film, $isDownload ? $event->title : null);
    }

    /**
     * Add or change the link of the replay, publish it, take it back, or say that there is no replay: the host, the owner
     * and the admins, once the event is published and over. A new link is published, unless `published` is false. A change
     * of the link keeps it as it is, published or not. A stored film is published once it is ready (400 before). `published` false takes the replay back at any time: its link stays
     * for the people who run the event. The members who answered Yes or Replay only are told at the first publication,
     * once. Send the `team.version` that you read as `expected_version`: of two people who act at the same moment, the second
     * one gets a 409 with the replay of now, and decides again. `state` `waiting` tries again to make the film of a recording that
     * could not be made (`team.can_try_again`), at any time while its recording is there.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('url', description: 'The link of the replay: an absolute http or https address (up to 2048 characters). The members who can see the event read it once it is published, never a visitor. The server never opens it', required: false, type: 'string', format: 'uri', example: 'https://video.example.com/office-hour')]
    #[BodyParameter('published', description: 'true: the members have the replay. false: only the people who run the event see it. Default for a new link: true', required: false, type: 'bool', example: true)]
    #[BodyParameter('state', description: 'none: there is no replay, only while there is none. waiting: try to make the film again. Without `url` and `published`', required: false, type: 'string')]
    #[BodyParameter('expected_version', description: self::EXPECTED_VERSION, required: false, type: 'string', example: '3f1c9a0b7d52e846')]
    #[OpenApiResponse(409, self::CONFLICT, type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    #[OpenApiResponse(422, '`state` none while there is a replay: "Remove the replay first." `state` waiting without a film that can be made again: the message says why', type: 'array{message: string}')]
    final public function update(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $event = app(SavesReplays::class)->save($user, $event, $request->only(['url', 'published', 'state', ReplayChange::FIELD_EXPECTED_VERSION]));
        } catch (ConflictException $e) {
            return self::changedMeanwhile($e, $event);
        }

        return self::success(self::MESSAGE, null, self::whole($event));
    }

    /**
     * Remove the replay of an event, or take "there is no replay" back: the host, the owner and the admins, at any time. A
     * stored film is deleted for good, and the replay of a recording takes its recording with it, whether its film is there or
     * not, and a newer replay goes too: to hide a film, send `published` false to the change of the replay. It
     * answers 204 also when there is nothing to remove. With `expected_version`, only the replay that you read goes.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('expected_version', description: self::EXPECTED_VERSION, required: false, type: 'string', example: '3f1c9a0b7d52e846')]
    #[OpenApiResponse(409, self::CONFLICT, type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    final public function destroy(Request $request, Community $community, Space $space, Event $event): Response|JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            app(RemovesReplays::class)->remove($user, $event, $request->only([ReplayChange::FIELD_EXPECTED_VERSION]));
        } catch (ConflictException $e) {
            return self::changedMeanwhile($e, $event);
        }

        return self::deleted();
    }

    /**
     * Make a newer replay of an event (#1941), once a session was recorded that is not in the replay of now (`team.next.can_be_made`): the host, the
     * owner and the admins. It has each session of `team.next.parts`. The members keep the replay of now, and read nothing about the new one, until
     * you look at it and publish it. The same request tries again after a newer replay that failed.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('expected_version', description: self::EXPECTED_NEXT_VERSION, required: false, type: 'string', example: '3f1c9a0b7d52e846')]
    #[OpenApiResponse(409, self::NEXT_CONFLICT, type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    #[OpenApiResponse(422, 'No recording is missing in the replay of now or none can get in (`team.is_full`), a newer replay is there already, or this server makes no replays: the message says why', type: 'array{message: string}')]
    final public function makeNext(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        return self::changeNext($request, $event, static fn (User $user): Event => app(MakesNextReplays::class)->make($user, $event, $request->only([ReplayChange::FIELD_EXPECTED_VERSION])));
    }

    /**
     * Publish the newer replay in the place of the replay of now (#1941): the host, the owner and the admins, once it is ready. The film of the
     * replay of now is deleted for good at this moment, and the members watch the new one. Nobody is told a second time.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('published', description: 'true', required: true, type: 'bool', example: true)]
    #[BodyParameter('expected_version', description: self::EXPECTED_NEXT_VERSION, required: false, type: 'string', example: '3f1c9a0b7d52e846')]
    #[OpenApiResponse(400, 'The newer replay is not ready, the event is not over, or `published` is not true: `errors.published` says which', type: 'array{message: string, errors: array<string, list<string>>}')]
    #[OpenApiResponse(409, self::NEXT_CONFLICT.'. Also when the days of a person in `team.requests` are over without an answer, and while somebody who went out before a restore is still in one of the two', type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    #[OpenApiResponse(422, 'There is no newer replay', type: 'array{message: string}')]
    final public function publishNext(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        return self::changeNext($request, $event, static fn (User $user): Event => app(MakesNextReplays::class)->publish($user, $event, $request->only(['published', ReplayChange::FIELD_EXPECTED_VERSION])));
    }

    /**
     * Delete the newer replay, or stop it while it is made, and keep the replay of now (#1941): the host, the owner and the admins. It answers 204
     * also without one. Its recordings stay as long as before, so you can make it again until then.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('expected_version', description: self::EXPECTED_NEXT_VERSION, required: false, type: 'string', example: '3f1c9a0b7d52e846')]
    #[OpenApiResponse(409, self::NEXT_CONFLICT, type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    final public function dropNext(Request $request, Community $community, Space $space, Event $event): Response|JsonResponse
    {
        $answer = self::changeNext($request, $event, static fn (User $user): Event => app(MakesNextReplays::class)->drop($user, $event, $request->only([ReplayChange::FIELD_EXPECTED_VERSION])));

        return $answer->isSuccessful() ? self::deleted() : $answer;
    }

    /**
     * Take a person out of the replay who asked you to (#1941): the host, the owner and the admins. The person is one of `team.people` or
     * `team.next.people`. The replay that shows them goes offline at once. It is made again without their microphone, their camera and their shared screen
     * when its recording is there. A replay that was published is then published again by itself. Only when it has a session that nobody has watched, it
     * waits for you to publish it, and the host gets `event_recording`. When it cannot be made again, it stays offline: `team.taken_out_at` says since
     * when, and it cannot be published any more. It is deleted at `team.goes_at`. A newer replay with this person is made again too, or deleted at once.
     * The person reads in their own list that the team took them out. Nobody can undo it.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(404, 'This person is not in the replay', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'The live room of this event does not answer. Ask again', type: 'array{message: string}')]
    final public function takeOut(Request $request, Community $community, Space $space, Event $event, string $userCuid): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $event = app(TakesPeopleOut::class)->takeOut($user, $event, $userCuid);
        } catch (LockTimeoutException) {
            return self::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], EventRoomApiController::NO_ANSWER_MESSAGE);
        }

        return self::success(self::MESSAGE, null, self::whole($event));
    }

    /**
     * Answer a person who says that they are in the replay and did not agree (#1941), one of `team.requests`: the host, the owner and the admins.
     * `taken_out` takes a person of `team.people` out who carries their voice or their picture, as `DELETE …/replay/people/{userCuid}`. `not_in_it`
     * needs a `reason`, which the person reads. To delete the replay answers each request. After `due_at`, publish it again after the answer. While the
     * film of the replay is made, nobody can answer, and `due_at` stays as it is.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('answer', description: 'taken_out or not_in_it', required: true, type: 'string', example: 'not_in_it')]
    #[BodyParameter('person', description: 'The `cuid` of the person who goes out. Only with `taken_out`', required: false, type: 'string', example: 'cm5x8k2vq0000356mkl2qg7d')]
    #[BodyParameter('reason', description: 'Why this person is not in it (up to 300 characters). Only with `not_in_it`', required: false, type: 'string', example: 'The voice at 12:40 is the one of Grace')]
    #[OpenApiResponse(404, 'There is no such request for this event, or the person is not in the replay', type: 'array{message: string}')]
    #[OpenApiResponse(409, 'The request has an answer already, or the film of the replay is not there yet: `data` holds the replay of now', type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    #[OpenApiResponse(503, 'The live room of this event does not answer. Ask again', type: 'array{message: string}')]
    final public function answer(Request $request, Community $community, Space $space, Event $event, string $replayRequest): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $event = app(AsksAboutReplays::class)->answer($user, $event, $replayRequest, $request->only(['answer', 'person', 'reason']));
        } catch (ConflictException $e) {
            return self::changedMeanwhile($e, $event);
        } catch (LockTimeoutException) {
            return self::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], EventRoomApiController::NO_ANSWER_MESSAGE);
        }

        return self::success(self::MESSAGE, null, self::whole($event));
    }

    /** @param  Closure(User): Event  $change */
    private static function changeNext(Request $request, Event $event, Closure $change): JsonResponse
    {
        try {
            $event = $change($request->user() ?? throw new AuthenticationException);
        } catch (ConflictException $e) {
            return self::changedMeanwhile($e, $event);
        }

        return self::success(self::MESSAGE, null, self::whole($event));
    }

    /**
     * The replay of now, read again: the client shows it and lets the person decide
     */
    private static function changedMeanwhile(ConflictException $e, Event $event): JsonResponse
    {
        return self::conflictIssue($e->getMessage(), data: self::whole($event->refresh()));
    }

    private static function whole(Event $event): EventReplayResource
    {
        return $event->toResource(EventReplayResource::class)->withLargeFields();
    }
}
