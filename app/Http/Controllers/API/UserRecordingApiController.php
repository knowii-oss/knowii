<?php

namespace App\Http\Controllers\API;

use App\Contracts\Events\AsksAboutReplays;
use App\Contracts\Events\TakesPeopleOut;
use App\Exceptions\MediaServerException;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserRecordingResource;
use App\Models\Event;
use App\Support\Pagination;
use App\Support\Rooms\OwnRecordings;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The recordings of the current user (#1941, ADR 0104): where they said yes, and the way out.
 */
class UserRecordingApiController extends Controller
{
    use ApiResponses;

    /**
     * The events where you said yes to a recording, or told the host that you did not agree to be in the replay, the newest first, also of a community that you left. `replay` is `published`,
     * `other` (a link or a film that the people who run the event added: nobody knows who is in it), `not_published`, `deleted` (there was one) or `none` (also when the server does not know whether there was one), and `in_the_replay` says whether its film shows you now. `in_a_newer_replay` says that only a newer film shows you, which no member can watch yet: when you go out, it is made again or deleted at once. `taken_out_at` is null while your yes counts.
     * `stays_in_it` says that the replay is made again without somebody else, and that you are in the new one too. `left_out` says that you were there, as far as the
     * server knows (your Yes to the event, your yes to its recording, or a message in its chat), and that nothing that you sent is in the replay.
     * `can_be_made_again` says what "Take me out" does with a replay that shows you: it is made again without you, or it stays offline and is deleted 7 days later.
     * `is_alone` says that nobody else is in it, so nothing is made again after you. `files_deleted` says that nothing of you is in the raw files any more, and `kept_by_team` that the people who run the event still have
     * the replay that shows you, because it could not be made again.
     * `can_manage_replay` says that you run the event, so you can take its replay back and delete it yourself. `can_ask` says that you can tell the host that
     * you are in the replay and did not agree, and `request` is the last time that you did, with the answer. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of events (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of events to skip (default 0)', type: 'int', example: 0)]
    #[OpenApiResponse(403, 'A token without the ability `user:read`', type: 'array{message: string}')]
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $page = Pagination::fromRequest($request, OwnRecordings::PER_PAGE)->apply(OwnRecordings::query($user));

        return self::success('Your recordings', $page['metadata'], UserRecordingResource::collection(OwnRecordings::load($user, $page['items'])));
    }

    /**
     * Take yourself out of every recording and of the replay of an event. It needs your own yes and no access to the event. A replay that
     * shows you goes at once: no member can open it any more, and no later film has you. A published replay goes offline: it is made
     * again without your microphone, your camera and your shared screen when its recording is there and this server makes films. Else it stays offline and is deleted at `goes_at`. What
     * others said or showed of you can stay. Nobody can undo it. A second call changes nothing and gives the same answer.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(404, 'You said yes to no recording of this event, or there is no such event', type: 'array{message: string}')]
    #[OpenApiResponse(409, 'You are recorded at this moment: take your yes back in the room first', type: 'array{message: string}')]
    #[OpenApiResponse(503, 'Nobody can say whether you are recorded now. Ask again', type: 'array{message: string}')]
    final public function destroy(Request $request, string $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            app(TakesPeopleOut::class)->takeOutOneself($user, $event);
        } catch (MediaServerException|LockTimeoutException) {
            return self::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], EventRoomApiController::NO_ANSWER_MESSAGE);
        }

        // Not there any more: a check of the files found nothing of them at this moment
        $own = OwnRecordings::load($user, OwnRecordings::query($user)->where('cuid', $event)->get())[0] ?? throw (new ModelNotFoundException)->setModel(Event::class);

        return self::success('Taken out', null, UserRecordingResource::make($own));
    }

    /**
     * Tell the people who run an event that you are in its replay and did not agree. For a member who can watch its film, or could until it was
     * made again (a link has none here), and is not in the list of its people, and for a person who went out and is still heard or seen, also
     * after they left the community (`can_ask`). The people who run the event read your name, the time and your sentence, and no other member does. The replay stays online
     * for 7 days. Without an answer it goes offline at `request.due_at`, until they answer and publish it again. While a request of yours is
     * open, you get that one. The time and the sentence are deleted with the answer, and the rest with the event or your account.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('at_ms', description: 'Where you are in the film, in milliseconds', required: false, type: 'int', example: 760000)]
    #[BodyParameter('sentence', description: 'What helps to find you (up to 300 characters)', required: false, type: 'string', example: 'I walk behind Ada')]
    #[OpenApiResponse(404, 'You cannot see the replays of this event and went out of none, or there is no such event', type: 'array{message: string}')]
    #[OpenApiResponse(409, 'There is nothing to ask about: no replay, a link (when you did not go out and had not asked before it came), one that you are in with your own yes, one of an event that you run, or a film where the answer was that you are not in it. Or you sent 10 requests in one day, or 5 of yours are open in this community and not over their last day. The message says which', type: 'array{message: string}')]
    final public function ask(Request $request, string $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $asked = app(AsksAboutReplays::class)->ask($user, $event, $request->only(['at_ms', 'sentence']));

        return self::success('Sent', null, UserRecordingResource::make(OwnRecordings::of($user, $asked->event, isOfNow: true)));
    }
}
