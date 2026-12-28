<?php

namespace App\Http\Controllers\API;

use App\Actions\Events\EventPublication;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventReplayResource;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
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

    /**
     * Get the replay of an event, for the members of the community who can see the event (403 for a person who is not a
     * member). `state` is what the members read: `published`, `planned` (a replay will exist), `unavailable` (the team
     * said that there is none, or the planned one did not come in 7 days) or `absent`. `url`, `video`, `source` and
     * `published_at` hold a published replay only. `video` is there for a link of one of the two video hosts of lessons.
     * `team` is for the host, the owner and the admins, null for the others: the replay as it is, published or not.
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
     * once.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('url', description: 'The link of the replay: an absolute http or https address (up to 2048 characters). The members who can see the event read it once it is published, never a visitor. The server never opens it', required: false, type: 'string', format: 'uri', example: 'https://video.example.com/office-hour')]
    #[BodyParameter('published', description: 'true: the members have the replay. false: only the people who run the event see it. Default for a new link: true', required: false, type: 'bool', example: true)]
    #[BodyParameter('state', description: 'none: there is no replay. Alone in the request, and only while there is no link', required: false, type: 'string')]
    #[OpenApiResponse(422, '`state` none while there is a replay: "Remove the replay first."', type: 'array{message: string}')]
    final public function update(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $event = app(SavesReplays::class)->save($request->user() ?? throw new AuthenticationException, $event, $request->only(['url', 'published', 'state']));

        return self::success(self::MESSAGE, null, $event->toResource(EventReplayResource::class));
    }

    /**
     * Remove the replay of an event, or take "there is no replay" back: the host, the owner and the admins, at any time. It
     * answers 204 also when there is nothing to remove.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, Space $space, Event $event): Response
    {
        app(RemovesReplays::class)->remove($request->user() ?? throw new AuthenticationException, $event);

        return self::deleted();
    }
}
