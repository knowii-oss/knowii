<?php

namespace App\Http\Controllers\API;

use App\Actions\Events\EventPublication;
use App\Actions\Events\ReplayChange;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Exceptions\ConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventReplayResource;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The replay of an event (#1936, ADR 0096): what the members read, and for the people who run the event, the replay itself,
 * published or not. The changes are in the actions SaveReplay and RemoveReplay (ADR 0006).
 */
class EventReplayApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'Replay';

    private const string EXPECTED_VERSION = 'The `team.version` that you read before the change. The request answers 409 when the replay is another one now, and nothing is changed. Without it, the request changes whatever is there';

    private const string CONFLICT = 'The replay is not the one of the `expected_version`: nothing was changed, the message says what is there now, and `data` holds the replay of now';

    /**
     * Get the replay of an event, for the members of the community who can see the event (403 for a person who is not a
     * member). `state` is what the members read: `published`, `planned` (a replay will exist), `unavailable` (the team
     * said that there is none, or the planned one did not come in 7 days) or `absent`. `url`, `video`, `source` and
     * `published_at` hold a published replay only. `video` is there for a link of one of the two video hosts of lessons.
     * A cancelled event gives no replay (`absent`). `team` is for the host, the owner and the admins, null for the others: the
     * replay as it is, published or not, with its `version` for the next change.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('viewReplay', $event);

        return self::success(self::MESSAGE, null, $event->toResource(EventReplayResource::class));
    }

    /**
     * Add or change the link of the replay, publish it, take it back, or say that there is no replay: the host, the owner
     * and the admins, once the event is published and over. A new link is published, unless `published` is false. A change
     * of the link keeps it as it is, published or not. `published` false takes the replay back at any time: its link stays
     * for the people who run the event. The members who answered Yes or Replay only are told at the first publication,
     * once. Send the `team.version` that you read as `expected_version`: of two people who act at the same moment, the second
     * one gets a 409 with the replay of now, and decides again.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('url', description: 'The link of the replay: an absolute http or https address (up to 2048 characters). The members who can see the event read it once it is published, never a visitor. The server never opens it', required: false, type: 'string', format: 'uri', example: 'https://video.example.com/office-hour')]
    #[BodyParameter('published', description: 'true: the members have the replay. false: only the people who run the event see it. Default for a new link: true', required: false, type: 'bool', example: true)]
    #[BodyParameter('state', description: 'none: there is no replay. Without `url` and `published`, and only while there is no link', required: false, type: 'string')]
    #[BodyParameter('expected_version', description: self::EXPECTED_VERSION, required: false, type: 'string', example: '3f1c9a0b7d52e846')]
    #[OpenApiResponse(409, self::CONFLICT, type: 'array{message: string, data: '.EventReplayResource::class.'}')]
    #[OpenApiResponse(422, '`state` none while there is a replay: "Remove the replay first."', type: 'array{message: string}')]
    final public function update(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $event = app(SavesReplays::class)->save($user, $event, $request->only(['url', 'published', 'state', ReplayChange::FIELD_EXPECTED_VERSION]));
        } catch (ConflictException $e) {
            return self::changedMeanwhile($e, $event);
        }

        return self::success(self::MESSAGE, null, $event->toResource(EventReplayResource::class));
    }

    /**
     * Remove the replay of an event, or take "there is no replay" back: the host, the owner and the admins, at any time. It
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
     * The replay of now, read again: the client shows it and lets the person decide
     */
    private static function changedMeanwhile(ConflictException $e, Event $event): JsonResponse
    {
        return self::conflictIssue($e->getMessage(), data: $event->refresh()->toResource(EventReplayResource::class));
    }
}
