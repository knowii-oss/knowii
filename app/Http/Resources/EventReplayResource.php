<?php

namespace App\Http\Resources;

use App\Enums\KnowiiEventReplayState;
use App\Models\Event;
use App\Models\Replay;
use App\Support\VideoEmbed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The replay of an event (#1936, ADR 0096), for a reader who passes EventPolicy::viewReplay. Every field but `team` is what
 * the members read, the same for every reader: a replay that is not published is not in them. `team` is for the people who
 * run the event (EventPolicy::manageReplay), null for the others.
 *
 * `video` is the click-to-load player of a lesson, for a link of its two video hosts (VideoEmbed::parse), else null.
 *
 * WARNING: aligned with eventReplaySchema (event.schema.ts)
 *
 * @mixin Event
 */
class EventReplayResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Event $event */
        $event = $this->resource;
        $state = $event->replayState();
        $published = $event->publishedReplay();

        return [
            // published, planned, unavailable or absent
            'state' => $state->value,
            // recording, file or link. Null: no published replay
            'source' => $published?->source?->value,
            ...self::media($published),
            'published_at' => $published?->published_at,
            // From this moment on, a planned replay is not available. Null in every other state
            'planned_until' => $state === KnowiiEventReplayState::Planned ? $event->replayPlannedUntil() : null,
            'team' => Gate::forUser($request->user())->check('manageReplay', $event) ? [
                // The row, published or not: ready, or none ("there is no replay"). Null: nothing yet
                'state' => $event->replay?->state->value,
                ...self::media($event->replay),
                // What this is now. A change names it (`expected_version`)
                'version' => $event->replayVersion(),
                // The members who answered are told once
                'members_told' => $event->replay_notified_at !== null,
            ] : null,
        ];
    }

    /**
     * @return array{url: ?string, video: array{provider: 'youtube'|'vimeo', id: string, url: string, embed_url: string}|null}
     */
    private static function media(?Replay $replay): array
    {
        return ['url' => $replay?->url, 'video' => VideoEmbed::parse($replay?->url)];
    }
}
