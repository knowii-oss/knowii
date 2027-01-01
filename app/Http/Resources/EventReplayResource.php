<?php

namespace App\Http\Resources;

use App\ApiRoutes;
use App\Enums\KnowiiEventReplayState;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Models\Event;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmResponse;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\FilmWork;
use App\Support\Films\ReplayRequests;
use App\Support\InvitationGrants;
use App\Support\Rooms\OwnRecordings;
use App\Support\Rooms\RecordingParts;
use App\Support\VideoEmbed;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The replay of an event (#1936, ADR 0096), for a reader who passes EventPolicy::viewReplay. Every field but `team` and `mine` is what
 * the members read, the same for every reader: a replay that is not published is not in them. `team` is for the people who
 * run the event (EventPolicy::manageReplay), null for the others. `mine` is about the reader alone (#1941): whether they are in the replay,
 * since when they are out, and what they asked about it. So this answer is made for each reader, and nothing between the server and the browser stores it
 * (KeepAnswersOutOfTheBrowserCache).
 *
 * `video` is the click-to-load player of a lesson, for a link of its two video hosts (VideoEmbed::parse), else null. `film` is a
 * film of this server that can be watched, else null.
 *
 * Where the film of a recording is, and why there is none (#1940), is in `team` only: `progress`, `reason`, `is_recorded`,
 * `can_try_again`, `recording_until`, `missing_ms`, and when somebody went out (#1941) `is_made_again`, `made_again_at`, `has_unwatched_session`, `taken_out_at`,
 * `goes_at`, `can_be_made_again` and `people`, who is in it. `is_recorded`, `recording_until`, `has_unwatched_session`, `can_be_made_again`, `people` and `mine` are large fields: a list would ask event by event. The names also need the ability `events:read`: a token that only writes gets this answer too.
 *
 * `team.next` is a newer replay (MakeNextReplay), or what it would be, and `team.is_full` says that there can be none: only in the read of one
 * event, as the other large fields.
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
        $isTeam = Gate::forUser($user)->check('manageReplay', $event);
        $readsNames = $isTeam && $user !== null && InvitationGrants::tokenAllows($user, 'events:read');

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
            // What this reader reads about themselves: whether they are in it. Null for everybody who is not, in a list, and for a token
            // that cannot read the account
            'mine' => $this->mine($event, $user, $isTeam),
            'team' => $isTeam ? [
                // The row, published or not: uploading, waiting, making, ready or failed for a film, ready for a link, none
                // ("there is no replay"). Null: nothing yet
                'state' => $event->replay?->state->value,
                // recording, file or link. Null: nothing yet, or "there is no replay"
                'source' => $event->replay?->source?->value,
                ...$this->making($event->replay, $event, $readsNames),
                ...self::media($event->replay),
                'film' => self::filmOf($event, $event->replay),
                // Who says that they are in it and did not agree, and has no answer yet, the first day first. After `due_at` nobody publishes the replay before the answer. Null as `people`
                'requests' => $this->serializeLargeFields && $readsNames ? self::requestsOf($event) : null,
                // Another session was recorded, and it cannot get in: this film has as many parts as a film can have. False in a list
                'is_full' => $this->serializeLargeFields && $event->replay?->state === KnowiiReplayState::Ready && FilmMaking::isFull($event),
                // A newer replay: it is made, or ready to check, or the team can ask for it. Null: none, and in a list
                'next' => $this->serializeLargeFields ? $this->next($event, $readsNames) : null,
                // What this is now. A change names it (`expected_version`)
                'version' => $event->replayVersion(),
                // The members who answered are told once
                'members_told' => $event->replay_notified_at !== null,
            ] : null,
        ];
    }

    /**
     * Whoever is in a replay that is not published reads it in their own list (UserRecordingResource), and here nothing: for the members
     * there is no such replay. Also for each member who can say that they are in it and did not agree, and whoever was there and is not in it
     */
    private function mine(Event $event, ?User $user, bool $isTeam): ?UserRecordingResource
    {
        $own = $this->serializeLargeFields && $user !== null && InvitationGrants::tokenAllows($user, 'user:read') ? OwnRecordings::of($user, $event, isOfNow: ! $isTeam) : null;
        if ($own === null) {
            return null;
        }
        // While it is made again, whoever said yes can still go out: their question stays open when somebody else goes first
        $isRead = $own->canAsk || $own->request !== null || $own->isLeftOut
            // Whoever went out reads what became of the film. The others read it of a replay that the members had
            || ($event->replay === null && $own->takenOutAt !== null && $own->areRecordingsGone) || $own->replay === 'deleted'
            || ($event->replay?->source === KnowiiReplaySource::Recording && $own->agreedAt !== null
            && ($own->takenOutAt !== null || $event->replayState() === KnowiiEventReplayState::Again || $own->isInNewer || (($own->isInReplay || $own->isStaying) && ($isTeam || $event->hasPublishedReplay()))));

        return $isRead ? UserRecordingResource::make($own) : null;
    }

    /**
     * With the username: a name is free to choose, and two people can have the same one. And whether the replay is another one since then, and
     * whether the same person asked about this event before
     *
     * @return list<array{cuid: string, name: string, username: string, at_ms: ?int, sentence: ?string, is_changed: bool, asked_before: bool, sent_at: \DateTimeInterface, due_at: \DateTimeInterface}>
     */
    private static function requestsOf(Event $event): array
    {
        $requests = $event->openReplayRequests()->with('user')->get();
        $about = ReplayRequests::about($event->replay);
        $before = ReplayRequest::query()->where('event_id', $event->id)->whereIn('user_id', $requests->pluck('user_id'))->whereNotNull('answered_at')->pluck('user_id')->all();

        return array_values($requests->map(static fn (ReplayRequest $request): array => [
            'cuid' => $request->cuid, 'name' => $request->user->name, 'username' => $request->user->username, 'at_ms' => $request->at_ms, 'sentence' => $request->sentence,
            // Another film or link is there. Not while a film is made
            'is_changed' => (string) $about !== '' && $request->replay !== $about,
            'asked_before' => in_array($request->user_id, $before, true),
            'sent_at' => $request->created_at, 'due_at' => $request->due_at,
        ])->all());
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
     * @return array{progress: ?int, reason: ?string, is_recorded: bool, can_try_again: bool, recording_until: ?\DateTimeInterface, missing_ms: ?int, is_made_again: bool, made_again_at: ?\DateTimeInterface, has_unwatched_session: bool, taken_out_at: ?\DateTimeInterface, goes_at: ?\DateTimeInterface, can_be_made_again: ?bool, people: list<array{cuid: ?string, name: ?string, username: ?string, is_out: bool}>|null}
     */
    private function making(?Replay $replay, Event $event, bool $readsNames): array
    {
        $film = $replay?->source === KnowiiReplaySource::Recording ? $replay : null;
        $isRead = $readsNames && $this->serializeLargeFields && $film?->state === KnowiiReplayState::Ready;
        $isOnItsWay = in_array($film?->state, [KnowiiReplayState::Waiting, KnowiiReplayState::Making], true);

        return [
            // In percent, while the film is made. 100: it is made, and not stored yet
            'progress' => $film?->state === KnowiiReplayState::Making ? $film->progress : null,
            // Why it waits: incomplete (something was missing, so it is made once more), no_space, no_answer, no_place or broken. Why there
            // is no film: broken, empty, expired or taken_out (somebody went out, and it could not be made again). Empty also without a replay, when nobody said yes to the recording: not in a list. not_recorded: a replay was planned, and the
            // session went by without a recording
            'reason' => match (true) {
                $replay === null && $this->serializeLargeFields && FilmMaking::isEmptyFor($event->id) => KnowiiFilmProblem::Empty->value,
                $replay === null && $event->isWithoutRecording() => 'not_recorded',
                $film === null => null,
                // Nobody works on it: the recordings are off, or the film maker is not set any more
                $isOnItsWay && ! FilmMaking::isOn() => KnowiiFilmProblem::NoAnswer->value,
                $film->state === KnowiiReplayState::Waiting && $film->failed_reason === null && $film->missing_ms !== null => 'incomplete',
                default => $film->failed_reason?->value,
            },
            // A session was recorded, and the row of its replay comes with the next steps (FilmMaking), or when the link is gone: then only
            // when something is in it, so that nobody removes a link for nothing. Beside a newer replay the recordings go with the link
            // (RemoveReplay): the team publishes that one in its place. False in a list
            'is_recorded' => $this->serializeLargeFields && ($replay === null || ($replay->source === KnowiiReplaySource::Link && Replay::query()->where('event_id', $event->id)->where('is_next', true)->doesntExist()))
                && FilmMaking::comesFor($event->id, isChecked: $replay !== null),
            'can_try_again' => $film?->state === KnowiiReplayState::Failed && $film->failed_reason === KnowiiFilmProblem::Broken && FilmMaking::isOn(),
            // The recording is deleted then, with a film or without one. Null in a list
            'recording_until' => $this->serializeLargeFields && $film !== null && ($isOnItsWay || $film->state === KnowiiReplayState::Failed) ? RecordingParts::lastDayOf($film) : null,
            // The time in which a voice or a picture is not in the film. Only of a film that can be watched
            'missing_ms' => $film?->state === KnowiiReplayState::Ready ? (int) $film->missing_ms : null,
            // It is made again without somebody who went out, or that failed
            'is_made_again' => $film?->isMadeAgain() === true,
            // When the film of now was stored, if it was made again. Null: it is the first one
            'made_again_at' => $film?->made_again_at,
            // A session of it could not be read, so nobody has watched it. When it is made again with that session, a person publishes it.
            // False in a list
            'has_unwatched_session' => $this->serializeLargeFields && $film !== null && FilmWork::hasUnwatched($film),
            // Since when it cannot be published any more: it shows somebody who went out, and it cannot be made again (#1941)
            'taken_out_at' => $film?->taken_out_at,
            // It is deleted then, by itself. Until then the team can take the person out with another tool and add the result as a link
            'goes_at' => $film?->goes_at,
            // What happens when somebody goes out: it is made again without them, or it stays offline. Null as `people`
            'can_be_made_again' => $isRead ? FilmMaking::canMakeAgain($film) : null,
            // Who is in it, before it is published and after it, and who of them went out. Null in a list, and for a token that cannot read events
            'people' => $isRead ? self::peopleIn($film) : null,
        ];
    }

    /**
     * Who is in the film, by name, and last the ones whose account was deleted (null but for `is_out`). The username tells two people with one
     * name apart: nobody puts the wrong one back
     *
     * @return list<array{cuid: ?string, name: ?string, username: ?string, is_out: bool}>
     */
    private static function peopleIn(Replay $film): array
    {
        $gone = OwnRecordings::goneFrom($film);

        /** @var list<array{cuid: ?string, name: ?string, username: ?string, is_out: bool}> */
        return $film->people()->leftJoin('users', 'users.id', '=', 'replay_people.user_id')->orderByRaw('lower(users.name) NULLS LAST')->orderBy('replay_people.id')
            ->toBase()->get(['users.id', 'users.cuid', 'users.name', 'users.username'])->map(static fn (object $person): array => ['cuid' => $person->cuid, 'name' => $person->name, 'username' => $person->username, 'is_out' => in_array($person->id, $gone, true)])->all();
    }

    /**
     * A newer replay of this event (#1941), with the parts that it has or would have, and the ones of the replay of now that it has not
     *
     * @return array{state: ?string, can_be_made: bool, progress: ?int, reason: ?string, recording_until: ?\DateTimeInterface, missing_ms: ?int, can_be_made_again: ?bool, people: list<array{cuid: ?string, name: ?string, username: ?string, is_out: bool}>|null, film: array{url: string, download_url: string, duration_ms: ?int, size_bytes: int}|null, parts: list<array{started_at: string, from_ms: ?int, is_new: bool}>, left_out: list<string>, deleted_people: int, version: string}|null
     */
    private function next(Event $event, bool $readsNames): ?array
    {
        $next = $event->nextReplay;
        $possible = $next === null || $next->state === KnowiiReplayState::Failed ? FilmMaking::nextOf($event) : new Collection;
        if ($next === null && $possible->isEmpty()) {
            return null;
        }
        $making = $this->making($next, $event, $readsNames);
        $inReplay = $event->replay->recordings ?? [];
        // What a new try would have, and not what the one that failed had
        $has = $possible->isEmpty() ? $next->recordings ?? [] : array_fill_keys($possible->map(static fn (Recording $part): string => $part->cuid)->all(), null);
        $recorded = Recording::query()->where('event_id', $event->id)->whereIn('cuid', array_keys([...$inReplay, ...$has]))->orderBy('id')->get(['cuid', 'started_at']);
        $parts = $recorded->filter(static fn (Recording $part): bool => array_key_exists($part->cuid, $has));
        // What is in the film of now and not in the newer one: its film is there and has nothing of it, or nobody can use it any more
        $leftOut = $recorded->filter(static fn (Recording $part): bool => isset($inReplay[$part->cuid]) && ! ($next?->path === null ? array_key_exists($part->cuid, $has) : isset($has[$part->cuid])));
        $deleted = static fn (?Replay $film): array => $film?->people()->whereNull('user_id')->get(['gone'])->map(static fn (ReplayPerson $person): string => (string) $person->gone)->all() ?? [];

        return [
            // waiting, making, ready or failed: then the team can ask once more (`can_be_made`). Null: it can ask for it
            'state' => $next?->state->value,
            'can_be_made' => $possible->isNotEmpty(),
            'progress' => $making['progress'], 'reason' => $next === null ? null : $making['reason'], 'recording_until' => $making['recording_until'],
            'missing_ms' => $making['missing_ms'], 'can_be_made_again' => $making['can_be_made_again'], 'people' => $making['people'],
            'film' => self::filmOf($event, $next),
            // In their order, and where each one begins in the film (null: the film is not there, or nothing of it could be read)
            'parts' => array_values($parts->map(static fn (Recording $part): array => ['started_at' => (string) $part->started_at?->toJSON(), 'from_ms' => $has[$part->cuid] ?? null, 'is_new' => $event->replay?->recordings !== null && ! array_key_exists($part->cuid, $inReplay)])->all()),
            // What only the replay of now has: parts whose recording is gone or goes within a day, and people who deleted their account
            'left_out' => array_values($leftOut->map(static fn (Recording $part): string => (string) $part->started_at?->toJSON())->all()),
            'deleted_people' => count(array_diff($deleted($event->replay), $deleted($next))),
            'version' => $event->nextReplayVersion(),
        ];
    }

    /** @return array{url: string, download_url: string, duration_ms: ?int, size_bytes: int}|null */
    private static function filmOf(Event $event, ?Replay $film): ?array
    {
        return $film === null || ! self::isFilm($film) ? null : [
            'url' => self::filmUrl($event, $film),
            // The same film as a file to save, named as the event
            'download_url' => self::filmUrl($event, $film, isDownload: true),
            'duration_ms' => $film->duration_ms,
            'size_bytes' => (int) $film->size_bytes,
        ];
    }

    private static function isFilm(Replay $replay): bool
    {
        return $replay->state === KnowiiReplayState::Ready && $replay->path !== null && ! FilmsThatGo::isOver($replay);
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
