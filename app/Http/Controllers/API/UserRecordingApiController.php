<?php

namespace App\Http\Controllers\API;

use App\Contracts\Events\TakesPeopleOut;
use App\Exceptions\MediaServerException;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserRecordingResource;
use App\Models\Event;
use App\Support\Pagination;
use App\Support\Rooms\OwnRecordings;
use App\Traits\ApiResponses;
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
     * The events where you said yes to a recording, the newest first, also of a community that you left. `replay` is `published`,
     * `other` (a link or a film that the people who run the event added: nobody knows who is in it), `not_published` or `none`, and `in_the_replay` says whether its film shows you now. `taken_out_at` is null while your yes counts.
     * `can_be_made_again` says what "Take me out" does with a replay that shows you: it is made again without you, or it stays offline and is deleted 7 days later.
     * `is_alone` says that nobody else is in it, so nothing is made again after you. `files_deleted` says that nothing of you is in the raw files any more, and `kept_by_team` that the people who run the event still have
     * the replay that shows you, because it could not be made again.
     * `can_manage_replay` says that you run the event, so you can take its replay back and delete it yourself. Offset pagination (ADR 0011).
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
}
