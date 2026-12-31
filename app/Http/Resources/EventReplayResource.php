<?php

namespace App\Http\Resources;

use App\ApiRoutes;
use App\Enums\KnowiiEventReplayState;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Models\Event;
use App\Models\Replay;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmResponse;
use App\Support\InvitationGrants;
use App\Support\Rooms\RecordingParts;
use App\Support\VideoEmbed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The replay of an event (#1936, ADR 0096), for a reader who passes EventPolicy::viewReplay. Every field but `team` is what
 * the members read, the same for every reader: a replay that is not published is not in them. `team` is for the people who
 * run the event (EventPolicy::manageReplay), null for the others.
 *
 * `video` is the click-to-load player of a lesson, for a link of its two video hosts (VideoEmbed::parse), else null. `film` is a
 * film of this server that can be watched, else null.
 *
 * Where the film of a recording is, and why there is none (#1940), is in `team` only: `progress`, `reason`, `is_recorded`,
 * `can_try_again`, `recording_until`, `missing_ms`, `taken_out_at` and `people`, who is in it (#1941). `is_recorded`, `recording_until` and `people` are large
 * fields: a list would ask event by event. The names also need the ability `events:read`: a token that only writes gets this answer too.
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
        $user = $request->user();

        return [
            // published, again, planned, unavailable or absent
            'state' => $state->value,
            // recording, file or link. Null: no published replay
            'source' => $published?->source?->value,
            ...self::media($published),
            // A stored film (#1937), part by part from this address. The length in milliseconds
            'film' => $published === null || ! self::isFilm($published) ? null : ['url' => self::filmUrl($event, $published), 'duration_ms' => $published->duration_ms],
            'published_at' => $published?->published_at,
            // From this moment on, a planned replay is not available. Null in every other state
            'planned_until' => $state === KnowiiEventReplayState::Planned ? $event->replayPlannedUntil() : null,
            'team' => Gate::forUser($user)->check('manageReplay', $event) ? [
                // The row, published or not: uploading, waiting, making, ready or failed for a film, ready for a link, none
                // ("there is no replay"). Null: nothing yet
                'state' => $event->replay?->state->value,
                // recording, file or link. Null: nothing yet, or "there is no replay"
                'source' => $event->replay?->source?->value,
                ...$this->making($event->replay, $event->id, $user !== null && InvitationGrants::tokenAllows($user, 'events:read')),
                ...self::media($event->replay),
                'film' => $event->replay === null || ! self::isFilm($event->replay) ? null : [
                    'url' => self::filmUrl($event, $event->replay),
                    // The same film as a file to save, named as the event
                    'download_url' => self::filmUrl($event, $event->replay, isDownload: true),
                    'duration_ms' => $event->replay->duration_ms,
                    'size_bytes' => (int) $event->replay->size_bytes,
                ],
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

    /**
     * What happens with the film of a recording. Everything is null for a link
     *
     * @return array{progress: ?int, reason: ?string, is_recorded: bool, can_try_again: bool, recording_until: ?\DateTimeInterface, missing_ms: ?int, taken_out_at: ?\DateTimeInterface, people: list<array{cuid: ?string, name: ?string}>|null}
     */
    private function making(?Replay $replay, int $eventId, bool $readsNames): array
    {
        $film = $replay?->source === KnowiiReplaySource::Recording ? $replay : null;
        $isOnItsWay = in_array($film?->state, [KnowiiReplayState::Waiting, KnowiiReplayState::Making], true);

        return [
            // In percent, while the film is made. 100: it is made, and not stored yet
            'progress' => $film?->state === KnowiiReplayState::Making ? $film->progress : null,
            // Why it waits: incomplete (something was missing, so it is made once more), no_space, no_answer, no_place or broken. Why there
            // is no film: broken, empty or expired. Empty also without a replay, when nobody said yes to the recording: not in a list
            'reason' => match (true) {
                $replay === null && $this->serializeLargeFields && FilmMaking::isEmptyFor($eventId) => KnowiiFilmProblem::Empty->value,
                $film === null => null,
                // Nobody works on it: the recordings are off, or the film maker is not set any more
                $isOnItsWay && ! FilmMaking::isOn() => KnowiiFilmProblem::NoAnswer->value,
                $film->state === KnowiiReplayState::Waiting && $film->failed_reason === null && $film->missing_ms !== null => 'incomplete',
                default => $film->failed_reason?->value,
            },
            // A session was recorded, and the row of its replay comes with the next steps (FilmMaking), or when the link is gone: then only
            // when something is in it, so that nobody removes a link for nothing. False in a list
            'is_recorded' => $this->serializeLargeFields && ($replay === null || $replay->source === KnowiiReplaySource::Link) && FilmMaking::comesFor($eventId, isChecked: $replay !== null),
            'can_try_again' => $film?->state === KnowiiReplayState::Failed && $film->failed_reason === KnowiiFilmProblem::Broken && FilmMaking::isOn(),
            // The recording is deleted then, with a film or without one. Null in a list
            'recording_until' => $this->serializeLargeFields && $film !== null && ($isOnItsWay || $film->state === KnowiiReplayState::Failed) ? RecordingParts::lastDayOf($film) : null,
            // The time in which a voice or a picture is not in the film. Only of a film that can be watched
            'missing_ms' => $film?->state === KnowiiReplayState::Ready ? (int) $film->missing_ms : null,
            // Since when it cannot be published any more: it shows somebody who went out, and it cannot be made again (#1941)
            'taken_out_at' => $film?->taken_out_at,
            // Who is in it, before it is published and after it. Null in a list, and for a token that cannot read events
            'people' => $readsNames && $this->serializeLargeFields && $film?->state === KnowiiReplayState::Ready ? self::peopleIn($film) : null,
        ];
    }

    /**
     * Who is in the film, by name, and last the ones whose account was deleted (both null)
     *
     * @return list<array{cuid: ?string, name: ?string}>
     */
    private static function peopleIn(Replay $film): array
    {
        /** @var list<array{cuid: ?string, name: ?string}> */
        return $film->people()->leftJoin('users', 'users.id', '=', 'replay_people.user_id')->orderByRaw('lower(users.name) NULLS LAST')->orderBy('replay_people.id')
            ->toBase()->get(['users.cuid', 'users.name'])->map(static fn (object $person): array => (array) $person)->all();
    }

    private static function isFilm(Replay $replay): bool
    {
        return $replay->state === KnowiiReplayState::Ready && $replay->path !== null;
    }

    /**
     * The address names the film, so the parts of two films never mix (FilmResponse::version)
     */
    private static function filmUrl(Event $event, Replay $film, bool $isDownload = false): string
    {
        $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [
            ApiRoutes::PARAM_COMMUNITY => $event->community->cuid,
            ApiRoutes::PARAM_SPACE => $event->space->cuid,
            ApiRoutes::PARAM_EVENT => $event->cuid,
        ]);

        return '/'.$path.'?'.http_build_query(['film' => FilmResponse::version($film), ...($isDownload ? ['download' => 1] : [])]);
    }
}
